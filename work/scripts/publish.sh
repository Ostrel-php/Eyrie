#!/usr/bin/env bash
# work/scripts/publish.sh <version> <commit> [notes]: pushes main up to the commit, waits for a green CI, then tags and releases.
set -euo pipefail
version=$1 commit=$(git rev-parse "$2^{commit}")
notes=$(mktemp)
git show "$commit:CHANGELOG.md" | awk -v v="## [$version]" 'index($0, v) == 1 {on=1; next} on && /^## \[/ {exit} on && /^\[.*\]: / {exit} on' | sed '1{/^$/d}' > "$notes"
test -s "$notes"
# The decision records are linked, as in the release of 0.4.0.
for adr in $(grep -oE 'ADR [0-9]{4}' "$notes" | cut -c5- | sort -u || true); do
    file=$(git ls-tree --name-only "$commit" docs/adr/ | grep "/$adr-")
    sed -i "s#ADR $adr#[ADR $adr](https://github.com/Ostrel-php/Eyrie/blob/v$version/$file)#g" "$notes"
done
[[ ${3:-} == notes ]] && { cat "$notes"; exit 0; }
git push origin "$commit:refs/heads/main"
runs=
for _ in $(seq 1 55); do
    sleep 10
    runs=$(gh api "repos/Ostrel-php/Eyrie/actions/runs?head_sha=$commit" --jq '.workflow_runs[] | "\(.name) \(.status) \(.conclusion)"' || true)
    if grep -q '^CI completed' <<< "$runs" && ! grep -qv ' completed ' <<< "$runs"; then break; fi
done
echo "$runs"
grep -q '^CI completed success' <<< "$runs" || { echo "CI not green: no tag"; exit 1; }
git tag -a "v$version" "$commit" -m "Eyrie $version"
git push origin "refs/tags/v$version"
gh release create "v$version" --repo Ostrel-php/Eyrie --verify-tag --title "Eyrie $version" --notes-file "$notes"
