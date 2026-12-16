#!/usr/bin/env bash
# Every check a change must pass before it is pushed (docs/ci.md). CI is manual-only; this
# script is the merge gate and the manual workflow runs the same commands.
#
#   scripts/check-all.sh                          PHP 8.5 on PATH
#   XK_PHP=xphp scripts/check-all.sh              run PHP steps through a wrapper (e.g. a container)
#   XK_SKIP_GITLEAKS=1 scripts/check-all.sh       when gitleaks is not installed locally
#   XK_TEST_FILTER=Core scripts/check-all.sh      only the tests matching a filter (local iterations)
set -euo pipefail
cd "$(dirname "$0")/.."

step() { printf '\n== %s\n' "$*"; }
need() { command -v "$1" >/dev/null || { echo "check-all: tool \`$1\` is missing ($2)" >&2; exit 1; }; }
run() { ${XK_PHP:-} "$@"; }

need rg "install ripgrep"
need git "install git"
need perl "install perl (check-agents)"

step php
run php -r 'version_compare(PHP_VERSION, "8.5.0", ">=") || exit(1); echo PHP_VERSION, " ICU ", INTL_ICU_VERSION, PHP_EOL;'
step composer
run composer validate --strict --no-check-lock
run composer audit --no-interaction --abandoned=report
step pint
run vendor/bin/pint --test
step phpstan
run vendor/bin/phpstan analyse --no-progress --memory-limit=1G
step layers
bash scripts/check-layers.sh
step test
if [ -n "${XK_TEST_FILTER:-}" ]; then
  run vendor/bin/pest --filter "$XK_TEST_FILTER"
else
  run vendor/bin/pest
fi
step check-spec
bash scripts/check-spec.sh ${XITEKIT_SPEC_DIR:+--from "$XITEKIT_SPEC_DIR"}
step check-agents
bash scripts/check-agents.sh ${XITEKIT_SPEC_DIR:+--from "$XITEKIT_SPEC_DIR"}
step scrub
bash scripts/check-scrub.sh
step license
bash scripts/check-license.sh
step vendor
if [ -n "$(git ls-files vendor)" ]; then
  echo "check-all: files under vendor/ are tracked; Composer's vendor/ is never committed" >&2
  exit 1
fi
step trailers
if ! git rev-parse --verify -q origin/main >/dev/null; then
  echo "check-all: origin/main not found; fetch it so the trailer check has a range" >&2
  exit 1
fi
if git log --format='%ae%n%B' origin/main..HEAD \
  | grep -inE '^(co-authored-by|made-with|generated-with|claude-session):|generated with .*claude|noreply@anthropic\.com'; then
  echo "check-all: a commit not yet on origin/main carries an AI or co-author trailer" >&2
  exit 1
fi
if [ "${XK_SKIP_GITLEAKS:-}" != 1 ]; then
  need gitleaks "gitleaks 8.28.0, see docs/ci.md"
  [ "$(gitleaks version | sed 's/^v//')" = 8.28.0 ] || { echo "check-all: gitleaks 8.28.0 expected" >&2; exit 1; }
  step gitleaks
  gitleaks detect --source . --verbose --redact --exit-code 1
  gitleaks dir . --verbose --redact --exit-code 1
fi
printf '\ncheck-all: every check passed\n'
