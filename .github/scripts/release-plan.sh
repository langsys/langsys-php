#!/usr/bin/env bash
# Work out what a merge to main releases (spec rule REL-2): the version, from
# the markers on the directive lines of the merge, read through its pull
# request (commit-text.sh), and the repository's version tags, and the summary
# that becomes the GitHub release's notes and the announcement in Langsys
# Logs.
#
# Environment:
#   NOTES_FILE   where the summary is written; it goes nowhere else
#   DRY_RUN      "true" only prints the plan. On a pull request, HEAD is the
#                merge GitHub would make: its subject is the pull request's
#                title and number, "<title> (#<number>)", and its text the
#                description, both read from the event file,
#                as the release reads the merge unless the description is
#                edited after it (the repository titles and writes a merge
#                commit as its pull request, PR_TITLE and PR_BODY).
#   GITHUB_EVENT_NAME, GITHUB_EVENT_PATH  the event, whose file gives a pull
#                request's description (set by GitHub)
#   GITHUB_REPOSITORY, GH_TOKEN  to look up the pull request that merged a
#                commit (the job holds pull-requests: read)
#   GITHUB_OUTPUT  receives the outputs (set by GitHub)
#
# Outputs: release ("true" when the run releases), version (X.Y.Z), tag
# (vX.Y.Z) and notify ("true" when the release is announced).
#
# A problem fails the run before anything is published, a dry run included,
# so a wrong marker shows on the pull request before the merge.
set -u -o pipefail
DRY_RUN=${DRY_RUN:-false}
. "${BASH_SOURCE[0]%/*}/commit-text.sh"
# A file only release on merge has: this script.
RELEASES_ON_MERGE=.github/scripts/release-plan.sh

fail() {
    echo "::error::$1"
    exit 1
}

out() {
    if [ -n "${GITHUB_OUTPUT:-}" ]; then
        echo "$1=$2" >> "$GITHUB_OUTPUT"
    fi
}

[ -n "${NOTES_FILE:-}" ] || fail "NOTES_FILE is not set"
work=$(mktemp -d "${TMPDIR:-/tmp}/langsys-release.XXXXXX") || fail "No working folder could be made"
trap 'rm -rf "$work"' EXIT

# Versions are plain X.Y.Z, no number starting with 0 unless it is 0,
# compared number by number.
VERSION_TAG='^v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$'
sort_versions() {
    sort -t. -k1,1n -k2,2n -k3,3n
}
newer() {
    local a b i
    IFS=. read -r -a a <<< "$1"
    IFS=. read -r -a b <<< "$2"
    for i in 0 1 2; do
        if [ "${a[$i]}" -ne "${b[$i]}" ]; then
            [ "${a[$i]}" -gt "${b[$i]}" ]
            return
        fi
    done
    return 1
}

# A run that releases nothing finishes green and posts nothing.
nothing() {
    echo "$1"
    : > "$NOTES_FILE"
    out release false
    out notify false
    exit 0
}

# A commit's text, read once by read_commit into the folder $commit names: a
# lookup that fails, rather than finding no pull request, fails the run.
mkdir "$work/texts" || fail "No working folder could be made"
read_or_fail() {
    local sha
    sha=$(git rev-parse --verify --quiet "$1^{commit}") || fail "$1 could not be read"
    commit=$work/texts/$sha
    [ ! -f "$commit/read" ] || return 0
    read_commit "$sha" "$commit"
    case $? in
        1) fail "GitHub could not be asked which pull request merged $(git rev-parse --short "$sha")" ;;
        2) fail "$1 could not be read" ;;
    esac
    : > "$commit/read"
}

head=$work/head
if [ "$DRY_RUN" = "true" ] && [ "${GITHUB_EVENT_NAME:-}" = "pull_request" ]; then
    mkdir "$head"
    # The merge commit's subject line is the title as GitHub writes it there.
    { jq -r '.pull_request | "\(.title | split("\n")[0]) (#\(.number))"' "${GITHUB_EVENT_PATH:-}" > "$head/subject" \
        && jq -r '.pull_request.body // ""' "${GITHUB_EVENT_PATH:-}" | tr -d '\r' > "$head/text"; } 2> /dev/null \
        || fail "The pull request's description could not be read"
    read_text "$head"
    # GitHub writes the description into the merge commit wrapped at 72
    # columns, so a longer directive line would reach the release split.
    long=$(directive_lines < "$head/text" | jq -R -r 'select(length > 72)' | head -n 1)
    [ -z "$long" ] || fail "A directive line of the description is longer than 72 characters, so the merge commit would hold it split and the release would never read it: $long"
else
    read_or_fail HEAD
    head=$commit
    if [ -f "$head/edited" ]; then
        fail "The description of pull request #$(cat "$head/edited") was edited after the merge, so the text it merged is unknown: put the description back as it was merged and re-run"
    fi
fi
markers < "$head/directives" > "$work/head.markers"

# The last version is the highest vX.Y.Z tag, whatever its commit's date.
git tag --list 'v*' | grep -E "$VERSION_TAG" | sed 's/^v//' | sort_versions > "$work/versions"
last=$(tail -n 1 "$work/versions")
tagged=$(git tag --points-at HEAD | grep -E "$VERSION_TAG" | sed 's/^v//' | sort_versions | tail -n 1)

if [ -n "$tagged" ]; then
    # A HEAD that carries its version's tag keeps that version, so its run
    # can be re-run: it makes what is missing and announces again.
    version=$tagged
    since=$(awk -v v="$version" '$0 != v' "$work/versions" | while read -r other; do
        newer "$version" "$other" && echo "$other"
    done | sort_versions | tail -n 1)
    reason="HEAD already carries v$version"
else
    # A merge a later release already holds releases nothing.
    if [ -n "$last" ] && ! git merge-base --is-ancestor "v$last" HEAD; then
        git merge-base --is-ancestor HEAD "v$last" \
            || fail "v$last is not on HEAD's history, and HEAD is not on v$last's: nothing is released from here"
        nothing "v$last, a later release, already holds HEAD's changes, so this run releases nothing"
    fi

    # HEAD's markers decide. Only when they name no version do the markers of
    # every commit since the last version tag count, without [bump:none],
    # which only HEAD can use to withhold a release.
    # An earlier merge whose description was edited after it is read from its
    # body: its markers only suggest a bump.
    if grep -qE '^\[(version|bump):' "$work/head.markers"; then
        cp "$work/head.markers" "$work/read"
    else
        git rev-list "${last:+v$last..}HEAD" > "$work/since" || fail "The commits since v$last could not be read"
        HEAD_SHA=$(git rev-parse HEAD) || fail "HEAD could not be read"
        : > "$work/earlier"
        while IFS= read -r sha; do
            [ "$sha" != "$HEAD_SHA" ] || continue
            read_or_fail "$sha"
            markers < "$commit/directives" >> "$work/earlier"
        done < "$work/since"
        cat "$work/head.markers" "$work/earlier" | { grep -vxF '[bump:none]' || true; } > "$work/read"
    fi
    # A version marker in any letter case, or with spaces inside its
    # brackets, is one: written other than exactly, it fails the run.
    while IFS= read -r marker; do
        case "$(printf '%s' "$marker" | tr -d '[:space:]' | tr '[:upper:]' '[:lower:]')" in
            '[version:'* | '[bump:'*)
                printf '%s\n' "$marker" | grep -qE '^\[(version:(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)|bump:(major|minor|patch|none))\]$' \
                    || fail "$marker is not a version marker: use [version:X.Y.Z] or [bump:major], [bump:minor], [bump:patch] or [bump:none]"
                ;;
        esac
    done < "$work/read"

    named=$(grep -E '^\[version:' "$work/read" | sort -u)
    [ "$(printf '%s' "$named" | grep -c '')" -le 1 ] || fail "The markers name more than one version: $(printf '%s' "$named" | tr '\n' ' ')"
    has() { grep -qxF "$1" "$work/read"; }

    # Until a version is released on a merge, every push chooses: main may
    # hold changes past the last tag that a computed version would misjudge,
    # and a repository with no tag has nothing to count from. Its HEAD names
    # the version or holds with [bump:none]. A version tag on a commit that
    # holds this script was released on a merge.
    if ! grep -qE '^\[(version:[0-9.]+|bump:none)\]$' "$work/head.markers"; then
        if [ -z "$last" ]; then
            fail "There is no version tag yet: name the first version with [version:X.Y.Z] on HEAD, or hold with [bump:none]"
        fi
        git cat-file -e "v$last^{commit}:$RELEASES_ON_MERGE" 2> /dev/null \
            || fail "v$last was not released on a merge: until one is, HEAD names the version with [version:X.Y.Z] or holds with [bump:none]"
    fi

    if [ -n "$named" ]; then
        version=${named#\[version:}
        version=${version%\]}
        reason="[version:$version]"
    elif has '[bump:none]'; then
        nothing "[bump:none] on HEAD: this merge releases nothing"
    else
        IFS=. read -r major minor patch <<< "$last"
        if has '[bump:major]'; then
            version="$((major + 1)).0.0" reason="[bump:major] on v$last"
        elif has '[bump:minor]'; then
            version="$major.$((minor + 1)).0" reason="[bump:minor] on v$last"
        elif has '[bump:patch]'; then
            version="$major.$minor.$((patch + 1))" reason="[bump:patch] on v$last"
        else
            version="$major.$minor.$((patch + 1))" reason="a patch of v$last, with no marker"
        fi
    fi

    # On Packagist the tags are the versions: a new one is above them all.
    if [ -n "$last" ] && ! newer "$version" "$last"; then
        fail "$version is not above v$last, the last version"
    fi
    since=$last
fi

# The summary: with [deploy_summary] on HEAD, HEAD's text without its
# directive lines, which for a merge is the pull request's description as it
# was written; otherwise, or when that leaves nothing, the subjects of the
# commits since the last version, newest first.
: > "$NOTES_FILE" || fail "NOTES_FILE could not be written"
if grep -qxF '[deploy_summary]' "$work/head.markers"; then
    awk 'NF { started = 1 } started { lines[++n] = $0; if (NF) last = n } END { for (i = 1; i <= last; i++) print lines[i] }' \
        "$head/summary" > "$NOTES_FILE"
fi
if [ ! -s "$NOTES_FILE" ]; then
    git rev-list --no-merges "${since:+v$since..}HEAD" > "$work/commits" || fail "The commits since v$since could not be read"
    count=0
    while IFS= read -r sha && [ "$count" -lt 15 ]; do
        subject=$(git log -1 --format=%s "$sha") || fail "The commits since v$since could not be read"
        case "$subject" in 'Release v'* | '[bump:'* | '[version:'*) continue ;; esac
        read_or_fail "$sha"
        # grep reads to the end, so nothing upstream is cut off mid-write.
        markers < "$commit/directives" | grep -xF '[skip changelog]' > /dev/null && continue
        printf -- '- %s\n' "$subject" >> "$NOTES_FILE"
        count=$((count + 1))
    done < "$work/commits"
fi

notify=true
if grep -qxF '[skip notification]' "$work/head.markers" && ! grep -qxF '[notify]' "$work/head.markers"; then
    notify=false
fi

if [ "$DRY_RUN" = "true" ]; then
    echo "Dry run: this merge would release $version (v$version): $reason."
else
    echo "Releasing $version (v$version): $reason."
fi
[ "$notify" = true ] && echo "It is announced in Langsys Logs." || echo "[skip notification] on HEAD: it is not announced in Langsys Logs."
echo "The release's notes:"
# A line of the notes starting with :: is not a workflow command while it prints.
token=$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')
echo "::stop-commands::$token"
cat "$NOTES_FILE"
echo "::$token::"

out release true
out version "$version"
out tag "v$version"
out notify "$notify"
