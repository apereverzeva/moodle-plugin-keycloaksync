<?php
// This file is part of Moodle - http://moodle.org/

namespace local_keycloaksync;

defined('MOODLE_INTERNAL') || die();

class sync_result {
    public int $seen = 0;
    public int $created = 0;
    public int $existing = 0;
    public int $skipped = 0;
    public int $skippednoemail = 0;
    public int $skippedinvalid = 0;
    public int $employeeadded = 0;
    public int $clientadded = 0;
    public int $clientplusadded = 0;
    public int $employeeremoved = 0;
    public int $clientremoved = 0;
    public int $clientplusremoved = 0;
    public int $createdatupdated = 0;
    public int $createdatskipped = 0;
    public int $removedabsent = 0;

    /** @var string[] lowercased usernames and emails seen in Keycloak during the pass */
    public array $seenusernames = [];

    /** @var string[] */
    public array $messages = [];

    public function message(string $message): void {
        $this->messages[] = $message;
    }
}
