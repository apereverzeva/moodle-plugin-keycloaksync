<?php
// This file is part of Moodle - http://moodle.org/

namespace local_keycloaksync;

defined('MOODLE_INTERNAL') || die();

/**
 * Two-speed synchronisation.
 *
 * Every run first asks Keycloak for the cheap total user count. When the count is unchanged
 * and the last full reconcile is recent, the run stops immediately. When the count grew, only
 * phase 1 (users created since the checkpoint) runs. A full reconcile (phase 2 over the whole
 * history plus removal of members absent from Keycloak) runs when the count decreased, when
 * fullreconcilehours have elapsed, or when the CLI passes --force-full.
 */
class phased_sync {
    /** @var callable */
    private $logger;

    public function __construct(?callable $logger = null) {
        $this->logger = $logger ?? static function(string $message): void { mtrace($message); };
    }

    public function run(bool $dryrun = true, ?int $timeout = null, bool $forcefull = false): sync_result {
        $factory = \core\lock\lock_config::get_lock_factory('local_keycloaksync');
        $lock = $factory->get_lock('phased_sync', 0);
        if (!$lock) {
            throw new \Exception('Another phased Keycloak sync is running.');
        }
        try {
            return $this->run_locked($dryrun, $timeout, $forcefull);
        } finally {
            $lock->release();
        }
    }

    private function run_locked(bool $dryrun, ?int $timeout, bool $forcefull): sync_result {
        $cursor = (string)get_config('local_keycloaksync', 'newuserscursor');
        if ($cursor !== '' && (!ctype_digit($cursor) || (int)$cursor <= 0)) {
            throw new \Exception('Invalid newuserscursor; refusing to reset creation checkpoint.');
        }
        $from = $cursor === '' ? 0 : (int)$cursor;
        $to = time() * 1000;
        if ($from > $to) {
            throw new \Exception('Creation checkpoint is in the future; check the server clock.');
        }
        $log = $this->logger;

        $fullhours = (int)(get_config('local_keycloaksync', 'fullreconcilehours') ?: 24);
        if ($fullhours < 1) {
            $fullhours = 24;
        }
        $removeabsent = get_config('local_keycloaksync', 'removeabsentusers');
        $removeabsent = $removeabsent === false ? false : (bool)$removeabsent;
        $lastfull = (int)((string)get_config('local_keycloaksync', 'lastfulltime') ?: 0);

        $gateclient = new keycloak_client($log, $timeout);
        $lastcountraw = (string)get_config('local_keycloaksync', 'lastseencount');
        $lastcount = ctype_digit($lastcountraw) ? (int)$lastcountraw : null;
        $currentcount = $gateclient->users_count();
        $fullnow = $forcefull || $lastfull === 0 || (time() - $lastfull) >= $fullhours * 3600;
        if ($lastcount !== null && $currentcount !== null && $currentcount < $lastcount) {
            $log("Keycloak user count decreased ({$lastcount} -> {$currentcount}); forcing full reconcile.");
            $fullnow = true;
        }
        if (!$fullnow && $lastcount !== null && $currentcount !== null && $currentcount === $lastcount) {
            $log("Keycloak user count unchanged ({$currentcount}); last full reconcile " .
                ($lastfull > 0 ? date('Y-m-d H:i', $lastfull) : 'never') . '; nothing to do.');
            $skip = new sync_result();
            $skip->message("Skipped: Keycloak user count unchanged ({$currentcount}).");
            return $skip;
        }

        $log("PHASE 1 START: createdTimestamp >= {$from} and < {$to}; dryrun=" . (int)$dryrun);
        if ($from === 0) {
            $log('Bootstrap: no successful checkpoint yet; all creation history is priority.');
        }
        if (!get_config('local_keycloaksync', 'servercreatedfilter')) {
            $log('Creation filter is local: all user pages must be read; only priority users have groups loaded.');
        }
        $client = new keycloak_client($log, $timeout, null, $from, $to);
        $syncer = new syncer();
        $first = $syncer->sync_rows($client->user_rows(), $dryrun, true);
        if (!$client->is_complete() || $first->skipped || $first->createdatskipped) {
            throw new \Exception('Phase 1 is incomplete; checkpoint unchanged and phase 2 blocked.');
        }
        if (!$dryrun) {
            set_config('newuserscursor', (string)$to, 'local_keycloaksync');
            if ($currentcount !== null) {
                set_config('lastseencount', (string)$currentcount, 'local_keycloaksync');
            }
        }
        $log("PHASE 1 OK: rows={$first->seen}, created={$first->created}, dates={$first->createdatupdated}" .
            ", skippednoemail={$first->skippednoemail}, skippedinvalid={$first->skippedinvalid}; " .
            ($dryrun ? 'checkpoint not written (dry run).' : "checkpoint={$to}."));
        if ($first->skippednoemail > 0) {
            $log("Skipped {$first->skippednoemail} users without email; they are not transferred to Moodle " .
                'and later runs pick them up once an email appears in Keycloak.');
        }

        if ($from === 0) {
            if ($removeabsent) {
                $this->remove_absent($client, $syncer, $first, $dryrun);
            }
            if (!$dryrun) {
                set_config('lastfulltime', (string)time(), 'local_keycloaksync');
            }
            $log('PHASE 2 OK: no older interval on bootstrap.');
            return $first;
        }
        if (!$fullnow) {
            $log("PHASE 2 SKIPPED: last full reconcile was less than {$fullhours} hours ago; new users only. " .
                'A full reconcile is forced when the user count decreases, on the daily interval, or with --force-full.');
            return $first;
        }

        $log("PHASE 2 START: createdTimestamp < {$from}; reconcile groups and original creation dates.");
        $client = new keycloak_client($log, $timeout, null, null, $from);
        $second = $syncer->sync_rows($client->user_rows(), $dryrun, true);
        if (!$client->is_complete() || $second->skipped || $second->createdatskipped) {
            throw new \Exception('Phase 2 is incomplete; phase 1 checkpoint remains saved.');
        }
        $log("PHASE 2 OK: rows={$second->seen}, created={$second->created}, dates={$second->createdatupdated}" .
            ", skippednoemail={$second->skippednoemail}, skippedinvalid={$second->skippedinvalid}.");

        $first->seenusernames = array_values(array_unique(array_merge(
            $first->seenusernames,
            $second->seenusernames
        )));
        if ($removeabsent) {
            $this->remove_absent($client, $syncer, $first, $dryrun);
        }
        if (!$dryrun) {
            set_config('lastfulltime', (string)time(), 'local_keycloaksync');
        }
        foreach (get_object_vars($second) as $key => $value) {
            if (is_int($value)) {
                $first->{$key} += $value;
            }
        }
        $first->messages = array_merge($first->messages, $second->messages);
        return $first;
    }

    private function remove_absent(keycloak_client $client, syncer $syncer, sync_result $result, bool $dryrun): void {
        $log = $this->logger;
        $seen = array_fill_keys($result->seenusernames, true);
        foreach ($syncer->managed_cohort_members() as $member) {
            $usernamekey = \core_text::strtolower((string)$member->username);
            $emailkey = \core_text::strtolower(trim((string)$member->email));
            if (isset($seen[$usernamekey]) || ($emailkey !== '' && isset($seen[$emailkey]))) {
                continue;
            }
            $exists = $client->user_exists((string)$member->username);
            if ($exists === null) {
                $log("Absent check for {$member->username} failed; will retry on the next full reconcile.");
                continue;
            }
            if ($exists) {
                $log("Member {$member->username} was not in the scan but still exists in Keycloak; keeping memberships.");
                continue;
            }
            if ($dryrun) {
                $result->message("Would remove {$member->username} (user id {$member->id}) from managed cohorts:" .
                    ' absent in Keycloak.');
                continue;
            }
            $n = $syncer->remove_from_managed((int)$member->id, $result);
            if ($n > 0) {
                $log("Removed {$member->username} from {$n} managed cohort(s): absent in Keycloak.");
            }
        }
    }
}
