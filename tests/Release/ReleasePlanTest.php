<?php

namespace Langsys\SDK\Tests\Release;

use PHPUnit\Framework\TestCase;

/**
 * Spec rule REL-2: every merge to main is released by .github/workflows/
 * release.yml once its tests pass, versioned and summarized from the markers
 * on its directive lines as the Langsys API's deploy is.
 *
 * .github/scripts/release-plan.sh works out the version and the release's
 * notes. It runs here in git histories built for each case, as a push to
 * main runs it, against a stand-in GitHub API that answers the pull-request
 * lookup of the commits each case names and refuses every other request.
 * publish-release.sh tags the version and makes the GitHub release, against
 * a stand-in gh. The workflow is checked too, since a script test passes
 * whatever wraps the script. No Langsys API answers here (CONF-2's n/a
 * (pure)).
 */
final class ReleasePlanTest extends TestCase
{
    /** @var string */
    private $dir;

    /** @var string */
    private $repo;

    /** @var int */
    private $clock = 1765000000;

    protected function setUp(): void
    {
        foreach (['bash', 'git', 'jq'] as $tool) {
            exec('command -v ' . $tool . ' 2>/dev/null', $out, $status);
            if (DIRECTORY_SEPARATOR !== '/' || $status !== 0) {
                $missing = 'The release plan needs bash, git and jq on a Unix system';
                if (getenv('CI') === 'true') {
                    $this->fail($missing . ', and CI must run these tests.');
                }
                $this->markTestSkipped($missing . '.');
            }
        }
        $this->dir = sys_get_temp_dir() . '/langsys-release-' . getmypid() . '-' . mt_rand();
        $this->repo = $this->dir . '/repo';
        mkdir($this->dir . '/tmp', 0777, true);
        mkdir($this->dir . '/pulls');
        mkdir($this->dir . '/lookup');
        mkdir($this->repo);

        // GitHub's pull-request lookup of a commit, answered from
        // pulls/<sha>.json, or with a server error for pulls/<sha>.fail; any
        // other request is refused.
        file_put_contents($this->dir . '/lookup/gh', implode("\n", [
            '#!/bin/sh',
            'echo "$*" >> "$GH_LOG"',
            'refuse() { echo "gh: refused: $*" >&2; exit 1; }',
            '[ "$#" -eq 3 ] && [ "$1 $2" = "api --paginate" ] || refuse "$@"',
            'sha=${3#repos/langsys/langsys-php/commits/}',
            'sha=${sha%/pulls?per_page=100}',
            '[ "repos/langsys/langsys-php/commits/$sha/pulls?per_page=100" = "$3" ] || refuse "$@"',
            'case "$sha" in *[!0-9a-f]*) refuse "$@" ;; esac',
            '[ ! -f "$PULLS_DIR/$sha.fail" ] || { echo "gh: Server Error (HTTP 500)" >&2; exit 1; }',
            '[ -f "$PULLS_DIR/$sha.json" ] || refuse "$@"',
            'cat "$PULLS_DIR/$sha.json"',
            '',
        ]));
        chmod($this->dir . '/lookup/gh', 0755);
    }

    protected function tearDown(): void
    {
        if ($this->dir && is_dir($this->dir)) {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    // ------------------------------------------------------------------
    // The version.

    /**
     * With no marker anywhere, a patch of the highest vX.Y.Z tag: a tag that
     * starts with v and is no version is not one (a number with a leading
     * zero included), and the highest version counts, not the newest tag.
     */
    public function testNoMarkerGivesAPatchOfTheHighestVersionTag(): void
    {
        $this->history();
        $this->commit('Drop Svelte 4');
        $this->tag('v4.1.0');
        $this->tag('v-last-svelte4-compat');
        $this->tag('v9.08.0');
        $this->commit('Fix a typo');
        $this->assertReleases('4.1.1', $this->plan());

        $this->history();
        $this->commit('Add a feature');
        $this->tag('v4.1.0');
        $this->commit('Backport a fix');
        $this->tag('v4.0.9');
        $this->commit('Fix a typo');
        $this->assertReleases('4.1.1', $this->plan());

        // Numbers compare as numbers: 1.10.0 is above 1.9.0.
        $this->history('v1.10.0');
        $this->commit('Backport a fix');
        $this->tag('v1.9.0');
        $this->commit('Fix a typo');
        $this->assertReleases('1.10.1', $this->plan());
    }

    /**
     * A marker counts only on a directive line, written with a CRLF line end
     * too; the same words in a sentence give a patch.
     *
     * @dataProvider directiveProvider
     */
    public function testAMarkerCountsOnlyOnADirectiveLine(string $head, string $version): void
    {
        $this->history('v1.4.2');
        $this->commit($head);

        $this->assertReleases($version, $this->plan());
    }

    public function directiveProvider(): array
    {
        return [
            'on HEAD\'s last line' => ["Merge pull request #3\n\nThe description.\n\n[bump:minor]", '1.5.0'],
            'with a CRLF line end' => ["Merge pull request #3\r\n\r\nThe description.\r\n\r\n[bump:minor]\r\n", '1.5.0'],
            'beside other markers' => ["Merge pull request #3\n\n  [bump:minor] [deploy_summary]  ", '1.5.0'],
            'in a sentence' => ["Merge pull request #3\n\nThis is not a [bump:minor], only a fix.", '1.4.3'],
            'after text on its line' => ["Merge pull request #3\n\nMarkers: [bump:minor]", '1.4.3'],
        ];
    }

    /**
     * HEAD's markers decide; only when they name no version are the markers
     * of every commit since the last version tag read.
     *
     * @dataProvider precedenceProvider
     */
    public function testHeadsMarkersDecideFirst(array $earlier, string $head, string $version): void
    {
        $this->history('v1.4.2');
        foreach ($earlier as $message) {
            $this->commit($message);
        }
        $this->commit($head);

        $this->assertReleases($version, $this->plan());
    }

    public function precedenceProvider(): array
    {
        return [
            '[bump:patch] on HEAD, [bump:major] earlier' => [["Break things\n\n[bump:major]"], "Merge\n\n[bump:patch]", '1.4.3'],
            '[bump:patch] on HEAD, [version:2.0.0] earlier' => [["Break things\n\n[version:2.0.0]"], "Merge\n\n[bump:patch]", '1.4.3'],
            '[version:3.0.0] [bump:major] on HEAD' => [[], "Merge\n\n[version:3.0.0] [bump:major]", '3.0.0'],
            '[version:3.0.0] [bump:none] on HEAD' => [[], "Merge\n\n[version:3.0.0] [bump:none]", '3.0.0'],
            'no marker on HEAD, [bump:major] earlier' => [["Break things\n\n[bump:major]", 'Fix'], 'Merge', '2.0.0'],
            'major over minor over patch, earlier' => [["A\n\n[bump:patch]", "B\n\n[bump:major]", "C\n\n[bump:minor]"], 'Merge', '2.0.0'],
            '[bump:none] earlier only, [bump:minor] on another' => [["Hold\n\n[bump:none]", "Feature\n\n[bump:minor]"], 'Merge', '1.5.0'],
            '[bump:none] earlier only' => [["Hold\n\n[bump:none]"], 'Merge', '1.4.3'],
            'the same [version:3.0.0] on two commits' => [["A\n\n[version:3.0.0]", "B\n\n[version:3.0.0]"], 'Merge', '3.0.0'],
            '[version:3.0.0] on HEAD above two others' => [["A\n\n[version:3.0.0]", "B\n\n[version:2.5.0]"], "Merge\n\n[version:3.0.0]", '3.0.0'],
        ];
    }

    /**
     * A version marker that is not one, a version not above the last, or two
     * different versions among the lines read fail the run before anything
     * is released.
     *
     * @dataProvider refusedProvider
     */
    public function testAVersionThatCannotBeReleasedFailsTheRun(array $earlier, string $head, string $error): void
    {
        $this->history('v1.4.2');
        foreach ($earlier as $message) {
            $this->commit($message);
        }
        $this->commit($head);
        // A file a marker read as a glob would match.
        touch($this->repo . '/v');
        $plan = $this->plan();

        $this->assertSame(1, $plan['exit'], $plan['output']);
        $this->assertStringContainsString('::error::' . $error, $plan['output']);
        $this->assertArrayNotHasKey('release', $plan['outputs']);
    }

    public function refusedProvider(): array
    {
        return [
            'a pre-release' => [[], "Merge\n\n[version:2.0.0-beta.1]", '[version:2.0.0-beta.1] is not a version marker'],
            'a leading zero' => [[], "Merge\n\n[version:2.03.0]", '[version:2.03.0] is not a version marker'],
            'a leading zero first' => [[], "Merge\n\n[version:02.3.0]", '[version:02.3.0] is not a version marker'],
            'a misspelt bump' => [[], "Merge\n\n[bump:minro]", '[bump:minro] is not a version marker'],
            'a misspelt bump earlier' => [["Feature\n\n[bump:minro]"], 'Merge', '[bump:minro] is not a version marker'],
            'a bump in capitals' => [[], "Merge\n\n[Bump:Minor]", '[Bump:Minor] is not a version marker'],
            'a bump with a space inside its brackets' => [[], "Merge\n\n[ bump:minor]", '[ bump:minor] is not a version marker'],
            'a hold spaced around its colon' => [[], "Merge\n\n[bump : none]", '[bump : none] is not a version marker'],
            'a version in capitals earlier' => [["Feature\n\n[VERSION:2.0.0]"], 'Merge', '[VERSION:2.0.0] is not a version marker'],
            'the last version' => [[], "Merge\n\n[version:1.4.2]", '1.4.2 is not above v1.4.2, the last version'],
            'below the last version' => [[], "Merge\n\n[version:1.0.0]", '1.0.0 is not above v1.4.2, the last version'],
            'two versions on HEAD' => [[], "Merge\n\n[version:3.0.0] [version:2.5.0]", 'The markers name more than one version: [version:2.5.0] [version:3.0.0]'],
            'two versions earlier' => [["A\n\n[version:3.0.0]", "B\n\n[version:2.5.0]"], 'Merge', 'The markers name more than one version'],
        ];
    }

    /**
     * Versions compare number by number: 10.0.0 is above 9.9.9, and 9.0.0
     * is not above 10.0.0.
     */
    public function testVersionsCompareAsNumbers(): void
    {
        $this->history('v10.0.0');
        $this->commit("Merge\n\n[version:9.0.0]");
        $plan = $this->plan();
        $this->assertSame(1, $plan['exit'], $plan['output']);
        $this->assertStringContainsString('::error::9.0.0 is not above v10.0.0, the last version', $plan['output']);

        $this->history('v9.9.9');
        $this->commit("Merge\n\n[version:10.0.0]");
        $this->assertReleases('10.0.0', $this->plan());

        $this->history('v2.9.5');
        $this->commit("Merge\n\n[version:2.10.0]");
        $this->assertReleases('2.10.0', $this->plan());
    }

    /**
     * [bump:none] on HEAD releases nothing, and the run finishes green.
     */
    public function testBumpNoneOnHeadReleasesNothing(): void
    {
        $this->history('v1.4.2');
        $this->commit("Feature\n\n[bump:major]");
        $this->commit("Merge\n\nWait for the other SDKs.\n\n[bump:none]");
        $plan = $this->plan();

        $this->assertSame(0, $plan['exit'], $plan['output']);
        $this->assertSame(['release' => 'false', 'notify' => 'false'], $plan['outputs']);
        $this->assertStringContainsString('[bump:none] on HEAD: this merge releases nothing', $plan['output']);
    }

    /**
     * With no version tag, only [version:X.Y.Z] releases, with the subjects
     * of the newest 15 commits; [bump:none] holds.
     */
    public function testAFirstVersionIsNamed(): void
    {
        $this->history(null);
        for ($i = 1; $i <= 20; $i++) {
            $this->commit("Change $i");
        }
        $plan = $this->plan();
        $this->assertSame(1, $plan['exit'], $plan['output']);
        $this->assertStringContainsString('::error::There is no version tag yet: name the first version with [version:X.Y.Z] on HEAD, or hold with [bump:none]', $plan['output']);

        $this->commit("Merge\n\n[bump:minor]");
        $this->assertSame(1, $this->plan()['exit']);

        $this->commit("Merge\n\n[bump:none]");
        $this->assertSame('false', $this->plan()['outputs']['release'] ?? null);

        $this->commit("Merge\n\n[version:0.1.0]");
        $plan = $this->plan();
        $this->assertReleases('0.1.0', $plan);
        $subjects = ["- Merge", "- Merge", "- Merge"];
        for ($i = 20; $i >= 9; $i--) {
            $subjects[] = "- Change $i";
        }
        $this->assertSame(implode("\n", $subjects) . "\n", $plan['notes']);
    }

    /**
     * A merge a later release already holds releases and posts nothing, and
     * finishes green; a HEAD that is neither before nor after the last
     * version fails.
     */
    public function testAMergeALaterReleaseHoldsReleasesNothing(): void
    {
        $this->history('v1.0.0');
        $held = $this->commit('Fix a bug');
        $this->commit("Merge\n\n[bump:minor]");
        $this->tag('v1.1.0');
        $this->git('checkout', '-q', '--detach', $held);
        $plan = $this->plan();

        $this->assertSame(0, $plan['exit'], $plan['output']);
        $this->assertSame(['release' => 'false', 'notify' => 'false'], $plan['outputs']);
        $this->assertStringContainsString('v1.1.0, a later release, already holds HEAD\'s changes', $plan['output']);

        $this->git('checkout', '-q', '-b', 'elsewhere', 'v1.0.0');
        $this->commit('Something else');
        $plan = $this->plan();
        $this->assertSame(1, $plan['exit'], $plan['output']);
        $this->assertStringContainsString('::error::v1.1.0 is not on HEAD\'s history', $plan['output']);
    }

    /**
     * A HEAD that carries its version's tag keeps that version whatever its
     * markers say, with the notes since the version before it, so its run can
     * be re-run.
     */
    public function testATaggedHeadKeepsItsVersion(): void
    {
        $this->history('v1.0.0');
        $this->commit('Fix a bug');
        $this->commit("Merge\n\n[bump:minor]");
        $this->tag('v1.0.1');
        $plan = $this->plan();

        $this->assertReleases('1.0.1', $plan);
        $this->assertSame("- Merge\n- Fix a bug\n", $plan['notes']);
        $this->assertStringContainsString('HEAD already carries v1.0.1', $plan['output']);
    }

    // ------------------------------------------------------------------
    // Until a version is released on a merge.

    /**
     * Until the last version tag is on a commit that releases on a merge,
     * every push's HEAD names its version or holds with [bump:none]: the
     * push that adds the workflow, a direct push of several commits, and a
     * [bump:minor] merge after the adoption's own run failed alike. A
     * repository whose tagged commit had another publish workflow is held
     * the same way. Once a version is released on a merge, the next push is
     * versioned by its markers.
     */
    public function testUntilAVersionIsReleasedOnAMergeEveryPushNamesItsVersion(): void
    {
        $this->history('v1.0.0', false);
        @mkdir($this->repo . '/.github/workflows', 0777, true);
        file_put_contents($this->repo . '/.github/workflows/publish.yml', "on:\n  release:\n    types: [published]\n");
        $this->git('add', '-A');
        $this->commit('Publish on a release');
        $this->git('tag', '-f', 'v1.0.0');
        $this->addReleaseOnMerge();
        $this->commit('Release every merge');
        $this->commit('Break the API');
        $error = '::error::v1.0.0 was not released on a merge: until one is, HEAD names the version with [version:X.Y.Z] or holds with [bump:none]';

        $plan = $this->plan();
        $this->assertSame(1, $plan['exit'], $plan['output']);
        $this->assertStringContainsString($error, $plan['output']);
        $this->assertArrayNotHasKey('release', $plan['outputs']);

        $this->commit("Merge\n\n[bump:none]");
        $plan = $this->plan();
        $this->assertSame(0, $plan['exit'], $plan['output']);
        $this->assertSame('false', $plan['outputs']['release']);

        $this->commit("Merge\n\n[bump:minor]");
        $this->assertStringContainsString($error, $this->plan()['output']);

        // A [version:] on an earlier commit is not HEAD's.
        $this->commit("Feature\n\n[version:2.0.0]");
        $this->commit('Merge');
        $this->assertStringContainsString($error, $this->plan()['output']);

        // A pull request's dry run is held the same way.
        $event = $this->dir . '/event.json';
        file_put_contents($event, json_encode(['pull_request' => ['title' => 'Fix', 'body' => "Fix it.\n\n[bump:minor]"]]));
        $dry = $this->plan(['DRY_RUN' => 'true', 'GITHUB_EVENT_NAME' => 'pull_request', 'GITHUB_EVENT_PATH' => $event]);
        $this->assertSame(1, $dry['exit'], $dry['output']);
        $this->assertStringContainsString($error, $dry['output']);

        $this->commit("Merge\n\nChanges since [version:3.0.0] was planned.\n\n[version:2.0.0]");
        $this->assertReleases('2.0.0', $this->plan());

        // Released on a merge: the next push is versioned by its markers.
        $this->tag('v2.0.0');
        $this->commit('Fix again');
        $this->assertReleases('2.0.1', $this->plan());
    }

    // ------------------------------------------------------------------
    // The summary and the notification.

    /**
     * [deploy_summary] on HEAD gives HEAD's body without its directive lines
     * or carriage returns: the pull request's description.
     */
    public function testDeploySummaryGivesTheDescription(): void
    {
        $this->history('v1.4.2');
        $this->commit('Fix a bug');
        $this->commit("Fix the catalog (#12)\r\n\r\n### Fixed\r\n\r\n- A phrase is registered once.\r\n\r\n[bump:minor] [deploy_summary]\r\n");
        $plan = $this->plan();

        $this->assertReleases('1.5.0', $plan);
        $this->assertSame("### Fixed\n\n- A phrase is registered once.\n", $plan['notes']);
    }

    /**
     * Without [deploy_summary], or when it leaves nothing, the subjects since
     * the last version tag, newest first: merge commits, release commits and
     * a commit with [skip changelog] on a directive line are left out, one
     * that names it in a sentence is kept, and at most 15 are listed.
     */
    public function testTheSubjectsSinceTheLastVersionTag(): void
    {
        $this->history('v1.4.2');
        $this->git('checkout', '-q', '-b', 'topic');
        $this->commit('Work on a branch');
        $this->git('checkout', '-q', 'main');
        $this->commit('Fix a bug');
        $this->commit("Tidy the tests\n\n[skip changelog]");
        $this->commit('Mention [skip changelog] in a sentence');
        $this->commit('Release v1.4.3');
        $this->commit('[bump:minor] Start the next minor');
        $this->commit('[version:2.0.0] said in a subject');
        $this->clock += 60;
        $this->git('merge', '-q', '--no-ff', 'topic', '-m', "Merge branch topic\n\n[deploy_summary]");
        $this->pulls($this->rev('HEAD'), []);
        $plan = $this->plan();

        $this->assertReleases('1.4.3', $plan);
        $this->assertSame("- Mention [skip changelog] in a sentence\n- Fix a bug\n- Work on a branch\n", $plan['notes']);

        for ($i = 1; $i <= 20; $i++) {
            $this->commit("Change $i");
        }
        $notes = explode("\n", trim($this->plan()['notes']));
        $this->assertCount(15, $notes);
        $this->assertSame('- Change 20', $notes[0]);
    }

    /**
     * [skip notification] on HEAD silences the announcement, unless [notify]
     * is there too; markers on earlier commits never silence one. Re-running
     * the run of a released HEAD announces its version again, unless HEAD's
     * markers silence it.
     *
     * @dataProvider notificationProvider
     */
    public function testSkipNotificationOnHeadSilencesTheAnnouncement(array $earlier, string $head, string $notify, bool $released = false): void
    {
        $this->history('v1.4.2');
        foreach ($earlier as $message) {
            $this->commit($message);
        }
        $this->commit($head);
        if ($released) {
            $this->tag('v1.4.3');
        }

        $this->assertReleases('1.4.3', $this->plan(), $notify);
    }

    public function notificationProvider(): array
    {
        return [
            'nothing' => [[], 'Merge', 'true'],
            '[skip notification] on HEAD' => [[], "Merge\n\n[skip notification]", 'false'],
            'with [notify] beside it' => [[], "Merge\n\n[skip notification] [notify]", 'true'],
            'with [notify] on another line' => [[], "Merge\n\n[skip notification]\n[notify]", 'true'],
            '[skip notification] earlier only' => [["Fix\n\n[skip notification]"], 'Merge', 'true'],
            'a re-run of a released HEAD' => [[], 'Merge', 'true', true],
            'a re-run of a released HEAD with [skip notification]' => [[], "Merge\n\n[skip notification]", 'false', true],
        ];
    }

    // ------------------------------------------------------------------
    // The dry run.

    /**
     * On a pull request, the dry run reads the description from the event
     * file as the merge's body, prints the version and notes the merge would
     * release, with workflow commands stopped, and releases nothing.
     */
    public function testAPullRequestsDryRunReadsItsDescription(): void
    {
        $this->history('v1.4.2');
        $this->commit('Fix a bug');
        $event = $this->dir . '/event.json';
        file_put_contents($event, json_encode(['pull_request' => [
            'title' => 'Fix the catalog',
            'body' => "### Fixed\r\n\r\n::error::x\r\n\r\n[bump:minor] [deploy_summary]",
            'base' => ['sha' => $this->rev('HEAD~1')],
        ]]));
        $plan = $this->plan(['DRY_RUN' => 'true', 'GITHUB_EVENT_NAME' => 'pull_request', 'GITHUB_EVENT_PATH' => $event]);

        $this->assertReleases('1.5.0', $plan);
        $this->assertStringContainsString('Dry run: this merge would release 1.5.0 (v1.5.0)', $plan['output']);
        $this->assertSame("### Fixed\n\n::error::x\n", $plan['notes']);
        $this->assertMatchesRegularExpression('/^::stop-commands::([0-9a-f]{32})\n### Fixed\n\n::error::x\n::\1::$/m', $plan['output']);
        $this->assertDoesNotMatchRegularExpression('/^::error::/m', preg_replace('/^::stop-commands::.*?^::[0-9a-f]{32}::$/ms', '', $plan['output']));
    }

    /**
     * The control: a parser that reads a marker anywhere in a message, not
     * only on a directive line, fails the sentence vector.
     */
    public function testAParserReadingMarkersAnywhereFailsTheSentenceVector(): void
    {
        $anywhere = $this->scripts(['commit-text.sh' => ["tr -d '\\r' | grep -E \"\$DIRECTIVE_LINE\" || true" => "tr -d '\\r'"]]);

        $this->history('v1.4.2');
        $this->commit("Merge pull request #3\n\nThis is not a [bump:minor], only a fix.");

        $this->assertReleases('1.4.3', $this->plan());
        $this->assertReleases('1.5.0', $this->plan([], $anywhere));
    }

    // ------------------------------------------------------------------
    // A merge, read through its pull request.

    /**
     * GitHub writes a merge commit's body from the description wrapped at 72
     * columns, so a merge is read through its pull request: the notes are
     * the description as written, its 200-column line and its nested bullet
     * whole, and only the merge is looked up.
     */
    public function testAMergeIsReadThroughItsPullRequest(): void
    {
        $this->history('v1.4.2');
        $this->commit('Fix a bug');
        $long = 'One line of the description runs on past the 72 columns GitHub wraps a merge commit at,' . str_repeat(' and on', 16) . ' to here.';
        $nested = '  - A nested bullet whose text runs past the 72 columns of the wrap, so its tail would lose its indentation.';
        $description = "### Fixed\r\n\r\n$long\r\n\r\n- A bullet\r\n$nested\r\n\r\n[bump:minor] [deploy_summary]\r\n";
        $this->assertGreaterThanOrEqual(200, strlen($long));
        $sha = $this->merge('Fix the catalog', $description);
        $this->assertStringNotContainsString($nested, $this->git('log', '-1', '--format=%B'));
        $plan = $this->plan();

        $this->assertReleases('1.5.0', $plan);
        $this->assertSame("### Fixed\n\n$long\n\n- A bullet\n$nested\n", $plan['notes']);
        $this->assertSame([$sha], $this->lookups());
    }

    /**
     * A sentence naming a marker that the wrap leaves alone on a line of the
     * merge commit counts nowhere: not on HEAD, in the dry run and on the
     * merge alike, and not on an earlier merge since the last tag.
     */
    public function testAMarkerTheWrapLeavesAloneOnALineDoesNotCount(): void
    {
        $this->history('v1.4.2');
        $this->commit('Fix a bug');
        $description = "Fixes the catalog.\n\n" . $this->sentenceTheWrapSplits('[bump:none]');
        $this->merge('Fix the catalog', $description);
        $this->assertContains('[bump:none]', explode("\n", $this->git('log', '-1', '--format=%B')));

        $this->assertReleases('1.4.3', $this->plan());
        $event = $this->dir . '/event.json';
        file_put_contents($event, json_encode(['pull_request' => ['title' => 'Fix the catalog', 'body' => $description]]));
        $this->assertReleases('1.4.3', $this->plan(['DRY_RUN' => 'true', 'GITHUB_EVENT_NAME' => 'pull_request', 'GITHUB_EVENT_PATH' => $event]));

        $this->history('v1.4.2');
        $this->merge('Rework the cache', "Reworks the cache.\n\n" . $this->sentenceTheWrapSplits('[bump:major]'));
        $this->commit('Fix a typo');
        $this->assertReleases('1.4.3', $this->plan());
    }

    /**
     * A description changed after the merge no longer equals the merge
     * commit, so neither is the text merged as written: on HEAD the run fails
     * before anything is published; an earlier merge since the last tag is
     * read from its body.
     */
    public function testADescriptionEditedAfterTheMerge(): void
    {
        $this->history('v1.4.2');
        $sha = $this->merge('Fix the catalog', "Fixes the catalog.\n\n[bump:minor] [deploy_summary]");
        $this->describe($sha, "Fixes the catalogue.\n\n[bump:major] [deploy_summary]");
        $plan = $this->plan();

        $this->assertSame(1, $plan['exit'], $plan['output']);
        $this->assertStringContainsString('::error::The description of pull request #7 was edited after the merge, so the text it merged is unknown: put the description back as it was merged and re-run', $plan['output']);
        $this->assertArrayNotHasKey('release', $plan['outputs']);

        $this->commit('Fix a typo');
        $this->assertReleases('1.5.0', $this->plan());
    }

    /**
     * A description changed in white space alone still equals the merge
     * commit: it gives the notes, and a marker its edit put on a line of its
     * own, which the merge commit holds in a sentence, does not count.
     */
    public function testADescriptionEditedInWhiteSpaceAloneGivesTheNotes(): void
    {
        $this->history('v1.4.2');
        $sha = $this->merge('Fix the catalog', "Fixes the catalog without a [bump:major] at all.\n\n[deploy_summary]");
        $this->describe($sha, "Fixes the catalog without a\n[bump:major]\nat all.\n\n[deploy_summary]");
        $plan = $this->plan();

        $this->assertReleases('1.4.3', $plan);
        $this->assertSame("Fixes the catalog without a\n[bump:major]\nat all.\n", $plan['notes']);
    }

    /**
     * A commit no pull request merged, a direct push included, and one whose
     * listed pull request merged as another commit (a commit on its
     * branch), are read as their body.
     */
    public function testACommitNoPullRequestMergedIsReadAsItsBody(): void
    {
        $this->history('v1.4.2');
        $this->commit("Fix a bug\n\n[bump:minor]");
        $this->assertReleases('1.5.0', $this->plan());

        $sha = $this->commit("Work on a branch\n\n[bump:minor] [deploy_summary]");
        $this->pulls($sha, [['number' => 3, 'merge_commit_sha' => str_repeat('f', 40), 'merged_at' => '2026-12-11T17:20:50Z', 'body' => "Another text.\n\n[version:9.0.0] [deploy_summary]"]]);
        $plan = $this->plan();
        $this->assertReleases('1.5.0', $plan);
        $this->assertSame("- Work on a branch\n- Fix a bug\n", $plan['notes']);
    }

    /**
     * A lookup GitHub answers with an error fails the run before anything is
     * published, on HEAD and on an earlier commit alike.
     */
    public function testALookupThatFailsFailsTheRun(): void
    {
        $this->history('v1.4.2');
        $sha = $this->commit("Feature\n\n[bump:minor]");
        touch($this->dir . '/pulls/' . $sha . '.fail');
        $plan = $this->plan();
        $this->assertSame(1, $plan['exit'], $plan['output']);
        $this->assertStringContainsString('::error::GitHub could not be asked which pull request merged ' . substr($sha, 0, 7), $plan['output']);
        $this->assertArrayNotHasKey('release', $plan['outputs']);

        $this->commit('Fix a typo');
        $plan = $this->plan();
        $this->assertSame(1, $plan['exit'], $plan['output']);
        $this->assertArrayNotHasKey('release', $plan['outputs']);
    }

    /**
     * A commit's text never holds a directive line its body lacks, so only a
     * commit whose body holds one is looked up: a subject is read as it is,
     * and a direct push whose subject is [bump:none] releases nothing.
     */
    public function testOnlyACommitWhoseBodyHoldsADirectiveLineIsLookedUp(): void
    {
        $this->history('v1.4.2');
        $this->commit('Fix a bug');
        $feature = $this->commit("Feature\n\n[bump:minor]");
        $this->commit('[skip changelog]');
        $this->commit('Merge');
        $plan = $this->plan();

        $this->assertReleases('1.5.0', $plan);
        $this->assertSame([$feature], $this->lookups());

        $this->commit('[bump:none]');
        $plan = $this->plan();
        $this->assertSame(['release' => 'false', 'notify' => 'false'], $plan['outputs'], $plan['output']);
        $this->assertSame([], $this->lookups());
    }

    /**
     * GitHub would split a directive line longer than 72 characters in the
     * merge commit, so the release would never read it: the dry run fails.
     * The line is counted in code points, its indentation included and its
     * carriage return not.
     *
     * @dataProvider directiveLineLengthProvider
     */
    public function testADirectiveLineLongerThan72CharactersFailsTheDryRun(string $line, bool $fails): void
    {
        $this->history('v1.4.2');
        $this->commit('Fix a bug');
        $event = $this->dir . '/event.json';
        file_put_contents($event, json_encode(['pull_request' => ['number' => 5, 'title' => 'Fix', 'body' => "Fixes it.\r\n\r\n$line\r\n"]]));
        $plan = $this->plan(['DRY_RUN' => 'true', 'GITHUB_EVENT_NAME' => 'pull_request', 'GITHUB_EVENT_PATH' => $event]);

        if (!$fails) {
            $this->assertReleases('1.5.0', $plan);

            return;
        }
        $this->assertSame(1, $plan['exit'], $plan['output']);
        $this->assertStringContainsString('::error::A directive line of the description is longer than 72 characters', $plan['output']);
        $this->assertArrayNotHasKey('release', $plan['outputs']);
    }

    public function directiveLineLengthProvider(): array
    {
        // [bump:minor] and a marker of $width code points, $indent spaces in.
        $line = function (int $width, int $indent = 0, string $letter = 'x'): string {
            return str_repeat(' ', $indent) . '[bump:minor] [' . str_repeat($letter, $width - $indent - 15) . ']';
        };

        return [
            '72 characters' => [$line(72), false],
            '73 characters' => [$line(73), true],
            '72 code points in more bytes' => [$line(72, 0, 'é'), false],
            '73 with its indentation' => [$line(73, 2), true],
        ];
    }

    /**
     * GitHub writes a merge commit's subject line as the pull request's
     * title and its number, `<title> (#<number>)`, so a title made only of
     * markers counts in neither the dry run nor the merge: both give a patch.
     */
    public function testATitleOfOnlyMarkersCountsInNeitherTheDryRunNorTheMerge(): void
    {
        $this->history('v1.4.2');
        $this->commit('Fix a bug');
        $event = $this->dir . '/event.json';
        file_put_contents($event, json_encode(['pull_request' => ['number' => 5, 'title' => '[bump:none]', 'body' => 'Fixes it.']]));
        $this->assertReleases('1.4.3', $this->plan(['DRY_RUN' => 'true', 'GITHUB_EVENT_NAME' => 'pull_request', 'GITHUB_EVENT_PATH' => $event]));

        $this->merge('[bump:none]', 'Fixes it.', 5);
        $this->assertReleases('1.4.3', $this->plan());
    }

    /**
     * Every directive line counts, one inside a fenced code block too, as the
     * deploy script reads it.
     */
    public function testAMarkerLineInsideAFencedCodeBlockCounts(): void
    {
        $this->history('v1.4.2');
        $this->merge('Document the markers', "How to hold a release:\n\n```\n[bump:minor]\n```");

        $this->assertReleases('1.5.0', $this->plan());
    }

    /**
     * The controls: a reader that takes the merge commit as it is fails the
     * wrap vectors, and one that takes the description without comparing it
     * with the body fails the edited-description vector.
     */
    public function testReadersThatSkipThePullRequestOrTheComparisonFailTheVectors(): void
    {
        $asItIs = $this->scripts(['commit-text.sh' => ['[ -s "$dir/body.directives" ] || return 0' => 'return 0']]);
        $unchecked = $this->scripts(['commit-text.sh' => ['if ! cmp -s "$dir/text.squeezed" "$dir/description.squeezed"; then' => 'if false; then']]);

        $this->history('v1.4.2');
        $this->merge('Fix the catalog', "Fixes the catalog.\n\n" . $this->sentenceTheWrapSplits('[bump:none]'));
        $this->assertReleases('1.4.3', $this->plan());
        $this->assertSame(['release' => 'false', 'notify' => 'false'], $this->plan([], $asItIs)['outputs']);

        $this->history('v1.4.2');
        $long = 'One line of the description runs on past the 72 columns GitHub wraps a merge commit at, and on.';
        $this->merge('Fix the catalog', "$long\n\n[deploy_summary]");
        $this->assertSame("$long\n", $this->plan()['notes']);
        $this->assertNotSame("$long\n", $this->plan([], $asItIs)['notes']);

        $this->history('v1.4.2');
        $sha = $this->merge('Fix the catalog', "Fixes the catalog.\n\n[bump:minor]");
        $this->describe($sha, "Fixes the catalogue.\n\n[bump:major]");
        $this->assertSame(1, $this->plan()['exit']);
        $this->assertSame('true', $this->plan([], $unchecked)['outputs']['release'] ?? null);
    }

    // ------------------------------------------------------------------
    // The tag and the GitHub release.

    /**
     * A new version gets its tag on HEAD and its GitHub release, titled with
     * the version, its notes read from their file.
     */
    public function testANewVersionIsTaggedAndReleased(): void
    {
        $run = $this->publish('404');

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertSame([
            'api repos/langsys/langsys-php/releases/tags/v1.0.1',
            'release create v1.0.1 --repo langsys/langsys-php --target 0123abc --title 1.0.1 --notes-file ' . $this->dir . '/notes.md',
        ], $run['gh']);
        $this->assertStringContainsString('Released 1.0.1: v1.0.1 on 0123abc', $run['output']);
    }

    /**
     * A re-run whose version has its GitHub release makes nothing; one whose
     * release is missing makes it.
     */
    public function testAReRunMakesOnlyWhatIsMissing(): void
    {
        $run = $this->publish('found');
        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertSame(['api repos/langsys/langsys-php/releases/tags/v1.0.1'], $run['gh']);
        $this->assertStringContainsString('v1.0.1 already has its GitHub release', $run['output']);
    }

    /**
     * On Packagist the tag is the version, so a re-run whose tag is below the
     * highest version tag, which only a tag pushed by hand can call for,
     * makes no GitHub release, which GitHub would mark the latest, and fails;
     * with its release made, it makes nothing. Versions compare as numbers.
     */
    public function testAReRunBelowTheHighestVersionMakesNoRelease(): void
    {
        $run = $this->publish('404', 'ok', '1.0.1', 'v1.0.1', ['v1.0.1', 'v1.1.0']);
        $this->assertSame(1, $run['exit'], $run['output']);
        $this->assertStringContainsString('::error::v1.0.1 is below v1.1.0, the highest version, so no GitHub release is made for it', $run['output']);
        $this->assertSame(['api repos/langsys/langsys-php/releases/tags/v1.0.1'], $run['gh']);

        $run = $this->publish('found', 'ok', '1.0.1', 'v1.0.1', ['v1.0.1', 'v1.1.0']);
        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertStringContainsString('v1.0.1 already has its GitHub release', $run['output']);

        $run = $this->publish('404', 'ok', '1.0.10', 'v1.0.10', ['v1.0.9', 'v1.0.10']);
        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertCount(2, $run['gh']);
    }

    /**
     * A version that is not a plain X.Y.Z, or a tag that is not v and the
     * version, fails before anything is made: the next run would not count
     * from it.
     */
    public function testATagThatIsNotTheVersionsIsRefused(): void
    {
        foreach ([['1.0.1', '1.0.1'], ['1.0.1', 'v1.0.2'], ['v1.0.1', 'vv1.0.1'], ['1.0', 'v1.0']] as list($version, $tag)) {
            $run = $this->publish('404', 'ok', $version, $tag);
            $this->assertSame(1, $run['exit'], $run['output']);
            $this->assertSame([], $run['gh'], "$version $tag");
        }
    }

    /**
     * A release that cannot be read or made fails the run, which then posts
     * the failure notice.
     */
    public function testAReleaseThatCannotBeMadeFailsTheRun(): void
    {
        $unread = $this->publish('fail');
        $this->assertSame(1, $unread['exit'], $unread['output']);
        $this->assertStringContainsString('::error::Whether v1.0.1 has a GitHub release could not be read', $unread['output']);
        $this->assertCount(1, $unread['gh']);

        $refused = $this->publish('404', 'fail');
        $this->assertSame(1, $refused['exit'], $refused['output']);
        $this->assertStringContainsString('::error::The GitHub release of v1.0.1 could not be made', $refused['output']);
    }

    // ------------------------------------------------------------------
    // The version in the files.

    /**
     * The version lives in its tag alone: Packagist reads it from the tag and
     * ships the tag's files as they are, so composer.json names none, and
     * CONFORMANCE.md names the spec it grades against, not a version. The
     * skill's frontmatter is held to the same by tests/Skill/SkillGateTest.
     * The GitHub releases are the changelog: CHANGELOG.md keeps the versions
     * up to 2.3.1 and points to the releases page for every later one.
     */
    public function testThePackagesFilesNameNoVersion(): void
    {
        $composer = json_decode(file_get_contents($this->root() . '/composer.json'), true);
        $conformance = file_get_contents($this->root() . '/CONFORMANCE.md');
        $changelog = file_get_contents($this->root() . '/CHANGELOG.md');

        $this->assertArrayNotHasKey('version', $composer);
        $this->assertMatchesRegularExpression('/^This file grades \*\*langsys\/langsys-php\*\* against SDK\s+specification \*\*\d+\.\d+\.\d+\*\*:/m', $conformance);

        preg_match_all('/^## \[(\d+\.\d+\.\d+)\]/m', $changelog, $versions);
        $this->assertSame('2.3.1', $versions[1][0] ?? null, 'CHANGELOG.md names a version after 2.3.1');
        usort($versions[1], 'version_compare');
        $this->assertSame('2.3.1', end($versions[1]), 'CHANGELOG.md names a version after 2.3.1');
        $this->assertStringContainsString('[the releases page](https://github.com/langsys/langsys-php/releases)', $changelog);
    }

    // ------------------------------------------------------------------
    // The workflow.

    /**
     * It runs on a push to main, on a pull request (a changed description
     * included) and by hand; a manual run and a pull request run only the
     * dry run.
     */
    public function testTheWorkflowReleasesOnlyAPushToMain(): void
    {
        $workflow = $this->workflow('release.yml');

        $this->assertSame(['main'], $workflow['on']['push']['branches']);
        $this->assertArrayNotHasKey('tags', $workflow['on']['push']);
        $this->assertSame(['main'], $workflow['on']['pull_request']['branches']);
        $this->assertSame(['opened', 'synchronize', 'reopened', 'edited'], $workflow['on']['pull_request']['types']);
        $this->assertArrayHasKey('workflow_dispatch', $workflow['on']);
        $this->assertSame(['contents' => 'read'], $workflow['permissions']);
        $this->assertSame(['ci', 'release', 'failure-notice', 'dry-run'], array_keys($workflow['jobs']));
        foreach (['ci', 'release'] as $job) {
            $this->assertSame("github.event_name == 'push'", $workflow['jobs'][$job]['if'] ?? null, $job);
        }
        $this->assertSame("github.event_name != 'push'", $workflow['jobs']['dry-run']['if'] ?? null);
    }

    /**
     * The release job needs the repository's CI, called once on the merge,
     * and CI does not also run on a push to main.
     */
    public function testTheReleaseNeedsTheTestsOnTheMerge(): void
    {
        $workflow = $this->workflow('release.yml');
        $ci = $this->workflow('ci.yml');

        $this->assertSame('./.github/workflows/ci.yml', $workflow['jobs']['ci']['uses'] ?? null);
        $this->assertSame('ci', $workflow['jobs']['release']['needs']);
        $this->assertArrayHasKey('workflow_call', $ci['on']);
        $this->assertArrayNotHasKey('push', $ci['on']);
    }

    /**
     * Pushes to main release one at a time, in order: the whole run, tests
     * included, waits in one queue that never cancels a run, and any other
     * run is a group of its own, out of the queue.
     */
    public function testPushesReleaseOneAtATimeInOrder(): void
    {
        $workflow = $this->workflow('release.yml');

        $this->assertSame(
            ['group' => "\${{ github.event_name == 'push' && 'release' || github.run_id }}", 'queue' => 'max'],
            $workflow['concurrency'] ?? null
        );
        foreach ($workflow['jobs'] as $name => $job) {
            $this->assertArrayNotHasKey('concurrency', $job, $name);
        }
    }

    /**
     * The release job reads every tag, works out the plan, tags and makes the
     * release with write access only there, and the notes reach gh through
     * their file. Every job that reads tags checks out with fetch-depth 0.
     */
    public function testTheReleaseJobsSteps(): void
    {
        $workflow = $this->workflow('release.yml');
        $job = $workflow['jobs']['release'];
        $runs = array_map(function ($step) {
            return $step['run'] ?? null;
        }, $job['steps']);
        $plan = array_search('bash .github/scripts/release-plan.sh', $runs, true);
        $publish = array_search('bash .github/scripts/publish-release.sh', $runs, true);

        $this->assertSame(['contents' => 'write', 'pull-requests' => 'read', 'actions' => 'read'], $job['permissions'] ?? null);
        $this->assertSame(['GH_TOKEN' => '${{ github.token }}', 'NOTES_FILE' => '${{ runner.temp }}/release-notes.md'], $job['steps'][$plan]['env'] ?? null);
        $this->assertIsInt($plan);
        $this->assertGreaterThan($plan, $publish);
        $this->assertSame('plan', $job['steps'][$plan]['id'] ?? null);
        $this->assertSame("steps.plan.outputs.release == 'true'", $job['steps'][$publish]['if'] ?? null);
        $this->assertSame([
            'GH_TOKEN' => '${{ github.token }}',
            'VERSION' => '${{ steps.plan.outputs.version }}',
            'TAG' => '${{ steps.plan.outputs.tag }}',
            'NOTES_FILE' => $job['steps'][$plan]['env']['NOTES_FILE'],
        ], $job['steps'][$publish]['env']);
        foreach (['release', 'dry-run'] as $name) {
            $checkout = $workflow['jobs'][$name]['steps'][0];
            $this->assertSame('actions/checkout@v4', $checkout['uses'] ?? null, $name);
            $this->assertSame('0', $checkout['with']['fetch-depth'] ?? null, $name);
        }

        $publishing = preg_replace('/^\s*#.*$/m', '', file_get_contents($this->root() . '/.github/scripts/publish-release.sh'));
        $this->assertSame(1, preg_match_all('/^gh release create .*$/m', $publishing, $create));
        $this->assertStringContainsString(' --notes-file "$NOTES_FILE"', $create[0][0]);
        $this->assertDoesNotMatchRegularExpression('/ (--notes|-n|-F) (?!"\$NOTES_FILE")/', $create[0][0]);
    }

    /**
     * No step or job output carries the notes: the plan gives only the
     * release's yes or no, its version, tag and whether it is announced.
     */
    public function testNoOutputCarriesTheNotes(): void
    {
        $job = $this->workflow('release.yml')['jobs']['release'];
        preg_match_all('/^\s*out (\w+) /m', file_get_contents($this->root() . '/.github/scripts/release-plan.sh'), $names);

        $this->assertSame(['version' => '${{ steps.plan.outputs.version }}'], $job['outputs']);
        $this->assertSame(['notify', 'release', 'tag', 'version'], array_values(array_unique($this->sorted($names[1]))));
    }

    /**
     * The dry run is handed nothing secret and nothing of the description:
     * the script reads it from the event file. Its token reads the
     * repository and its pull requests, to read earlier merges as the
     * release does.
     */
    public function testTheDryRunIsHandedNoSecret(): void
    {
        $job = $this->workflow('release.yml')['jobs']['dry-run'];
        $step = $job['steps'][1];

        $this->assertSame('bash .github/scripts/release-plan.sh', $step['run'] ?? null);
        $this->assertSame(['GH_TOKEN', 'DRY_RUN', 'NOTES_FILE'], array_keys($step['env']));
        $this->assertSame('${{ github.token }}', $step['env']['GH_TOKEN']);
        $this->assertSame('true', $step['env']['DRY_RUN']);
        $this->assertSame(['contents' => 'read', 'pull-requests' => 'read'], $job['permissions'] ?? null);
    }

    /**
     * Every job that reads a commit's text looks up its pull request, so it
     * holds pull-requests: read: the plan's and the failure notice's.
     */
    public function testEveryJobThatLooksUpAPullRequestMayReadThem(): void
    {
        $jobs = $this->workflow('release.yml')['jobs'];
        $readers = [];
        foreach ($jobs as $name => $job) {
            foreach ($job['steps'] ?? [] as $step) {
                if (in_array($step['run'] ?? null, ['bash .github/scripts/release-plan.sh', 'bash .github/scripts/announce-release.sh'], true)) {
                    $readers[] = $name;
                    $this->assertSame('read', $job['permissions']['pull-requests'] ?? null, $name);
                    $this->assertSame('${{ github.token }}', $step['env']['GH_TOKEN'] ?? null, $name);
                }
            }
        }
        $this->assertSame(['release', 'failure-notice', 'dry-run'], array_values(array_unique($readers)));
    }

    /**
     * A called workflow's jobs get no permission its caller does not grant,
     * and GitHub refuses the whole run at its start when one asks for more,
     * which only a push to main would show: every permission a job of ci.yml
     * asks for, its call in release.yml grants. The controls: a call that
     * drops actions: read, and one granting nothing itself, which leaves the
     * workflow's contents: read, each fall short.
     */
    public function testTheCallerGrantsEveryPermissionTheCalledWorkflowAsksFor(): void
    {
        $release = file_get_contents($this->root() . '/.github/workflows/release.yml');
        $ci = $this->workflow('ci.yml');
        $this->assertSame([], $this->beyondTheCall(WorkflowYaml::read($release), $ci));

        $call = "    secrets: inherit\n    permissions:\n      contents: read\n      actions: read\n";
        $this->assertSame(1, substr_count($release, $call));
        foreach (["    secrets: inherit\n    permissions:\n      contents: read\n", "    secrets: inherit\n"] as $control) {
            $this->assertSame(
                ["ci.yml's announce-dry-run asks for actions: read"],
                $this->beyondTheCall(WorkflowYaml::read(str_replace($call, $control, $release)), $ci)
            );
        }
    }

    /**
     * What a job of ci.yml asks for beyond what release.yml's call of it
     * grants: the call's own permissions, or else its workflow's.
     */
    private function beyondTheCall(array $release, array $ci): array
    {
        $levels = ['none' => 0, 'read' => 1, 'write' => 2];
        $granted = $release['jobs']['ci']['permissions'] ?? $release['permissions'] ?? [];
        $beyond = [];
        foreach ($ci['jobs'] as $name => $job) {
            foreach ($job['permissions'] ?? $ci['permissions'] ?? [] as $scope => $level) {
                if ($levels[$level] > $levels[$granted[$scope] ?? 'none']) {
                    $beyond[] = "ci.yml's $name asks for $scope: $level";
                }
            }
        }

        return $beyond;
    }

    /**
     * Nothing else publishes: no workflow runs on a published release or a
     * pushed tag, which a tag made with the workflow's own token would never
     * start anyway.
     */
    public function testNoOtherWorkflowPublishes(): void
    {
        $files = glob($this->root() . '/.github/workflows/*.yml');
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $on = WorkflowYaml::read(file_get_contents($file))['on'];
            // `on: push` and `on: [push, release]` name events without filters.
            $events = is_array($on) ? (array_keys($on) === range(0, count($on) - 1) ? array_fill_keys($on, null) : $on) : [$on => null];
            $this->assertArrayNotHasKey('release', $events, basename($file));
            if (array_key_exists('push', $events)) {
                $push = $events['push'] ?? [];
                $this->assertArrayNotHasKey('tags', $push, basename($file));
                $this->assertArrayHasKey('branches', $push, basename($file) . ': a push with no branch filter runs on every tag pushed');
            }
        }
    }

    // ------------------------------------------------------------------

    private function root(): string
    {
        return dirname(__DIR__, 2);
    }

    private function workflow(string $name): array
    {
        return WorkflowYaml::read(file_get_contents($this->root() . '/.github/workflows/' . $name));
    }

    private function sorted(array $values): array
    {
        sort($values);

        return $values;
    }

    /**
     * A fresh repository on main: a first commit holding release on merge
     * (unless $releasesOnMerge is false), tagged $tag when one is given.
     */
    private function history(?string $tag = 'v1.0.0', bool $releasesOnMerge = true): void
    {
        exec('rm -rf ' . escapeshellarg($this->repo));
        mkdir($this->repo);
        $this->git('init', '-q', '-b', 'main');
        file_put_contents($this->repo . '/README.md', "A package\n");
        if ($releasesOnMerge) {
            $this->addReleaseOnMerge();
        }
        $this->git('add', '-A');
        $this->commit('Start');
        if ($tag !== null) {
            $this->tag($tag);
        }
    }

    /** Release on merge: its workflow and the script that reads the markers. */
    private function addReleaseOnMerge(): void
    {
        @mkdir($this->repo . '/.github/workflows', 0777, true);
        @mkdir($this->repo . '/.github/scripts', 0777, true);
        file_put_contents($this->repo . '/.github/workflows/release.yml', "name: Release\n");
        file_put_contents($this->repo . '/.github/scripts/release-plan.sh', "# Reads the markers.\n");
        $this->git('add', '-A');
    }

    /**
     * Commit $message as written, a minute after the commit before it: a
     * commit no pull request merged, as GitHub lists it.
     */
    private function commit(string $message): string
    {
        $file = $this->dir . '/message';
        file_put_contents($file, $message);
        $this->clock += 60;
        $this->git('commit', '-q', '--allow-empty', '--cleanup=verbatim', '-F', $file);
        $sha = $this->rev('HEAD');
        $this->pulls($sha, []);

        return $sha;
    }

    /**
     * Merge pull request #$number, whose description is $description, as
     * GitHub merges it: the merge commit's body is the description wrapped
     * at 72 columns, unless $body says otherwise. GitHub lists the pull
     * request for the merge, and another whose branch holds the commit.
     */
    private function merge(string $title, string $description, int $number = 7, ?string $body = null): string
    {
        $sha = $this->commit("$title (#$number)\n\n" . ($body ?? $this->wrap($description)));
        $this->pulls($sha, [
            ['number' => $number + 1, 'merge_commit_sha' => str_repeat('e', 40), 'merged_at' => null, 'body' => "[version:9.0.0]"],
            ['number' => $number, 'merge_commit_sha' => $sha, 'merged_at' => '2026-12-11T17:20:50Z', 'body' => $description],
        ]);

        return $sha;
    }

    /**
     * A description as GitHub writes it into a merge commit: carriage
     * returns gone, and every line longer than 72 columns broken at its
     * spaces, the lines a break makes losing their indentation.
     */
    private function wrap(string $description): string
    {
        $lines = [];
        foreach (explode("\n", str_replace("\r", '', $description)) as $line) {
            $lines[] = mb_strlen($line) > 72 ? wordwrap($line, 72, "\n", false) : $line;
        }

        return implode("\n", $lines);
    }

    /** Pull request #$number's description, changed after it merged $sha. */
    private function describe(string $sha, string $description, int $number = 7): void
    {
        $this->pulls($sha, [['number' => $number, 'merge_commit_sha' => $sha, 'merged_at' => '2026-12-11T17:20:50Z', 'body' => $description]]);
    }

    /**
     * A sentence naming $marker that GitHub's wrap leaves alone on a line:
     * the words before it fill 70 columns, and a link longer than the
     * rest of the line follows it.
     */
    private function sentenceTheWrapSplits(string $marker): string
    {
        $before = 'This merge names the marker only in a sentence, to explain it';
        while (strlen($before) < 70) {
            $before .= ' x';
        }
        $sentence = "$before $marker https://example.com/" . str_repeat('x', 60);
        $this->assertContains($marker, explode("\n", $this->wrap($sentence)));

        return $sentence;
    }

    /**
     * A copy of the release scripts with $changes made, each [old => new] of
     * a file found once: the path of its release-plan.sh.
     */
    private function scripts(array $changes): string
    {
        $copy = $this->dir . '/scripts-' . mt_rand();
        mkdir($copy);
        foreach (glob($this->root() . '/.github/scripts/*.sh') as $file) {
            $text = file_get_contents($file);
            foreach ($changes[basename($file)] ?? [] as $old => $new) {
                $this->assertSame(1, substr_count($text, $old), basename($file) . ': ' . $old);
                $text = str_replace($old, $new, $text);
            }
            file_put_contents($copy . '/' . basename($file), $text);
        }

        return $copy . '/release-plan.sh';
    }

    /** What GitHub lists as the pull requests holding $sha. */
    private function pulls(string $sha, array $pulls): void
    {
        file_put_contents($this->dir . '/pulls/' . $sha . '.json', json_encode($pulls));
    }

    /** The lookups the last run made, by commit. */
    private function lookups(): array
    {
        $log = $this->dir . '/gh.log';
        $lines = is_file($log) ? file($log, FILE_IGNORE_NEW_LINES) : [];

        return array_map(function ($line) {
            return preg_match('#commits/([0-9a-f]{40})/pulls#', $line, $m) ? $m[1] : $line;
        }, $lines);
    }

    private function tag(string $name): void
    {
        $this->git('tag', $name);
    }

    private function rev(string $name): string
    {
        return trim($this->git('rev-parse', $name));
    }

    private function git(string ...$args): string
    {
        $date = '@' . $this->clock . ' +0000';
        $process = proc_open(
            array_merge(['git', '-c', 'user.name=Test', '-c', 'user.email=test@example.com', '-c', 'commit.gpgsign=false', '-c', 'tag.gpgsign=false'], $args),
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->repo,
            ['PATH' => getenv('PATH'), 'HOME' => $this->dir, 'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_AUTHOR_DATE' => $date, 'GIT_COMMITTER_DATE' => $date]
        );
        $out = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), 'git ' . implode(' ', $args) . ': ' . $errors);

        return $out;
    }

    /**
     * Run the plan as a push to main does.
     *
     * @return array{exit: int, output: string, outputs: array, notes: string}
     */
    private function plan(array $env = [], ?string $script = null): array
    {
        $event = $this->dir . '/push.json';
        file_put_contents($event, json_encode(['ref' => 'refs/heads/main']));
        @unlink($this->dir . '/output');
        @unlink($this->dir . '/notes.md');
        @unlink($this->dir . '/gh.log');

        $process = proc_open(
            ['bash', $script ?? $this->root() . '/.github/scripts/release-plan.sh'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $this->repo,
            $env + [
                'PATH' => $this->dir . '/lookup:' . getenv('PATH'),
                'HOME' => $this->dir,
                'GIT_CONFIG_NOSYSTEM' => '1',
                'TMPDIR' => $this->dir . '/tmp',
                'NOTES_FILE' => $this->dir . '/notes.md',
                'GITHUB_OUTPUT' => $this->dir . '/output',
                'GITHUB_EVENT_NAME' => 'push',
                'GITHUB_EVENT_PATH' => $event,
                'GITHUB_REPOSITORY' => 'langsys/langsys-php',
                'GH_TOKEN' => 'token',
                'GH_LOG' => $this->dir . '/gh.log',
                'PULLS_DIR' => $this->dir . '/pulls',
            ]
        );
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        $this->assertSame(['.', '..'], scandir($this->dir . '/tmp'), 'The run left files behind.');

        $outputs = [];
        foreach (is_file($this->dir . '/output') ? file($this->dir . '/output', FILE_IGNORE_NEW_LINES) : [] as $line) {
            list($key, $value) = explode('=', $line, 2);
            $outputs[$key] = $value;
        }

        return [
            'exit' => $exit,
            'output' => $output,
            'outputs' => $outputs,
            'notes' => is_file($this->dir . '/notes.md') ? file_get_contents($this->dir . '/notes.md') : '',
        ];
    }

    /** The plan releases $version and, unless HEAD's markers silence it, announces it. */
    private function assertReleases(string $version, array $plan, string $notify = 'true'): void
    {
        $this->assertSame(0, $plan['exit'], $plan['output']);
        $this->assertSame(
            ['release' => 'true', 'version' => $version, 'tag' => 'v' . $version, 'notify' => $notify],
            $plan['outputs'],
            $plan['output']
        );
    }

    /**
     * Run publish-release.sh for v1.0.1 against a stand-in gh, in a checkout
     * holding $tags: the release read answers 'found', '404' or 'fail', and
     * making one 'ok' or 'fail'.
     *
     * @return array{exit: int, output: string, gh: string[]}
     */
    private function publish(string $read, string $create = 'ok', string $version = '1.0.1', string $tag = 'v1.0.1', array $tags = ['v1.0.0']): array
    {
        $this->history(null);
        foreach ($tags as $name) {
            $this->commit("Release $name");
            $this->tag($name);
        }
        mkdir($this->dir . '/bin');
        file_put_contents($this->dir . '/bin/gh', implode("\n", [
            '#!/bin/sh',
            'echo "$*" >> "$GH_LOG"',
            'case "$1 $READ $CREATE" in',
            '    "api found "*) echo \'{"tag_name": "v1.0.1"}\' ;;',
            '    "api 404 "*) echo "gh: Not Found (HTTP 404)" >&2; exit 1 ;;',
            '    "api fail "*) echo "gh: Server Error (HTTP 500)" >&2; exit 1 ;;',
            '    "release "*" ok") echo "https://github.com/langsys/langsys-php/releases/tag/v1.0.1" ;;',
            '    *) echo "gh: refused" >&2; exit 1 ;;',
            'esac',
            '',
        ]));
        chmod($this->dir . '/bin/gh', 0755);
        file_put_contents($this->dir . '/notes.md', "- Fix a bug\n");

        $process = proc_open(
            ['bash', $this->root() . '/.github/scripts/publish-release.sh'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $this->repo,
            [
                'PATH' => $this->dir . '/bin:' . getenv('PATH'),
                'HOME' => $this->dir,
                'GIT_CONFIG_NOSYSTEM' => '1',
                'TMPDIR' => $this->dir . '/tmp',
                'GH_LOG' => $this->dir . '/gh.log',
                'READ' => $read,
                'CREATE' => $create,
                'VERSION' => $version,
                'TAG' => $tag,
                'NOTES_FILE' => $this->dir . '/notes.md',
                'GITHUB_REPOSITORY' => 'langsys/langsys-php',
                'GITHUB_SHA' => '0123abc',
            ]
        );
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        $this->assertSame(['.', '..'], scandir($this->dir . '/tmp'), 'The run left files behind.');
        $gh = is_file($this->dir . '/gh.log') ? file($this->dir . '/gh.log', FILE_IGNORE_NEW_LINES) : [];
        @unlink($this->dir . '/gh.log');
        exec('rm -rf ' . escapeshellarg($this->dir . '/bin'));

        return ['exit' => $exit, 'output' => $output, 'gh' => $gh];
    }
}
