#!/usr/bin/env bash
# Whether the tree is ready to tag as the given version (docs/release.md), without tagging or
# publishing anything: CHANGELOG.md has a dated heading for it, the README conformance table
# names it against the pinned spec, spec.lock and Core\Spec::VERSION agree, composer.json
# carries no `version` (Packagist reads the tag), and `git archive HEAD` (what Packagist zips)
# holds only the package files. Final versions only: there are no pre-release tags.
#
#   bash scripts/check-release.sh v1.0.0
set -euo pipefail
cd "$(dirname "$0")/.."

tag="${1:?usage: scripts/check-release.sh v<version>}"
[[ "$tag" == v* ]] || { echo "check-release: the tag must start with v: $tag" >&2; exit 1; }
version="${tag#v}"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] ||
  { echo "check-release: not a release version: $version" >&2; exit 1; }
escaped="${version//./\\.}"
problems=()

grep -qxE "## \[${escaped}\] - [0-9]{4}-[0-9]{2}-[0-9]{2}" CHANGELOG.md ||
  problems+=("CHANGELOG.md has no heading '## [$version] - YYYY-MM-DD'")

spec=$(sed -nE 's/^ *"version": *"([^"]+)".*/\1/p' spec.lock | head -n 1)
core=$(sed -nE "s/.*const string VERSION = '([^']+)'.*/\1/p" src/Core/Spec.php)
[ -n "$spec" ] && [ "$spec" = "$core" ] ||
  problems+=("spec.lock pins '$spec' but Core\\Spec::VERSION is '$core'")
grep -qE "^\| \`${escaped}\` \| \`${spec//./\\.}\` \|" README.md ||
  problems+=("README.md conformance table has no row '| \`$version\` | \`$spec\` |'")
grep -qE "^\| \`${spec//./\\.}\` \|[^|]*\|[^|]*\|[^|]*\`${escaped}\`[^|]*\|$" README.md ||
  problems+=("README.md compatibility table does not list $version against spec $spec")

grep -qE '^    "version"' composer.json &&
  problems+=("composer.json carries a version; Packagist reads it from the tag")

# What `composer archive` and Packagist dist zips contain: git archive honours export-ignore.
archive=$(git archive HEAD | tar -t)
allowed='^(src/|config/|database/|resources/|routes/|README\.md$|LICENSE$|CHANGELOG\.md$|SECURITY\.md$|composer\.json$)'
while IFS= read -r path; do
  [[ "$path" =~ $allowed || "$path" =~ /$ ]] || problems+=("the archive would ship $path (add export-ignore)")
done <<< "$archive"
grep -qx 'src/Laravel/XitekitServiceProvider.php' <<< "$archive" ||
  problems+=("the archive lacks src/Laravel/XitekitServiceProvider.php")

[ -z "$(git status --porcelain)" ] || problems+=("the working tree has uncommitted changes")

if (( ${#problems[@]} )); then
  printf 'check-release: %s\n' "${problems[@]}" >&2
  exit 1
fi
echo "release: $tag ready (CHANGELOG dated, README row, spec $spec, archive holds only the package)"
