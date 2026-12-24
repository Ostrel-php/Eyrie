#!/bin/sh
# Backward compatibility check against the last tag (ADR 0014).
#
# roave/backward-compatibility-check only reads SHA-1 Git repositories, and this one uses the SHA-256
# object format (ADR 0007). The last tag and the current files are committed into a temporary SHA-1
# repository, where the check runs. Arguments are passed to the check, such as --format=github-actions.
set -eu

root=$(cd "$(dirname "$0")/../.." && pwd)
tag=$(git -C "$root" describe --tags --abbrev=0)
# The current files, with uncommitted changes of tracked files
current=$(git -C "$root" stash create)
current=${current:-HEAD}

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
git() { command git -C "$work" -c user.name=bc-check -c user.email=bc-check@localhost "$@"; }
# Rector and PHPStan are installed as archives that the check cannot read: without a declaration of their
# parent classes, the rules of Eyrie are skipped. The declarations are added to both versions, in the copy only.
stubs() {
    cp -R "$root/tools/bc-check/stubs" "$work/.bc-stubs"
    php -r '$f = $argv[1]; $c = json_decode(file_get_contents($f), true, flags: JSON_THROW_ON_ERROR); $c["autoload"]["classmap"][] = ".bc-stubs/"; file_put_contents($f, json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));' "$work/composer.json"
}

git init --quiet --object-format=sha1
command git -C "$root" archive "$tag" | tar -x -C "$work"
stubs
git add --all && git commit --quiet --message "$tag" && git tag "$tag"
git rm --quiet -r .
command git -C "$root" archive "$current" | tar -x -C "$work"
stubs
git add --all && git commit --quiet --allow-empty --message current
cp "$root/.roave-backward-compatibility-check.xml" "$work/"

cd "$work"
status=0
"$root/tools/bc-check/vendor/bin/roave-backward-compatibility-check" --from="$tag" --install-development-dependencies "$@" > "$work.out" 2>&1 || status=$?
# Paths relative to the repository, as GitHub Actions annotations expect them
sed 's#file=/#file=#' "$work.out"
rm -f "$work.out"
exit "$status"
