<?php
// This file is part of Moodle - http://moodle.org/

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

[$options, $unrecognized] = cli_get_params(
    [
        'file' => null,
        'delimiter' => ';',
        'execute' => false,
        'help' => false,
    ],
    [
        'f' => 'file',
        'd' => 'delimiter',
        'x' => 'execute',
        'h' => 'help',
    ]
);

if ($unrecognized) {
    $unrecognized = implode("\n  ", $unrecognized);
    cli_error("Unrecognized options:\n  {$unrecognized}");
}

if ($options['help'] || empty($options['file'])) {
    $help = "Synchronise Moodle users and cohorts from a Keycloak CSV export.

Required CSV columns:
  user_id;username;email;groups

Optional name columns:
  firstname, lastname, firstName, lastName, first_name, last_name

Options:
  --file, -f       Path to CSV file.
  --delimiter, -d  CSV delimiter, default ';'.
  --execute, -x    Apply changes. Without this option the command is dry-run.
  --help, -h       Show this help.

Examples:
  php local/keycloaksync/cli/sync_csv.php --file=/tmp/keycloak.csv
  php local/keycloaksync/cli/sync_csv.php --file=/tmp/keycloak.csv --execute
";
    cli_writeln($help);
    exit(0);
}

$dryrun = empty($options['execute']);
$rows = \local_keycloaksync\csv_reader::rows($options['file'], $options['delimiter']);
$syncer = new \local_keycloaksync\syncer();
$result = $syncer->sync_rows($rows, $dryrun);

cli_writeln($dryrun ? 'DRY RUN: no changes were written.' : 'EXECUTE: changes were written.');
cli_writeln("Rows seen: {$result->seen}");
cli_writeln("Users created: {$result->created}");
cli_writeln("Users existing: {$result->existing}");
cli_writeln("Rows skipped: {$result->skipped}");
cli_writeln("Employee memberships added: {$result->employeeadded}");
cli_writeln("Partner memberships added: {$result->clientplusadded}");
cli_writeln("Client memberships added: {$result->clientadded}");
cli_writeln("Employee memberships removed: {$result->employeeremoved}");
cli_writeln("Partner memberships removed: {$result->clientplusremoved}");
cli_writeln("Client memberships removed: {$result->clientremoved}");
cli_writeln("Keycloak created dates updated: {$result->createdatupdated}");
cli_writeln("Keycloak created dates skipped: {$result->createdatskipped}");

foreach ($result->messages as $message) {
    cli_writeln($message);
}
