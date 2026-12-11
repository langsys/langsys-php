#!/usr/bin/env bash
# Tag a version on HEAD and make its GitHub release, with the summary as its
# notes (spec rule REL-2). On Packagist this is the publish: Packagist reads
# the new tag. A re-run whose version already has its release makes nothing,
# and one whose tag is below the highest version tag makes no release.
#
# Environment:
#   VERSION, TAG     the version, as 2.3.2, and its tag, as v2.3.2
#   NOTES_FILE       the summary release-plan.sh wrote
#   GITHUB_REPOSITORY, GITHUB_SHA, GH_TOKEN  (GITHUB_SHA is HEAD)
# It runs in a checkout holding every tag.
#
# Any problem fails the run, which then posts the failure notice.
set -u -o pipefail

fail() {
    echo "::error::$1"
    exit 1
}

for name in VERSION TAG NOTES_FILE GITHUB_REPOSITORY GITHUB_SHA; do
    [ -n "${!name:-}" ] || fail "$name is not set"
done
# A version is a plain X.Y.Z and its tag is vX.Y.Z: the next run counts from
# the tags that look so, and Packagist lists the tag.
printf '%s\n' "$VERSION" | grep -qxE '(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)' \
    || fail "The version given is not a plain X.Y.Z"
[ "$TAG" = "v$VERSION" ] || fail "The tag given is not v$VERSION"
[ -f "$NOTES_FILE" ] || fail "The release's notes are missing"
work=$(mktemp -d "${TMPDIR:-/tmp}/langsys-publish.XXXXXX") || fail "No working folder could be made"
trap 'rm -rf "$work"' EXIT

if gh api "repos/$GITHUB_REPOSITORY/releases/tags/$TAG" > /dev/null 2> "$work/gh.err"; then
    echo "$TAG already has its GitHub release"
    exit 0
fi
grep -q 'HTTP 404' "$work/gh.err" || fail "Whether $TAG has a GitHub release could not be read"

# A run releases only versions above every tag, so a version below the highest
# is a re-run of a tag pushed by hand: GitHub would mark its release the
# latest, so none is made.
git tag --list 'v*' > "$work/tags" || fail "The version tags could not be read"
highest=$(grep -E '^v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$' "$work/tags" | sed 's/^v//' \
    | { cat; echo "$VERSION"; } | sort -t. -k1,1n -k2,2n -k3,3n | tail -n 1)
[ "$highest" = "$VERSION" ] || fail "$TAG is below v$highest, the highest version, so no GitHub release is made for it"

# The notes go to gh in their file, never as an argument. gh makes the tag on
# HEAD with the release, unless a re-run's tag is there already.
gh release create "$TAG" --repo "$GITHUB_REPOSITORY" --target "$GITHUB_SHA" --title "$VERSION" --notes-file "$NOTES_FILE" > /dev/null \
    || fail "The GitHub release of $TAG could not be made"
echo "Released $VERSION: $TAG on $GITHUB_SHA, with its GitHub release"
