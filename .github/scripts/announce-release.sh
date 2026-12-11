#!/usr/bin/env bash
# Announce a version of this package in the Langsys Logs channel in
# Mattermost, as the langsys bot, once Packagist lists it (spec rule REL-1):
# the last step of the run that releases it (REL-2). With NOTICE=failure it
# posts instead that the release run failed.
#
# Environment:
#   TAG              the version's tag, as v2.3.1; a dry run without one
#                    announces the latest release
#   PACKAGE          the Composer package, as langsys/langsys-php
#   GITHUB_REPOSITORY, GH_TOKEN  to read the tag's release with gh
#   DRY_RUN          "true" prints the payload instead of posting it
#                    ("false")
#   NOTICE           "failure" for the failure notice, which also reads
#                    VERSION (once the run has one), GITHUB_RUN_ID and
#                    GITHUB_RUN_ATTEMPT, and HEAD's markers, as the release
#                    reads them (commit-text.sh)
#   GITHUB_RUN_ID    the run, whose start gives the post's Duration line; with
#                    none, outside GitHub, the line is left out
#   MATTERMOST_BASE_URL, MATTERMOST_BOT_TOKEN, MATTERMOST_BOT_CHANNEL_ID
#                    for a real run: the server's API root (ending in
#                    /api/v4), the bot's token and the channel; never printed
#   MATTERMOST_TIMEOUT
#                    seconds for the post (30)
#   HAS_MATTERMOST_BASE_URL, HAS_MATTERMOST_BOT_TOKEN,
#   HAS_MATTERMOST_BOT_CHANNEL_ID
#                    for a dry run, which is never handed the values: "true"
#                    for each secret that is set
#   PACKAGIST_WAIT, PACKAGIST_POLL, PACKAGIST_TIMEOUT
#                    seconds to wait for Packagist to list the version (600),
#                    between reads (20), and for one read (20)
#   PACKAGIST_REPO   Packagist's metadata host (https://repo.packagist.org)
#
# A real run comes after the version is out, or, for the failure notice,
# after the release run failed, so nothing in it fails: every problem is a
# warning, and a version Packagist does not list in time is not announced,
# since customers cannot install it yet. A dry run is CI's check
# that this step works, so there a problem that would cost the announcement
# fails the run; a secret that is not set, or a version Packagist does not
# list, is only reported.
set -u -o pipefail
umask 077
DRY_RUN=${DRY_RUN:-false}
. "${BASH_SOURCE[0]%/*}/commit-text.sh"

# The three secrets stay in this shell's own variables: no program it runs
# inherits them, and none is handed one as an argument, which the process
# list shows.
export -n MATTERMOST_BASE_URL MATTERMOST_BOT_TOKEN MATTERMOST_BOT_CHANNEL_ID

if [ "${NOTICE:-}" = "failure" ]; then
    lost="the failed release was not reported"
else
    lost="the version was not announced"
fi

fail() {
    if [ "$DRY_RUN" = "true" ]; then
        echo "::error::$1"
        exit 1
    fi
    echo "::warning::$1, so $lost in Langsys Logs"
    exit 0
}

for name in PACKAGE GITHUB_REPOSITORY; do
    [ -n "${!name:-}" ] || fail "$name is not set"
done

# The secrets that are not set, by name. A dry run is told only whether each
# is set. A real run that lacks one stops here, before any waiting.
missing=""
for name in MATTERMOST_BASE_URL MATTERMOST_BOT_TOKEN MATTERMOST_BOT_CHANNEL_ID; do
    if [ "$DRY_RUN" = "true" ]; then
        has="HAS_$name"
        [ "${!has:-}" = "true" ] || missing="${missing:+$missing, }$name"
    else
        [ -n "${!name:-}" ] || missing="${missing:+$missing, }$name"
    fi
done
[ "$DRY_RUN" = "true" ] || [ -z "$missing" ] || fail "The Mattermost bot secrets $missing are not set"

work=$(mktemp -d "${TMPDIR:-/tmp}/langsys-announce.XXXXXX") || fail "No working folder could be made"
trap 'rm -rf "$work"' EXIT

# Print the payload in a dry run, or post it: $1 says it was posted, $2 that it
# could not be.
deliver() {
    if [ "$DRY_RUN" = "true" ]; then
        if [ -z "$missing" ]; then
            echo "Dry run: the Mattermost bot secrets are set. This is what would be posted:"
        else
            echo "::warning::Dry run: the Mattermost bot secrets $missing are not set. This is what would be posted:"
        fi
        # A notes line starting with :: is not a workflow command while it prints.
        # The channel shows as its secret's name: a run outside GitHub masks
        # nothing.
        token=$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')
        echo "::stop-commands::$token"
        jq '{channel_id: "<MATTERMOST_BOT_CHANNEL_ID>"} + .' "$work/payload.json"
        echo "::$token::"
        exit 0
    fi

    # curl reads the server's address and the token, and jq the channel, from
    # files the shell's own printf writes, readable by this user only.
    quoted() {
        local value=${1//\\/\\\\}
        printf '"%s"' "${value//\"/\\\"}"
    }
    {
        printf 'url = %s\n' "$(quoted "${MATTERMOST_BASE_URL%/}/posts")"
        printf 'header = %s\n' "$(quoted "Authorization: Bearer $MATTERMOST_BOT_TOKEN")"
        printf 'header = "Content-Type: application/json"\n'
    } > "$work/curl.conf"
    printf '%s' "$MATTERMOST_BOT_CHANNEL_ID" > "$work/channel"

    # Mattermost answers 201 to a post. curl's own messages stay silent: they
    # could name the server.
    if jq -c --rawfile channel "$work/channel" '{channel_id: $channel} + .' "$work/payload.json" \
        | curl -fs --max-time "${MATTERMOST_TIMEOUT:-30}" -X POST -K "$work/curl.conf" --data-binary @- > /dev/null 2>&1; then
        echo "$1"
    else
        echo "::warning::$2"
    fi
}

# The whole seconds from the run's start to now, read with actions: read, or
# nothing: outside GitHub there is no run to read, and a read that fails
# leaves the post's Duration line out.
duration() {
    local started seconds
    case "${GITHUB_RUN_ID:-}" in '' | *[!0-9]*) return 0 ;; esac
    started=$(gh api "repos/$GITHUB_REPOSITORY/actions/runs/$GITHUB_RUN_ID" --jq .run_started_at 2> /dev/null) || return 0
    seconds=$(jq -n -r --arg started "$started" '[now - ($started | fromdateiso8601), 0] | max | floor' 2> /dev/null) || return 0
    case "$seconds" in '' | *[!0-9]*) return 0 ;; esac
    printf '%s' "$seconds"
}

# A failed release run reports its failure whatever HEAD's markers say, except
# on a merge carrying [bump:none] without a [version:X.Y.Z], which releases
# nothing. HEAD's markers are read as the release reads them; where it would
# fail, a lookup GitHub does not answer or a description edited after the
# merge, they are read from the body, as the merge holds them.
if [ "${NOTICE:-}" = "failure" ]; then
    [ -n "${GITHUB_RUN_ID:-}" ] || fail "GITHUB_RUN_ID is not set"
    read_commit HEAD "$work/head" 2> /dev/null
    markers < "$work/head/directives" > "$work/markers"
    if grep -qxF '[bump:none]' "$work/markers" && ! grep -qE '^\[version:' "$work/markers"; then
        echo "HEAD carries [bump:none]: the run releases nothing, so no failure is reported"
        exit 0
    fi
    case "${VERSION:-}" in *[!0-9.]*) VERSION="" ;; esac
    run="https://github.com/$GITHUB_REPOSITORY/actions/runs/$GITHUB_RUN_ID"
    job=$(gh api "repos/$GITHUB_REPOSITORY/actions/runs/$GITHUB_RUN_ID/attempts/${GITHUB_RUN_ATTEMPT:-1}/jobs" --paginate \
        --jq '[.jobs[] | select(.conclusion == "failure") | .name][0] // empty' 2> /dev/null | head -n 1)
    # The Langsys API's deploy notice's failure layout: before the run has its
    # version, the heading names none and the Version line is left out.
    jq -n -c --arg package "$PACKAGE" --arg version "${VERSION:-}" --arg id "$GITHUB_RUN_ID" --arg run "$run" \
        --arg job "${job:-the release run}" --arg duration "$(duration)" '
        {message: (
            "##### \($package) - :rotating_light: Release" + (if $version == "" then "" else " v\($version)" end) + " failed"
            + (if $version == "" then "" else "\n`Version` \($version)" end)
            + "\n`Failed at` \($job)"
            + "\n`Run` [\($id)](\($run))"
            + (if $duration == "" then "" else "\n`Duration` \($duration)s" end)
        )}' > "$work/payload.json" && [ -s "$work/payload.json" ] \
        || fail "The failure notice could not be built"
    deliver "Reported the failed release of $PACKAGE in Langsys Logs" "The failed release of $PACKAGE could not be reported in Langsys Logs"
    exit 0
fi

# A dry run without a tag takes the latest release's.
if [ -z "${TAG:-}" ]; then
    [ "$DRY_RUN" = "true" ] || fail "No tag was given"
    gh api "repos/$GITHUB_REPOSITORY/releases/latest" > "$work/latest.json" 2> /dev/null \
        || fail "The latest release could not be read"
    TAG=$(jq -r '.tag_name // empty' "$work/latest.json")
    [ -n "$TAG" ] || fail "The latest release could not be read"
fi

# Only a version's name goes on: a line break in a tag given by hand never
# reaches a log line, where it could start a workflow command.
case "$TAG" in
    *[!A-Za-z0-9._+-]*) fail "The tag given is not a version tag" ;;
esac

# Each read is bounded and never retried, so a Packagist that never answers
# ends in the warning below, within the step's time limit.
listed() {
    curl -fsS --max-time "${PACKAGIST_TIMEOUT:-20}" --retry 0 "${PACKAGIST_REPO:-https://repo.packagist.org}/p2/$PACKAGE.json" 2> /dev/null \
        | jq -e --arg package "$PACKAGE" --arg tag "$TAG" 'any(.packages[$package][]?; .version == $tag)' > /dev/null 2>&1
}

on_packagist=true
deadline=$((SECONDS + ${PACKAGIST_WAIT:-600}))
until listed; do
    if [ "$SECONDS" -ge "$deadline" ]; then
        [ "$DRY_RUN" = "true" ] || fail "Packagist does not list $PACKAGE $TAG yet"
        echo "::warning::Packagist does not list $PACKAGE $TAG; a real run would not announce it"
        on_packagist=false
        break
    fi
    sleep "${PACKAGIST_POLL:-20}"
done
[ "$on_packagist" = true ] && echo "Packagist lists $PACKAGE $TAG"

# The tag's release gives the notes. A tag with no release reads as a release
# with empty notes. The release goes from gh to a file, and from the file to
# jq: never through a variable or an argument, which Linux refuses over
# 128 KiB, while notes can hold 125,000 characters.
if ! gh api "repos/$GITHUB_REPOSITORY/releases/tags/$TAG" > "$work/found.json" 2> "$work/gh.err"; then
    grep -q 'HTTP 404' "$work/gh.err" || fail "The release of $TAG could not be read"
    echo '{}' > "$work/found.json"
fi
jq --arg tag "$TAG" '{release: (. + {tag_name: $tag})}' "$work/found.json" > "$work/release.json" \
    || fail "The release of $TAG could not be read"

# The message is laid out as the Langsys API's deploy notice is, so every
# post in the channel reads the same way: a heading with the package, an icon
# and the outcome, the facts as lines of a code-formatted label and its value,
# then the changes. jq builds the whole message from the file, so nothing in
# the notes can break the JSON or the shell. Every step over the whole notes is
# linear, since they can hold 125,000 characters; jq's regular expressions see
# only the cut. The notes:
# - lose carriage returns and trailing white space, and when empty leave out
#   the blank line and the Changes line, so the post ends at its last fact;
# - come last, after the facts and their links, as the deploy notice puts its
#   changes: a code block or a list the cut leaves open runs to the end of
#   the post and holds only notes, so nothing is added to close it;
# - are cut at 3,000 code points, ending in an ellipsis;
# - have a zero-width space after every @ followed by all, channel or here,
#   in any letter case and written with character references or not, so the
#   post notifies no one however Mattermost splits the word.
jq -c --arg package "$PACKAGE" --arg repo "$GITHUB_REPOSITORY" --arg duration "$(duration)" '
    def without_trailing_space:
        explode as $c
        | (first(range($c | length - 1; -1; -1) | select($c[.] | IN(9, 10, 11, 12, 13, 32) | not)) // -1) as $last
        | $c[0:$last + 1] | implode;
    # Mattermost decodes character references before it looks for mentions,
    # so the @ and each letter of the word count written as themselves or as
    # a decimal or hexadecimal reference with any leading zeros, and the @ as
    # &commat; too. The zero-width space goes after the @ as written.
    def hex: [recurse(if . >= 16 then . / 16 | floor else empty end) | . % 16] | reverse | map("0123456789abcdef"[.:. + 1]) | add;
    def references: (explode | .[0]) as $n | "&#0*\($n);|&#x0*\($n | hex);";
    def letter: "(?:\(.)|\(references)|\(ascii_upcase | references))";
    def word: explode | map([.] | implode | letter) | add;
    def quiet_mentions: gsub("(?<at>@|\("@" | references)|&commat;)(?<w>\(["all", "channel", "here"] | map(word) | join("|")))"; "\(.at)\u200b\(.w)"; "i");
    .release.tag_name as $tag
    | ($tag | ltrimstr("v")) as $version
    | (.release.body // "" | split("\r") | join("") | without_trailing_space) as $notes
    | (if ($notes | length) > 3000 then $notes[0:3000] + "…" else $notes end | quiet_mentions) as $notes
    | {message: (
        "##### \($package) - :rocket: Release v\($version) successful"
        + "\n`Version` \($version)"
        + "\n`Registry` [Packagist](https://packagist.org/packages/\($package)#\($tag))"
        + "\n`Release notes` [GitHub](https://github.com/\($repo)/releases/tag/\($tag))"
        + (if $duration == "" then "" else "\n`Duration` \($duration)s" end)
        + (if $notes == "" then "" else "\n\n**Changes:**\n" + $notes end)
    )}' "$work/release.json" > "$work/payload.json" && [ -s "$work/payload.json" ] \
    || fail "The message for $PACKAGE $TAG could not be built"

deliver "Announced $PACKAGE $TAG in Langsys Logs" "$PACKAGE $TAG could not be posted to Langsys Logs"
