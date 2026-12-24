#!/bin/sh
# Makes the page on GitHub of each version that is out and has none yet, with what CHANGELOG.md says of it.
set -eu

notes=$(mktemp)

# The oldest first, so that the newest is the one GitHub shows as the latest.
sed -n 's/^## \([0-9]*\.[0-9]*\.[0-9]*\)$/\1/p' CHANGELOG.md | sort -V | while read -r version; do
    tag="v$version"

    # A version that was only written down, or was tagged beside main, is nobody's yet.
    if ! git merge-base --is-ancestor "refs/tags/$tag" origin/main 2> /dev/null || gh release view "$tag" > /dev/null 2>&1; then
        continue
    fi

    awk -v heading="## $version" '$0 == heading { on = 1; next } /^## / { on = 0 } on' CHANGELOG.md > "$notes"

    if ! grep -q '[^[:space:]]' "$notes"; then
        echo "::error::CHANGELOG.md says nothing of $version."
        exit 1
    fi

    gh release create "$tag" --verify-tag --title "$tag" --notes-file "$notes"
done
