# Contributing

Thanks for helping. xitekit-php implements the [xitekit spec](https://github.com/xitedev/xitekit-spec)
for Laravel; the spec decides the contract, this repository follows the pinned commit.

## Before you start

- **Security issues** go through private vulnerability reporting, never a public issue: see
  [`SECURITY.md`](SECURITY.md).
- **Contract questions** (what a payload may contain) belong in the spec repository. A change
  here follows the pinned spec (`spec.lock`, `spec/`) and never diverges from it silently.
- Keep one topic per change. Nothing runs on a pull request automatically, so run the checks
  locally and say so in the description.

## Checks

PHP 8.5 with `intl`, `mbstring`, `pdo_sqlite` (and `pdo_pgsql`, `pdo_mysql` for the database
matrix), Composer 2, `ripgrep` and gitleaks 8.28.0 ([`docs/ci.md`](docs/ci.md)).

```sh
composer install
scripts/check-all.sh                       # every required check
XK_SKIP_GITLEAKS=1 scripts/check-all.sh    # without gitleaks installed
vendor/bin/pest --filter Spec              # the tests you touched
```

## Code

- Follow the neighbouring code. Security lives in the package and fails closed: a payload the
  spec forbids is refused, never sent half-checked.
- Add tests for behaviour, including the denial cases (hidden, masked, out of scope).
- Data in tests, fixtures and the workbench is synthetic (`example.test`). No private names
  (applications, companies, hosts, people) anywhere in the repository; say "a downstream app".
- New runtime dependencies need a reason in the pull request and an MIT-compatible licence.

## Commits

- Conventional Commits in English (`feat(core): …`, `fix(laravel): …`, `docs: …`).
- No `Co-authored-by`, `Made-with`, `Generated-with` or similar trailers
  (`scripts/check-all.sh` refuses the known ones).
- Maintainers put their task id (`XIT-NNN`) in the commit title; outside contributors do not
  need one.

## Licence

By contributing you agree that your contribution is licensed under the MIT License of this
repository ([`LICENSE`](LICENSE)).
