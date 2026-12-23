<?php
// This file is part of Moodle - http://moodle.org/

namespace local_keycloaksync\task;

defined('MOODLE_INTERNAL') || die();

class sync_keycloak_task extends \core\task\scheduled_task {
    public function get_name(): string {
        return get_string('task:sync_keycloak', 'local_keycloaksync');
    }

    public function execute(): void {
        $logger = static function(string $message): void {
            mtrace($message);
        };

        mtrace('Starting Keycloak sync.');

        $result = (new \local_keycloaksync\phased_sync($logger))->run(false);

        mtrace("Rows seen: {$result->seen}");
        mtrace("Users created: {$result->created}");
        mtrace("Users existing: {$result->existing}");
        mtrace("Rows skipped: {$result->skipped}");
        mtrace("Employee memberships added: {$result->employeeadded}");
        mtrace("Partner memberships added: {$result->clientplusadded}");
        mtrace("Client memberships added: {$result->clientadded}");
        mtrace("Employee memberships removed: {$result->employeeremoved}");
        mtrace("Partner memberships removed: {$result->clientplusremoved}");
        mtrace("Client memberships removed: {$result->clientremoved}");
        mtrace("Keycloak created dates updated: {$result->createdatupdated}");
        mtrace("Keycloak created dates skipped: {$result->createdatskipped}");
        mtrace('Finished Keycloak sync.');
    }
}
