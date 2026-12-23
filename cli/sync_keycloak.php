<?php
// This file is part of Moodle - http://moodle.org/

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options, $unrecognized] = cli_get_params(
    [
        'execute' => false,
        'force-full' => false,
        'created-from' => null,
        'created-to' => null,
        'created-today' => false,
        'max-users' => null,
        'timeout' => null,
        'verbose' => false,
        'help' => false,
    ],
    [
        'x' => 'execute',
        'F' => 'created-from',
        'T' => 'created-to',
        'm' => 'max-users',
        't' => 'timeout',
        'v' => 'verbose',
        'h' => 'help',
    ]
);

if ($unrecognized) {
    $unrecognized = implode("\n  ", $unrecognized);
    cli_error("Unrecognized options:\n  {$unrecognized}");
}

if ($options['help']) {
    $help = "Synchronise Moodle users and cohorts directly from Keycloak Admin API.

Configure the plugin settings first:
  keycloakbaseurl, realm, clientid, clientsecret

Options:
  --execute, -x    Apply changes. Without this option the command is dry-run.
  --force-full     Skip the count gate and force the full reconcile (phase 2 + removals).
  --created-today  Read only users created today in the server/PHP timezone.
  --created-from   Read only users created on or after this date, format YYYY-MM-DD.
  --created-to     Read only users created before this date, format YYYY-MM-DD.
  --verbose, -v    Print Keycloak request and progress logs.
  --max-users, -m  Stop after reading this many enabled Keycloak users.
  --timeout, -t    Override per-request timeout in seconds.
  --help, -h       Show this help.

Examples:
  php local/keycloaksync/cli/sync_keycloak.php
  php local/keycloaksync/cli/sync_keycloak.php --created-today --verbose
  php local/keycloaksync/cli/sync_keycloak.php --created-from=2026-05-29 --created-to=2026-05-30
  php local/keycloaksync/cli/sync_keycloak.php --verbose --max-users=20
  php local/keycloaksync/cli/sync_keycloak.php --execute
";
    cli_writeln($help);
    exit(0);
}

$dryrun = empty($options['execute']);
$verbose = !empty($options['verbose']);
$timeout = $options['timeout'] !== null ? (int)$options['timeout'] : null;
$maxusers = $options['max-users'] !== null ? (int)$options['max-users'] : null;
$createdrange = local_keycloaksync_cli_created_range($options);
$logger = $verbose ? static function(string $message): void {
    cli_writeln($message);
} : null;

try {
    $limited = $maxusers !== null || $createdrange['from'] !== null || $createdrange['to'] !== null;
    if ($limited && !$dryrun) {
        throw new \Exception('Date filters and --max-users are diagnostic dry-run options only; use unfiltered --execute for both phases.');
    }
    if (!$limited) {
        $result = (new \local_keycloaksync\phased_sync($logger))->run($dryrun, $timeout, !empty($options['force-full']));
    } else {
        cli_writeln('Diagnostic single-pass dry run; no phase checkpoint will be written.');
        $client = new \local_keycloaksync\keycloak_client(
            $logger,
            $timeout,
            $maxusers,
            $createdrange['from'],
            $createdrange['to']
        );
        $syncer = new \local_keycloaksync\syncer();
        $result = $syncer->sync_rows($client->user_rows(), $dryrun);
    }
} catch (\Throwable $exception) {
    cli_error($exception->getMessage());
}

cli_writeln($dryrun ? 'DRY RUN: no changes were written.' : 'EXECUTE: changes were written.');
cli_writeln("Rows seen: {$result->seen}");
cli_writeln("Users created: {$result->created}");
cli_writeln("Users existing: {$result->existing}");
cli_writeln("Rows skipped: {$result->skipped}");
cli_writeln("Rows skipped without email: {$result->skippednoemail}");
cli_writeln("Rows skipped with invalid username or email: {$result->skippedinvalid}");
cli_writeln("Employee memberships added: {$result->employeeadded}");
cli_writeln("Partner memberships added: {$result->clientplusadded}");
cli_writeln("Client memberships added: {$result->clientadded}");
cli_writeln("Employee memberships removed: {$result->employeeremoved}");
cli_writeln("Partner memberships removed: {$result->clientplusremoved}");
cli_writeln("Client memberships removed: {$result->clientremoved}");
cli_writeln("Keycloak created dates updated: {$result->createdatupdated}");
cli_writeln("Keycloak created dates skipped: {$result->createdatskipped}");
cli_writeln("Absent users removed from managed cohorts: {$result->removedabsent}");

foreach ($result->messages as $message) {
    cli_writeln($message);
}

/**
 * @param array<string, mixed> $options
 * @return array{from: int|null, to: int|null}
 */
function local_keycloaksync_cli_created_range(array $options): array {
    if (!empty($options['created-today'])) {
        $from = new \DateTimeImmutable('today');
        $to = $from->modify('+1 day');
        return [
            'from' => ((int)$from->format('U')) * 1000,
            'to' => ((int)$to->format('U')) * 1000,
        ];
    }

    $from = null;
    $to = null;
    if (!empty($options['created-from'])) {
        $fromdate = \DateTimeImmutable::createFromFormat('!Y-m-d', (string)$options['created-from']);
        if (!$fromdate) {
            cli_error('Invalid --created-from date. Expected YYYY-MM-DD.');
        }
        $from = ((int)$fromdate->format('U')) * 1000;
    }
    if (!empty($options['created-to'])) {
        $todate = \DateTimeImmutable::createFromFormat('!Y-m-d', (string)$options['created-to']);
        if (!$todate) {
            cli_error('Invalid --created-to date. Expected YYYY-MM-DD.');
        }
        $to = ((int)$todate->format('U')) * 1000;
    }

    return ['from' => $from, 'to' => $to];
}
