# CI and local checks

`scripts/check-all.sh` is the merge gate: every change runs it before it is pushed. The
workflow `.github/workflows/ci.yml` runs the same checks on every push to `main`, on pull
requests into `main` from branches of this repository, and by hand (`workflow_dispatch`).

## Local tools

PHP 8.5 with `intl`, `mbstring`, `pdo_sqlite`, `pdo_pgsql`, `pdo_mysql`, `bcmath`, `zip`, `exif` (spatie/laravel-medialibrary);
Composer 2; `ripgrep`; gitleaks 8.28.0 (or `XK_SKIP_GITLEAKS=1`). `XK_PHP` names a wrapper
that runs the PHP steps elsewhere (for example in a container), `XK_TEST_FILTER` narrows the
tests while iterating, `XITEKIT_SPEC_DIR` points `check-spec.sh` at a local spec checkout.

Run only the tests a change touches while iterating; the whole suite before a merge.

`composer.lock` is not committed (a library), so `composer audit` checks what the last
`composer install` resolved; abandoned packages are reported, not failed. The Composer phar of
the workflow is checked against the sha256 that getcomposer.org publishes next to it, a
same-host check; pin the hash in the workflow once it is confirmed from a second source.

## Workflow

The runner host needs Docker (container jobs). Fork pull requests are skipped by the job's fork guard
(`github.event.pull_request.head.repo.full_name == github.repository`), so the workflow holds no secrets and the runner group should allow this repository
only.

One job in the self-hosted runners (`runs-on: [self-hosted, linux, x64]`), inside the official
`php:8.5-cli` image pinned by digest, extensions built with `docker-php-ext-install` from the
image's own sources plus the system libraries they need. `intl` is built against ICU 78.3 (CLDR 48.0), the official unicode-org binary
release checked against a pinned sha256, because the spec's money vectors record that version
and Debian's ICU 76 formats some currencies with other fraction digits (HUF). Rules as in the other xitekit
repositories: no secrets, `contents: read`, `persist-credentials: false`, third-party actions
pinned by full commit SHA, a timeout on every job, a superseded run cancelled.

## Host state

Every job of `ci.yml` runs in its container; nothing is shared with the host or between jobs
except what the GitHub runner itself bind-mounts into every job container: the work directory
(`/__w`, with the checkout, `_temp`, `_actions` and the tool cache `_tool`), the job's
`HOME` (`/github/home`) and `/var/run/docker.sock`. The workflows keep their own state off
those mounts: `GIT_CONFIG_GLOBAL`, `XDG_CACHE_HOME`, `COMPOSER_HOME` point into the container's `/tmp`, so
`git config --global` (the `safe.directory` step), caches and tools vanish with the
container. The checkout is cleaned (`git clean -ffdx`) by `actions/checkout` at the start of
every job. The Docker socket mount is added by the runner and cannot be removed from a
workflow; no job uses it (none runs `docker`), so the runner host should drop it (runner
container hooks, a Docker socket proxy, rootless Docker) or be one throwaway VM per job. That
is a runner setting, not a workflow one.

## Database matrix

The access cases run on SQLite in `scripts/check-all.sh`. A release, and any change to the
case workbench (`tests/Support/`) or to SQL the package builds, also runs them on PostgreSQL
and MySQL:

```sh
XK_TEST_DATABASE_URL=pgsql://user:pass@127.0.0.1:5432/xk_cases vendor/bin/pest tests/Feature/Cases
XK_TEST_DATABASE_URL=mysql://user:pass@127.0.0.1:3306/xk_cases vendor/bin/pest tests/Feature/Cases
```

Each case drops every table of that database and loads its seed, so point it at a database
that holds nothing else. The seeds are written for SQLite; `tests/Support/CaseApp.php` adapts
them (identity columns on PostgreSQL, `AUTO_INCREMENT` and `VARCHAR` keys on MySQL). MySQL
ignores an inline `REFERENCES`, which one negative control of the child-form tests shows. The
workflow does not run the matrix yet; versions checked so far: PostgreSQL 16, MySQL 8.0.

## Data-dependent strings

Money and phone display strings depend on ICU, CLDR and libphonenumber data. The spec records
the versions its vectors were made with; a run compares those strings only when its own
versions match, and warns otherwise (spec `docs/fixtures.md`).

Runner egress for this workflow: the Docker Hub registry, `deb.debian.org` (system libraries),
`getcomposer.org` (Composer 2.8.12, checked against its published sha256), GitHub release assets (`release-assets.githubusercontent.com`, gitleaks 8.28.0, pinned sha256),
`repo.packagist.org` and GitHub (`github.com`, `api.github.com`, `codeload.github.com`) for
the packages. Allowing them is an owner step.

## Cloud sessions

Cloud containers have PHP 8.3 only and no route to `deb.debian.org`. The recipe: start
`dockerd`, build an image from `ubuntu:26.04` with HTTPS apt sources and the session's CA
bundle (`Acquire::https::CAInfo`), `--network host` with the session proxy, install
`php8.5-{cli,intl,mbstring,xml,curl,sqlite3,pgsql,mysql,zip,bcmath}`, and run Composer with
`use-github-api: false` and `preferred-install: source` (GitHub zip downloads are refused);
then `XK_PHP=<wrapper> scripts/check-all.sh`.
