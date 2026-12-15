# CI and local checks

`scripts/check-all.sh` is the merge gate: every change runs it before it is pushed. The
workflow `.github/workflows/ci.yml` runs the same checks on every push to `main`, on pull
requests into `main` from branches of this repository, and by hand (`workflow_dispatch`).

## Local tools

PHP 8.5 with `intl`, `mbstring`, `pdo_sqlite`, `pdo_pgsql`, `pdo_mysql`, `bcmath`, `zip`;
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
image's own sources plus the system libraries they need. Rules as in the other xitekit
repositories: no secrets, `contents: read`, `persist-credentials: false`, third-party actions
pinned by full commit SHA, a timeout on every job, a superseded run cancelled.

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
