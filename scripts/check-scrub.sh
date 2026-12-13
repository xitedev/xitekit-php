#!/usr/bin/env bash
# Fails when a forbidden token (private names) appears anywhere in the repository.
# Same approach as xitekit-rs's and xitekit-vue's scripts/check-scrub.sh.
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
cd "$root"

# Concatenate so this file does not contain the forbidden tokens.
t1="price"; t1+="core"
t2="a"; t2+="20"
t3="all"; t3+="iss"
t4="uni"; t4+="mobtel"
t5="cata"; t5+="loh"
t6="node"; t6+="2"
pattern="\\b(${t1}|${t2}|${t3}|${t4}|${t5}|${t6})\\b"

if ! command -v rg >/dev/null 2>&1; then
  echo "rg (ripgrep) is required for the scrub check" >&2
  exit 2
fi

set +e
# Pass the path explicitly: without one, rg reads stdin when it is a pipe
# and the check hangs in non-interactive shells. `vendor/` is Composer's.
rg -i --hidden --no-ignore "$pattern" \
  --glob '!.git/**' \
  --glob '!vendor/**' \
  --glob '!workbench/storage/**' \
  --glob '!.phpstan.cache/**' \
  --glob '!.phpunit.cache/**' \
  -- .
status=$?
set -e

if [[ "$status" -eq 0 ]]; then
  echo "scrub check failed: forbidden token present" >&2
  exit 1
fi

if [[ "$status" -eq 1 ]] && git log --all --format='%an %ae%n%B' | rg -i "$pattern"; then
  echo "scrub check failed: forbidden token in a commit message or author" >&2
  exit 1
fi

if [[ "$status" -eq 1 ]]; then
  echo "scrub check passed"
  exit 0
fi

exit "$status"
