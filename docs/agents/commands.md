# Commands (xitekit-php)

Run from the repository root. `XK_PHP=<wrapper>` runs the PHP steps through a wrapper (for
example a container with PHP 8.5); `docs/ci.md` lists the tools.

| Goal | Command |
|---|---|
| Install | `composer install` |
| Every required check (the merge gate) | `bash scripts/check-all.sh` (`XK_SKIP_GITLEAKS=1` without gitleaks) |
| Tests you touched | `vendor/bin/pest --filter <name>` or `vendor/bin/pest tests/Feature/Adapter/IdleTimeoutTest.php` |
| Format | `vendor/bin/pint src tests` (`--test` only checks) |
| Static analysis | `vendor/bin/phpstan analyse --no-progress` |
| Core stays framework-free | `bash scripts/check-layers.sh` |
| Spec pin matches `spec/` | `bash scripts/check-spec.sh` (`--from ../xitekit-spec` for a local checkout) |
| Repin the spec | edit `spec.lock` (version, commit, `schemaSha256`), then `bash scripts/sync-spec.sh --from ../xitekit-spec` |
| Agent docs and the contract map | `bash scripts/check-agents.sh` (`--from ../xitekit-spec`) |
| The access cases on another database | `XK_TEST_DATABASE_URL=pgsql://user:pass@127.0.0.1:5432/db vendor/bin/pest tests/Feature/Cases` (or `mysql://…`) |

## The database matrix

The access cases (`tests/Feature/Cases`) run on SQLite in memory by default. With
`XK_TEST_DATABASE_URL` set to a `pgsql://` or `mysql://` URL they run against that database
instead: every case drops all its tables and loads its seed (written for SQLite and adapted by
`tests/Support/CaseApp.php`). Use a database that holds nothing else. A release runs them on
all three (`docs/ci.md`, "Database matrix").

## After editing

- A new decision of the pinned spec, a moved class or test: update
  `docs/agents/contract-map.md`, then `bash scripts/check-agents.sh`.
- A new access case after a repin: run it from a test in `tests/Feature/Cases`
  (`tests/Feature/Cases/CoverageTest.php` fails otherwise).
- Behaviour: `CHANGELOG.md` under "Unreleased", the README if usage changes, the backlog row.
