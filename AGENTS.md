# AGENTS.md: xitekit-php

Instructions for coding agents working in this repository.

## What this is

The PHP (Laravel) backend of xitekit, a server-driven admin and cabinet UI toolkit. The
contract lives in [xitekit-spec](https://github.com/xitedev/xitekit-spec), pinned in
`spec.lock` and vendored under `spec/` (tests only). The renderer is
[xitekit-vue](https://github.com/xitedev/xitekit-vue). The reference backend is
[xitekit-rs](https://github.com/xitedev/xitekit-rs): when the spec leaves room, port its
behaviour. `docs/agents/contract-map.md` maps every spec decision to code and tests here; the
plan is `docs/backlog.md`. Building an application on the package:
`docs/agents/building-apps.md`; before every push: `docs/agents/security-checklist.md`.

## Map

| Path | What |
|---|---|
| `src/Core/` | Wire types and builders, framework-free (`scripts/check-layers.sh`) |
| `src/Laravel/` | The adapter: `XitekitServiceProvider`, middleware, endpoints, auth flows |
| `src/Testing/` | The case runner and test helpers (from PHP-4) |
| `config/xitekit.php` | Package settings; every default is the safe one |
| `tests/Unit`, `tests/Feature` | Pest tests; Feature tests boot the workbench app |
| `workbench/` | The test application (orchestra/testbench) |
| `spec.lock`, `spec/` | The pinned spec, byte for byte |
| `scripts/` | `check-all.sh` and the checks it runs, `sync-spec.sh`, `check-spec.sh` |
| `docs/backlog.md` | Task index (PHP-n with XIT-NNN) and briefs |
| `docs/ci.md` | Local gate, CI workflow, database matrix, cloud recipe |
| `docs/agents/` | Commands, contract map, app guide, security checklist, how-tos |

## Commands

```sh
composer install
scripts/check-all.sh                       # every required check, before every push
XK_SKIP_GITLEAKS=1 scripts/check-all.sh    # without gitleaks
vendor/bin/pest --filter <name>            # the tests you touched
bash scripts/sync-spec.sh --from ../xitekit-spec   # repin after editing spec.lock
bash scripts/check-agents.sh --from ../xitekit-spec # agent docs and the contract map
```

## Rules

1. **Contract first.** The spec decides what a payload may contain. Follow the pinned commit
   exactly; never decide a spec question here, never edit `spec/` by hand.
2. **Fail closed.** A payload the spec forbids is refused. Security checks live in the package,
   not in applications. Hidden or gated parts are absent, never sent disabled.
3. **Scope every key.** A helper that takes a key from the client checks it through a scope;
   out of scope answers exactly like unknown.
4. **Tests with the change**, including denial and fail-closed cases; the cases of the spec are
   the acceptance tests.
5. **One task, one pull request.** The coordinator issues task numbers (`XIT-NNN`); never invent
   one. Conventional Commits in English with the number in the title, squash-merged.
6. **Review before merge.** `scripts/check-all.sh`, then an independent review of the diff
   (a security review for security tasks); record the outcome in the PR body.
7. **CI runs on push.** Pushes to `main` and pull requests start `CI`; never start it by hand (`docs/ci.md`).
8. **Docs move with code.** README, `CHANGELOG.md`, the backlog row, the contract map.

## Never

- Print, log or commit secrets or tokens. Do not weaken gitleaks.
- Name private applications, companies, hosts or people anywhere in the repository or a
  commit. Say "a downstream app". Test data is synthetic (`example.test`).
- Add `Co-authored-by`, `Made-with`, `Generated-with`, `Claude-Session` or similar trailers.
- Use `git config --global`. Set the identity only in this repository.
- Tag, publish to Packagist, merge or change repository settings without the owner's word for
  that action (merging under a standing permission counts).
