# AGENTS.md

Bulk Plugin Installer is a WordPress plugin. It lets an admin upload and install many plugin ZIP files in one operation, with preview, rollback and profiles.

## Check command

```bash
composer install
vendor/bin/phpunit
```

This runs 726 tests in about 5 seconds. Integration and end-to-end tests run only in GitHub CI.

## Stack notes

- CI tests these versions:
  - `.github/workflows/integration.yml`: PHP 8.3, 8.4 and 8.5 against WordPress 6.8, 6.9, 7.0, 7.1 and 7.2.
  - `.github/workflows/e2e.yml`: WordPress Playground with PHP 8.3 + WP 6.9, and PHP 8.4 + WP 7.0, 7.1 and 7.2.
- Tests live in `tests/Unit`, `tests/Property` and `tests/e2e`. The bootstrap and stubs are in `tests/`.
- `bin/build-plugin.sh` builds the release package.
- Releases are published from `v*` tags created by the owner; agents do not create tags or stable releases (ask the owner to tag one when a release is needed).

## Dismissed findings

Dismissed findings are recorded in `.factory/dismissals.md`.
