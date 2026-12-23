<?php
// This file is part of Moodle - http://moodle.org/

namespace local_keycloaksync;

defined('MOODLE_INTERNAL') || die();

class syncer {
    private string $auth;
    private string $employeegroup;
    private string $clientplusgroup;
    private string $employeecohort;
    private string $clientcohort;
    private string $clientpluscohort;
    private string $createdatprofilefield;
    private bool $skipmissingemail;
    private bool $lowerusernames;
    /** @var \stdClass|false|null */
    private $createdatfield = null;
    private bool $createdatmissingreported = false;

    public function __construct() {
        $this->auth = get_config('local_keycloaksync', 'auth') ?: 'oauth2';
        $this->employeegroup = get_config('local_keycloaksync', 'employeegroup') ?: 'Employee';
        $this->clientplusgroup = get_config('local_keycloaksync', 'clientplusgroup') ?: 'Partner';
        $this->employeecohort = get_config('local_keycloaksync', 'employeecohort') ?: 'Employee';
        $this->clientcohort = get_config('local_keycloaksync', 'clientcohort') ?: 'Client';
        $this->clientpluscohort = get_config('local_keycloaksync', 'clientpluscohort') ?: 'Partner';
        $this->createdatprofilefield = get_config('local_keycloaksync', 'createdatprofilefield') ?: 'keycloak_created_at';
        $skipmissingemail = get_config('local_keycloaksync', 'skipmissingemail');
        $lowerusernames = get_config('local_keycloaksync', 'lowerusernames');
        $this->skipmissingemail = $skipmissingemail === false ? true : (bool)$skipmissingemail;
        $this->lowerusernames = $lowerusernames === false ? true : (bool)$lowerusernames;
    }

    /**
     * @param iterable<int, array<string, string>> $rows
     */
    public function sync_rows(iterable $rows, bool $dryrun = true, bool $strict = false): sync_result {
        global $DB;

        require_once(__DIR__ . '/../../../cohort/lib.php');
        require_once(__DIR__ . '/../../../user/lib.php');

        $result = new sync_result();
        $employeecohort = $this->require_cohort($this->employeecohort);
        $clientcohort = $this->require_cohort($this->clientcohort);
        $clientpluscohort = $this->require_cohort($this->clientpluscohort);
        if ($strict) {
            $field = $this->created_at_field($result);
            if (!$field || $field->datatype !== 'text') {
                throw new \Exception('Creation date requires an existing text profile field: ' . $this->createdatprofilefield);
            }
        }

        foreach ($rows as $line => $row) {
            $result->seen++;

            $username = $this->normalise_username($row['username'] ?? '');
            $email = trim($row['email'] ?? '');
            $groups = $this->parse_groups($row['groups'] ?? '');
            $isemployee = $this->has_group($groups, $this->employeegroup);
            $isclientplus = !$isemployee && $this->has_group($groups, $this->clientplusgroup);
            [$targetcohort, $targetlabel] = $this->target_cohort(
                $isemployee,
                $isclientplus,
                $employeecohort,
                $clientpluscohort,
                $clientcohort
            );
            $allcohorts = [
                $this->employeecohort => $employeecohort,
                $this->clientpluscohort => $clientpluscohort,
                $this->clientcohort => $clientcohort,
            ];

            if ($email === '' && !$this->skipmissingemail && $strict) {
                throw new \Exception("Line {$line}: missing email; phase cannot be marked complete.");
            }
            if ($email === '' && $this->skipmissingemail) {
                $result->skippednoemail++;
                $result->message("Line {$line}: skipped {$username} (Keycloak id " . (string)($row['user_id'] ?? '') .
                    '), email is empty; later runs pick it up once an email appears in Keycloak.');
                continue;
            }

            if ($username === '' && $email !== '') {
                $username = $this->normalise_username($email);
            }

            if ($username === '') {
                if ($strict) {
                    throw new \Exception("Line {$line}: missing username; phase cannot be marked complete.");
                }
                $result->skipped++;
                $result->message("Line {$line}: skipped row without username and email.");
                continue;
            }

            $keycloakid = (string)($row['user_id'] ?? '');
            $result->seenusernames[] = $username;
            if ($email !== '') {
                $result->seenusernames[] = \core_text::strtolower($email);
            }
            if (clean_param($username, PARAM_USERNAME) !== $username) {
                $result->skippedinvalid++;
                $result->message("Line {$line}: skipped {$username} (Keycloak id {$keycloakid}), username has characters" .
                    ' Moodle does not allow; fix it in Keycloak and later runs will pick the user up.');
                continue;
            }
            if ($email !== '' && !validate_email($email)) {
                $result->skippedinvalid++;
                $result->message("Line {$line}: skipped {$username} (Keycloak id {$keycloakid}), email '{$email}' is not a" .
                    ' valid address; fix it in Keycloak and later runs will pick the user up.');
                continue;
            }

            if ($strict && $this->keycloak_created_at_value($row) === null) {
                throw new \Exception("Line {$line}: invalid createdTimestamp; refusing a replacement date.");
            }
            $transaction = !$dryrun && $strict ? $DB->start_delegated_transaction() : null;
            try {
                $user = $this->find_user($email, $username);
                if ($user) {
                    $result->existing++;
                    $result->message("Line {$line}: found {$username}, target cohort {$targetlabel}.");
                } else {
                    if ($dryrun) {
                        $result->created++;
                        $result->message("Line {$line}: would create {$username}, target cohort {$targetlabel}.");
                        $this->preview_created_at($result, $row, null);
                        $result->message("  would add new user to cohort {$targetlabel}.");
                        continue;
                    }

                    $userid = $this->create_user($row, $username, $email);
                    $user = $DB->get_record('user', ['id' => $userid], '*', MUST_EXIST);
                    $result->created++;
                    $result->message("Line {$line}: created {$username}, target cohort {$targetlabel}.");
                }

                if ($dryrun) {
                    $this->preview_created_at($result, $row, (int)$user->id);
                    $this->preview_membership($result, (int)$user->id, (int)$targetcohort->id, $targetlabel, true);
                    foreach ($allcohorts as $label => $cohort) {
                        if ((int)$cohort->id === (int)$targetcohort->id) {
                            continue;
                        }
                        $this->preview_membership($result, (int)$user->id, (int)$cohort->id, $label, false);
                    }
                    continue;
                }

                $this->update_created_at($result, (int)$user->id, $row);

                if ($this->ensure_member((int)$targetcohort->id, (int)$user->id)) {
                    if ($isemployee) {
                        $result->employeeadded++;
                    } else if ($isclientplus) {
                        $result->clientplusadded++;
                    } else {
                        $result->clientadded++;
                    }
                }

                foreach ($allcohorts as $label => $cohort) {
                    if ((int)$cohort->id === (int)$targetcohort->id) {
                        continue;
                    }

                    if ($this->remove_member((int)$cohort->id, (int)$user->id)) {
                        $this->count_removed($result, $label);
                    }
                }
                if ($transaction !== null) {
                    $transaction->allow_commit();
                }
            } catch (\Throwable $e) {
                if ($transaction !== null && !$transaction->is_disposed()) {
                    $transaction->rollback($e);
                }
                throw $e;
            }
        }

        return $result;
    }

    /**
     * All non-deleted Moodle members of the three managed cohorts, deduplicated by user.
     *
     * @return \stdClass[]
     */
    public function managed_cohort_members(): array {
        global $DB;

        $members = [];
        foreach ([$this->employeecohort, $this->clientcohort, $this->clientpluscohort] as $idnumber) {
            $cohort = $this->require_cohort($idnumber);
            foreach ($DB->get_records('cohort_members', ['cohortid' => $cohort->id]) as $membership) {
                $user = $DB->get_record('user', ['id' => $membership->userid]);
                if ($user && !(int)$user->deleted) {
                    $members[(int)$user->id] = $user;
                }
            }
        }
        return array_values($members);
    }

    /**
     * Remove one user from every managed cohort; returns the number of cohorts changed.
     */
    public function remove_from_managed(int $userid, sync_result $result): int {
        $removed = 0;
        foreach ([$this->employeecohort, $this->clientcohort, $this->clientpluscohort] as $idnumber) {
            $cohort = $this->require_cohort($idnumber);
            if ($this->remove_member((int)$cohort->id, $userid)) {
                $this->count_removed($result, $idnumber);
                $removed++;
            }
        }
        if ($removed > 0) {
            $result->removedabsent++;
            $result->message("Removed user {$userid} from {$removed} managed cohort(s): absent in Keycloak.");
        }
        return $removed;
    }

    private function normalise_username(string $username): string {
        $username = trim($username);
        return $this->lowerusernames ? \core_text::strtolower($username) : $username;
    }

    /**
     * @return string[]
     */
    private function parse_groups(string $groups): array {
        $items = preg_split('/\s*,\s*/', trim($groups), -1, PREG_SPLIT_NO_EMPTY);
        return array_map(static fn($group) => trim($group, " \t\n\r\0\x0B/"), $items ?: []);
    }

    /**
     * @param string[] $groups
     */
    private function has_group(array $groups, string $needle): bool {
        foreach ($groups as $group) {
            if (\core_text::strtolower($group) === \core_text::strtolower($needle)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array{0: \stdClass, 1: string}
     */
    private function target_cohort(
        bool $isemployee,
        bool $isclientplus,
        \stdClass $employeecohort,
        \stdClass $clientpluscohort,
        \stdClass $clientcohort
    ): array {
        if ($isemployee) {
            return [$employeecohort, $this->employeecohort];
        }
        if ($isclientplus) {
            return [$clientpluscohort, $this->clientpluscohort];
        }
        return [$clientcohort, $this->clientcohort];
    }

    private function require_cohort(string $idnumber): \stdClass {
        global $DB;

        $cohort = $DB->get_record('cohort', ['idnumber' => $idnumber]);
        if (!$cohort) {
            throw new \coding_exception("Required cohort with idnumber '{$idnumber}' was not found.");
        }
        return $cohort;
    }

    private function find_user(string $email, string $username): ?\stdClass {
        global $CFG, $DB;

        $conditions = ['deleted' => 0, 'mnethostid' => $CFG->mnet_localhost_id];
        if ($email !== '') {
            $users = $DB->get_records('user', $conditions + ['email' => $email], 'id ASC', '*', 0, 1);
            if ($users) {
                return reset($users);
            }
        }

        if ($username !== '') {
            $users = $DB->get_records('user', $conditions + ['username' => $username], 'id ASC', '*', 0, 1);
            if ($users) {
                return reset($users);
            }
        }

        return null;
    }

    private function create_user(array $row, string $username, string $email): int {
        global $CFG;

        $firstname = trim($row['firstname'] ?? $row['firstName'] ?? $row['first_name'] ?? '');
        $lastname = trim($row['lastname'] ?? $row['lastName'] ?? $row['last_name'] ?? '');

        if ($firstname === '') {
            $firstname = $this->fallback_firstname($username, $email);
        }
        if ($lastname === '') {
            $lastname = '.';
        }

        $user = (object)[
            'auth' => $this->auth,
            'confirmed' => 1,
            'mnethostid' => $CFG->mnet_localhost_id,
            'username' => $username,
            'password' => AUTH_PASSWORD_NOT_CACHED,
            'email' => $email,
            'firstname' => $firstname,
            'lastname' => $lastname,
        ];

        return user_create_user($user, false, false);
    }

    private function preview_created_at(sync_result $result, array $row, ?int $userid): void {
        $value = $this->keycloak_created_at_value($row);
        if ($value === null) {
            $result->createdatskipped++;
            $result->message('  would skip keycloak_created_at, createdTimestamp is empty.');
            return;
        }

        if (!$this->created_at_field($result)) {
            $result->createdatskipped++;
            return;
        }

        $target = $userid === null ? 'created user' : "user {$userid}";
        $result->message("  would set profile field {$this->createdatprofilefield} for {$target}: {$value}.");
    }

    private function update_created_at(sync_result $result, int $userid, array $row): void {
        global $DB;

        $value = $this->keycloak_created_at_value($row);
        if ($value === null) {
            $result->createdatskipped++;
            return;
        }

        $field = $this->created_at_field($result);
        if (!$field) {
            $result->createdatskipped++;
            return;
        }

        $conditions = ['userid' => $userid, 'fieldid' => $field->id];
        $existing = $DB->get_record('user_info_data', $conditions);
        if ($existing && (string)$existing->data === $value) {
            return;
        }

        if ($existing) {
            $existing->data = $value;
            $existing->dataformat = 0;
            $DB->update_record('user_info_data', $existing);
        } else {
            $record = (object)[
                'userid' => $userid,
                'fieldid' => $field->id,
                'data' => $value,
                'dataformat' => 0,
            ];
            $DB->insert_record('user_info_data', $record);
        }

        $result->createdatupdated++;
    }

    private function keycloak_created_at_value(array $row): ?string {
        $created = trim((string)($row['createdTimestamp'] ?? ''));
        if ($created === '' || !is_numeric($created)) {
            return null;
        }

        $seconds = (int)floor(((int)$created) / 1000);
        if ($seconds <= 0) {
            return null;
        }

        return gmdate('Y-m-d H:i:s', $seconds);
    }

    /**
     * @return \stdClass|false
     */
    private function created_at_field(sync_result $result) {
        global $DB;

        if ($this->createdatfield !== null) {
            return $this->createdatfield;
        }

        $this->createdatfield = $DB->get_record('user_info_field', ['shortname' => $this->createdatprofilefield]);
        if (!$this->createdatfield && !$this->createdatmissingreported) {
            $result->message("Profile field {$this->createdatprofilefield} was not found; Keycloak created date was not saved.");
            $this->createdatmissingreported = true;
        }

        return $this->createdatfield;
    }

    private function fallback_firstname(string $username, string $email): string {
        $source = $email !== '' ? preg_replace('/@.*/', '', $email) : $username;
        $source = trim((string)$source);
        return $source !== '' ? $source : 'Imported';
    }

    private function ensure_member(int $cohortid, int $userid): bool {
        global $DB;

        if ($DB->record_exists('cohort_members', ['cohortid' => $cohortid, 'userid' => $userid])) {
            return false;
        }
        cohort_add_member($cohortid, $userid);
        return true;
    }

    private function remove_member(int $cohortid, int $userid): bool {
        global $DB;

        if (!$DB->record_exists('cohort_members', ['cohortid' => $cohortid, 'userid' => $userid])) {
            return false;
        }
        cohort_remove_member($cohortid, $userid);
        return true;
    }

    private function count_removed(sync_result $result, string $label): void {
        if ($label === $this->employeecohort) {
            $result->employeeremoved++;
        } else if ($label === $this->clientpluscohort) {
            $result->clientplusremoved++;
        } else if ($label === $this->clientcohort) {
            $result->clientremoved++;
        }
    }

    private function preview_membership(
        sync_result $result,
        int $userid,
        int $cohortid,
        string $cohortlabel,
        bool $shouldbe
    ): void {
        global $DB;

        $exists = $DB->record_exists('cohort_members', ['cohortid' => $cohortid, 'userid' => $userid]);
        if ($shouldbe && !$exists) {
            $result->message("  would add user {$userid} to cohort {$cohortlabel}.");
        }
        if (!$shouldbe && $exists) {
            $result->message("  would remove user {$userid} from cohort {$cohortlabel}.");
        }
    }
}
