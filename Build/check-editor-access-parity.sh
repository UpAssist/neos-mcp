#!/usr/bin/env bash
#
# Editor access is the same code on the Neos 8 line (1.x) and the Neos 9 line (main). This script compares the
# shared files of two checkouts byte for byte and fails on any difference, also on a file that exists in only one of
# them. It is the same file on both lines; .github/workflows/editor-access-parity.yml runs it in CI.
#
# Usage: Build/check-editor-access-parity.sh <this checkout> <other checkout>
#
set -euo pipefail

if [ "$#" -ne 2 ]; then
    echo "Usage: $0 <this checkout> <other checkout>" >&2
    exit 2
fi
this="${1%/}"
other="${2%/}"

# The shared paths (directories, files or globs relative to the package root).
shared=(
    'Classes/EditorAccess'
    'Resources/Private/Templates/EditorAccess'
    'Resources/Private/Layouts/EditorAccess*'
    'Resources/Private/Translations/*/EditorAccess.xlf'
    'Tests/Unit/EditorAccess'
    'Tests/Unit/ServiceContractTest.php'
    'Tests/Fixtures/service-contract.json'
    'Tests/Fixtures/client-tools.json'
    'Tests/Fixtures/Keys'
    'Tests/Functional/EditorAccess/OAuth/GuardedActionTest.php'
    'Build/ServiceContract.php'
    'Build/export-service-contract.php'
    'Build/check-editor-access-parity.sh'
    '.github/workflows/editor-access-parity.yml'
)

# Files under the shared paths that may differ between the lines, one path per line, with the reason in a comment.
# Keep this empty unless a difference cannot be avoided.
exceptions=(
)

for root in "$this" "$other"; do
    if [ ! -d "$root/Classes" ]; then
        echo "Not a package checkout: $root" >&2
        exit 2
    fi
done

# All files matching the shared paths in one checkout, relative to it.
list_files() {
    local root="$1" pattern match
    (
        cd "$root"
        shopt -s nullglob
        for pattern in "${shared[@]}"; do
            # shellcheck disable=SC2206 # the glob is meant to expand here
            local matches=($pattern)
            for match in "${matches[@]+"${matches[@]}"}"; do
                if [ -d "$match" ]; then
                    find "$match" -type f
                elif [ -e "$match" ]; then
                    printf '%s\n' "$match"
                fi
            done
        done
    ) | LC_ALL=C sort -u
}

is_exception() {
    local file="$1" exception
    for exception in "${exceptions[@]+"${exceptions[@]}"}"; do
        if [ "$file" = "$exception" ]; then
            return 0
        fi
    done
    return 1
}

this_files="$(list_files "$this")"
other_files="$(list_files "$other")"
all_files="$(printf '%s\n%s\n' "$this_files" "$other_files" | sed '/^$/d' | LC_ALL=C sort -u)"

if [ -z "$all_files" ]; then
    echo "No shared files found: wrong directories?" >&2
    exit 2
fi

failed=0
checked=0
while IFS= read -r file; do
    if is_exception "$file"; then
        echo "SKIP $file (exception)"
        continue
    fi
    checked=$((checked + 1))
    if [ ! -f "$this/$file" ]; then
        echo "ONLY IN $other: $file"
        failed=1
    elif [ ! -f "$other/$file" ]; then
        echo "ONLY IN $this: $file"
        failed=1
    elif ! diff -u "$this/$file" "$other/$file" > /dev/null; then
        echo "DIFFERS: $file"
        diff -u "$this/$file" "$other/$file" | head -n 40 || true
        failed=1
    fi
done <<< "$all_files"

if [ "$failed" -ne 0 ]; then
    echo "FAIL: the shared files of Editor access differ between the lines (checked $checked files)."
    echo "Make the same change on both lines (main and 1.x) and commit it on both."
    exit 1
fi
echo "OK: $checked shared files of Editor access are identical."
