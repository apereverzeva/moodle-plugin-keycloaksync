# Keycloak Sync

**Moodle local plugin** · local_keycloaksync · 0.7.0 (Alpha)

Provision Moodle accounts and manage cohort membership from a Keycloak directory.

The scheduled job checks the directory count, fetches new accounts and periodically reconciles the full directory. A separate CLI command can import CSV. Sign-in is configured independently.

## Install in a test environment

Use a clean, isolated Moodle instance. Minimum Moodle build from version.php is 2025041400. Copy the repository contents into local/keycloaksync/ so version.php sits directly inside that directory. Open Site administration → Notifications and finish setup. Use synthetic data only.

## Smoke test

On a disposable Moodle instance with cron paused, create sample cohorts and a timestamp field. Configure your own test realm and read-only service account in Moodle settings. Do not store credentials here. Run php local/keycloaksync/cli/sync_keycloak.php without --execute and inspect the proposed changes. Check a new account, an unchanged account and a missing email. Keep logs private.

## Scope and limitations

Review copy only. The scheduled task and absent-user removal default to off for a new installation. Explicit existing settings may still apply. Do not connect a production directory or enable unattended reconciliation during review.

## Project

Developed by Anna Pereverzeva. English and Russian language packs are included. This is a sanitised source snapshot, not an official Moodle distribution.
