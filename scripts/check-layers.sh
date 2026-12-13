#!/usr/bin/env bash
# src/Core is framework-free: no Laravel, Symfony HTTP or Inertia import, and no reference to
# the adapter or the test helpers. Only src/Laravel and src/Testing may depend on Laravel.
set -euo pipefail
cd "$(dirname "$0")/.."
[[ -d src/Core ]] || { echo "layers: src/Core is missing" >&2; exit 1; }
pattern='(^|[^A-Za-z_\\])\\?(Illuminate|Inertia|Symfony\\Component\\Http(Foundation|Kernel)|Xite\\Xitekit\\(Laravel|Testing))\\'
if grep -rnE --include='*.php' "$pattern" src/Core; then
  echo "layers: src/Core must not depend on Laravel, Inertia, Symfony HTTP, the adapter or the test helpers" >&2
  exit 1
fi
# Laravel's global helpers, called as functions (not as methods or static calls).
helpers='(^|[^>:$A-Za-z0-9_\\])(app|auth|cache|collect|config|dispatch|event|logger|now|redirect|request|response|route|session|today|trans|url|view|__)\('
if grep -rnE --include='*.php' "$helpers" src/Core; then
  echo "layers: src/Core must not call Laravel's global helpers" >&2
  exit 1
fi
echo "layers: src/Core is framework-free"
