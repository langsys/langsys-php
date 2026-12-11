# What a release run reads of a commit, for its markers and its summary (spec
# rule REL-2). Sourced by release-plan.sh and announce-release.sh.
#
# The subject line is read as it is: GitHub never wraps it. Below it, GitHub
# writes a merge commit's body from its pull request's description hard-wrapped
# at 72 columns: every longer line is broken at its spaces, and the lines a
# break makes lose their indentation. So a commit's text is its merged pull
# request's description when GitHub lists a merged pull request whose
# merge_commit_sha is the commit, and that description and the commit's body
# are equal once every space, tab, carriage return and line feed is removed,
# the only characters the wrap changes. A line of the description is then a
# directive line only when the body holds the same line, leading and trailing
# white space aside, so text edited after the merge never makes one. Any other
# commit, a direct push included, is read as its body.
#
# The text never holds a directive line its body lacks, so only a commit whose
# body holds one is looked up: any other gives the same markers either way.
#
# Needs git, jq, and for a lookup gh with GH_TOKEN and GITHUB_REPOSITORY.

# A directive line is made of nothing but [...] markers and white space, read
# without carriage returns, so a marker named in a sentence is never read.
DIRECTIVE_LINE='^[[:space:]]*(\[[^][]*\][[:space:]]*)+$'

directive_lines() {
    tr -d '\r' | grep -E "$DIRECTIVE_LINE" || true
}

markers() {
    grep -oE '\[[^][]*\]' || true
}

trimmed() {
    sed -e 's/^[[:space:]]*//' -e 's/[[:space:]]*$//'
}

# With DIR/subject and DIR/text written, every directive line of both counts:
# writes them to DIR/directives, and the text without them to DIR/summary.
read_text() {
    local dir=$1
    { directive_lines < "$dir/subject"; directive_lines < "$dir/text"; } > "$dir/directives"
    { grep -vE "$DIRECTIVE_LINE" "$dir/text" || true; } > "$dir/summary"
}

# read_commit COMMIT DIR writes the commit's subject line to DIR/subject, its
# text without carriage returns to DIR/text, the directive lines of both that
# count to DIR/directives, and the text without them to DIR/summary. When the
# text is a pull request's description, DIR/pull holds its number; when the
# merged pull request's description no longer equals the body, it was edited
# after the merge, DIR/edited holds its number, and the text is the body.
#
# Returns 1 when GitHub could not be asked, the text then read from the body,
# and 2 when the commit could not be read.
read_commit() {
    local dir=$2 sha number numbered line
    rm -rf "$dir"
    mkdir -p "$dir" || return 2
    : > "$dir/subject"
    : > "$dir/text"
    read_text "$dir"
    sha=$(git rev-parse --verify --quiet "$1^{commit}") || return 2
    git log -1 --format=%B "$sha" > "$dir/message" || return 2

    # The body is the message after the subject line and the blank line below
    # it.
    tr -d '\r' < "$dir/message" \
        | awk -v subject="$dir/subject" 'NR == 1 { print > subject; next } NR == 2 && !NF { next } { print }' > "$dir/text"
    read_text "$dir"
    directive_lines < "$dir/text" > "$dir/body.directives"
    [ -s "$dir/body.directives" ] || return 0

    # The lookup lists a pull request for each commit on its branch too, so
    # only merge_commit_sha identifies the merge.
    [ -n "${GITHUB_REPOSITORY:-}" ] || return 1
    gh api --paginate "repos/$GITHUB_REPOSITORY/commits/$sha/pulls?per_page=100" > "$dir/pulls.json" 2> /dev/null || return 1
    jq -s -c --arg sha "$sha" '
        map(if type == "array" then .[] else error("not a list of pull requests") end)
        | (map(select(.merge_commit_sha == $sha and .merged_at != null)) | first) as $pull
        | if $pull == null then {} else {number: $pull.number, body: ($pull.body // "")} end' \
        "$dir/pulls.json" > "$dir/pull.json" 2> /dev/null || return 1
    number=$(jq -r '.number // empty' "$dir/pull.json") || return 1
    [ -n "$number" ] || return 0
    jq -r '.body' "$dir/pull.json" | tr -d '\r' > "$dir/description" || return 1

    tr -d ' \t\r\n' < "$dir/text" > "$dir/text.squeezed"
    tr -d ' \t\r\n' < "$dir/description" > "$dir/description.squeezed"
    if ! cmp -s "$dir/text.squeezed" "$dir/description.squeezed"; then
        echo "$number" > "$dir/edited"
        return 0
    fi

    # A line of the description counts as a directive line only when the body
    # holds the same line.
    trimmed < "$dir/text" > "$dir/held"
    { grep -nE "$DIRECTIVE_LINE" "$dir/description" || true; } > "$dir/candidates"
    : > "$dir/counted"
    while IFS= read -r numbered; do
        line=$(printf '%s\n' "${numbered#*:}" | trimmed)
        if grep -qxF -- "$line" "$dir/held"; then
            echo "${numbered%%:*}" >> "$dir/counted"
        fi
    done < "$dir/candidates"
    cp "$dir/description" "$dir/text"
    {
        directive_lines < "$dir/subject"
        awk 'FILENAME == ARGV[1] { counted[$0] = 1; next } FNR in counted' "$dir/counted" "$dir/text"
    } > "$dir/directives"
    awk 'FILENAME == ARGV[1] { counted[$0] = 1; next } !(FNR in counted)' "$dir/counted" "$dir/text" > "$dir/summary"
    echo "$number" > "$dir/pull"
}
