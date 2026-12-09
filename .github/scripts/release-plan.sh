#!/usr/bin/env bash
# Work out what a merge to main releases (spec rule REL-2): the version, from
# the markers on the merge's directive lines and the repository's version
# tags, and the summary that becomes the GitHub release's notes and the
# announcement in Langsys Logs.
#
# Environment:
#   NOTES_FILE   where the summary is written; it goes nowhere else
#   DRY_RUN      "true" only prints the plan. On a pull request, HEAD is the
#                merge GitHub would make, and its message is the pull
#                request's title and description, read from the event file,
#                as the merge commit will carry them.
#   GITHUB_EVENT_NAME, GITHUB_EVENT_PATH  the event, whose file gives a pull
#                request's description and a push's "before" (set by GitHub)
#   GITHUB_OUTPUT  receives the outputs (set by GitHub)
#
# Outputs: release ("true" when the run releases), version (X.Y.Z), tag
# (vX.Y.Z) and notify ("true" when the release is announced).
#
# A problem fails the run before anything is published, a dry run included,
# so a wrong marker shows on the pull request before the merge.
set -u -o pipefail
DRY_RUN=${DRY_RUN:-false}
WORKFLOW=.github/workflows/release.yml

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

# A directive line is made of nothing but [...] markers and white space, read
# without carriage returns, so a marker named in a sentence is never read.
directive_lines() {
    tr -d '\r' | grep -E '^[[:space:]]*(\[[^][]*\][[:space:]]*)+$' || true
}
markers() {
    grep -oE '\[[^][]*\]' || true
}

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

if [ "$DRY_RUN" = "true" ] && [ "${GITHUB_EVENT_NAME:-}" = "pull_request" ]; then
    jq -r '.pull_request.title + "\n\n" + (.pull_request.body // "")' "${GITHUB_EVENT_PATH:-}" > "$work/head.msg" 2> /dev/null \
        || fail "The pull request's description could not be read"
else
    git log -1 --format=%B HEAD > "$work/head.msg" || fail "HEAD could not be read"
fi
directive_lines < "$work/head.msg" | markers > "$work/head.markers"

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
    # every commit since the last version tag, without [bump:none], which
    # only HEAD can use to withhold a release.
    if grep -qE '^\[(version|bump):' "$work/head.markers"; then
        cp "$work/head.markers" "$work/read"
    else
        git log -z --format=%B "${last:+v$last..}HEAD" > "$work/messages" || fail "The commits since v$last could not be read"
        while IFS= read -r -d '' message; do
            printf '%s\n' "$message" | directive_lines | markers
        done < "$work/messages" | grep -vxF '[bump:none]' > "$work/read"
    fi
    while IFS= read -r marker; do
        case "$marker" in
            '[version:'* | '[bump:'*)
                printf '%s\n' "$marker" | grep -qE '^\[(version:(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)|bump:(major|minor|patch|none))\]$' \
                    || fail "$marker is not a version marker: use [version:X.Y.Z] or [bump:major], [bump:minor], [bump:patch] or [bump:none]"
                ;;
        esac
    done < "$work/read"

    named=$(grep -E '^\[version:' "$work/read" | sort -u)
    [ "$(printf '%s' "$named" | grep -c '')" -le 1 ] || fail "The markers name more than one version: $(echo $named)"
    has() { grep -qxF "$1" "$work/read"; }

    # The push that adds this workflow chooses, merge or direct push alike:
    # main may hold changes past the last tag that a computed version would
    # misjudge. It is the push whose main before it held no release workflow:
    # the push event's "before", which a re-run keeps; on a pull request or a
    # manual run, HEAD's first parent, which on a pull request is main.
    before=""
    if [ "${GITHUB_EVENT_NAME:-}" = "push" ]; then
        before=$(jq -r '.before // empty' "${GITHUB_EVENT_PATH:-}" 2> /dev/null) || fail "The push event could not be read"
    else
        before=$(git rev-parse -q --verify 'HEAD^1') || before=""
    fi
    # An empty name would read the index ("git cat-file -e :<path>").
    if { [ -z "$before" ] || ! git cat-file -e "$before:$WORKFLOW" 2> /dev/null; } \
        && ! grep -qE '^\[(version:[0-9.]+|bump:none)\]$' "$work/head.markers"; then
        fail "The push that adds the release workflow carries [bump:none] or the next release's [version:X.Y.Z] on its HEAD"
    fi

    if [ -n "$named" ]; then
        version=${named#\[version:}
        version=${version%\]}
        reason="[version:$version]"
    elif has '[bump:none]'; then
        nothing "[bump:none] on HEAD: this merge releases nothing"
    elif [ -z "$last" ]; then
        fail "There is no version tag yet: a first version is named with [version:X.Y.Z]"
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

# The summary: with [deploy_summary] on HEAD, HEAD's body, which is the pull
# request's description; otherwise, or when that leaves nothing, the
# subjects of the commits since the last version, newest first.
: > "$NOTES_FILE" || fail "NOTES_FILE could not be written"
if grep -qxF '[deploy_summary]' "$work/head.markers"; then
    tr -d '\r' < "$work/head.msg" \
        | awk 'body { print } !body && /^[[:space:]]*$/ { body = 1 }' \
        | grep -vE '^[[:space:]]*(\[[^][]*\][[:space:]]*)+$' \
        | awk 'NF { started = 1 } started { lines[++n] = $0; if (NF) last = n } END { for (i = 1; i <= last; i++) print lines[i] }' \
        > "$NOTES_FILE"
fi
if [ ! -s "$NOTES_FILE" ]; then
    git log -z --no-merges --format='%s%x1f%B' "${since:+v$since..}HEAD" > "$work/commits" || fail "The commits since v$since could not be read"
    count=0
    while IFS= read -r -d '' commit && [ "$count" -lt 15 ]; do
        subject=${commit%%$'\x1f'*}
        case "$subject" in 'Release v'* | '[bump:'* | '[version:'*) continue ;; esac
        # grep reads to the end, so nothing upstream is cut off mid-write.
        printf '%s\n' "${commit#*$'\x1f'}" | directive_lines | markers | grep -xF '[skip changelog]' > /dev/null && continue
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
