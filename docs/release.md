# Releases (Packagist)

Nothing here is done without the owner's word for that action: no tag, no GitHub Release, no
Packagist change. Cloud sessions cannot push tags. This file lists what is ready and what the
owner does, so a release is a short, checked sequence.

The package is `xitedev/xitekit` on Packagist. Packagist reads versions from the repository's
tags (`composer.json` carries no `version`); the Packagist GitHub hook publishes a tag once it is
pushed. The dist archive holds only `src/`, `config/`, `database/`, `README.md`, `LICENSE`,
`CHANGELOG.md`, `SECURITY.md` and `composer.json` (`.gitattributes` `export-ignore`).

## Versioning

Independent semver, mapped to a spec 1.x minor in the README "Conformance" and
"Compatibility" tables (spec D118). A minor adopts a new spec minor or adds API; a patch fixes;
a Laravel major is a minor when the public API does not break. No pre-release tags unless a
consumer needs an early pin (the owner's call).

## Preparing a release (a pull request)

1. `CHANGELOG.md`: move "Unreleased" under `## [X.Y.Z] - YYYY-MM-DD`, with one line on the spec
   it conforms to.
2. README: the conformance row `` | `X.Y.Z` | `<spec>` | … `` and the compatibility table.
3. `bash scripts/check-all.sh`, and the access cases on PostgreSQL and MySQL
   (`docs/ci.md`, "Database matrix").
4. Merge; the CI workflow on `main` must be green.
5. On the merged commit: `bash scripts/check-release.sh vX.Y.Z`.

## The owner's steps

```sh
git fetch origin main
git checkout <merged commit>
bash scripts/check-release.sh vX.Y.Z
# confirm the CHANGELOG date is the tag date; without a signing key use -a instead of -s
git tag -s vX.Y.Z <merged commit> -m "xitekit-php X.Y.Z"
git push origin vX.Y.Z
gh release create vX.Y.Z --verify-tag --title "xitekit-php X.Y.Z" --notes-file <the CHANGELOG section>
```

Then check that packagist.org/packages/xitedev/xitekit lists the version, and that a fresh
Laravel 13 application installs it: `composer require xitedev/xitekit:^X.Y`.

Once, before the first release: the `xitedev` vendor on Packagist (reserved), the repository
submitted there, and the Packagist GitHub hook enabled for it.
