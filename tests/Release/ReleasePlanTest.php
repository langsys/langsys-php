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
 * main runs it, with the push event's "before". publish-release.sh tags the
 * version and makes the GitHub release, against a stand-in gh. The workflow
 * is checked too, since a script test passes whatever wraps the script. No
 * Langsys API answers here (CONF-2's n/a (pure)).
 */
final class ReleasePlanTest extends TestCase
{
    private const WORKFLOW = '.github/workflows/release.yml';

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
        mkdir($this->repo);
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
            'the last version' => [[], "Merge\n\n[version:1.4.2]", '1.4.2 is not above v1.4.2, the last version'],
            'below the last version' => [[], "Merge\n\n[version:1.0.0]", '1.0.0 is not above v1.4.2, the last version'],
            'two versions on HEAD' => [[], "Merge\n\n[version:3.0.0] [version:2.5.0]", 'The markers name more than one version'],
            'two versions earlier' => [["A\n\n[version:3.0.0]", "B\n\n[version:2.5.0]"], 'Merge', 'The markers name more than one version'],
        ];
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
     * of the newest 15 commits.
     */
    public function testAFirstVersionIsNamed(): void
    {
        $this->history(null);
        for ($i = 1; $i <= 20; $i++) {
            $this->commit("Change $i");
        }
        $plan = $this->plan();
        $this->assertSame(1, $plan['exit'], $plan['output']);
        $this->assertStringContainsString('::error::There is no version tag yet: a first version is named with [version:X.Y.Z]', $plan['output']);

        $this->commit("Merge\n\n[bump:minor]");
        $this->assertSame(1, $this->plan()['exit']);

        $this->commit("Merge\n\n[version:0.1.0]");
        $plan = $this->plan();
        $this->assertReleases('0.1.0', $plan);
        $subjects = ["- Merge", "- Merge"];
        for ($i = 20; $i >= 8; $i--) {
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
    // The push that adds the workflow.

    /**
     * The push whose main before it held no release workflow, a merge or a
     * direct push of several commits, names its version or releases nothing.
     */
    public function testThePushThatAddsTheWorkflowChoosesItsVersion(): void
    {
        // The push's first commit adds the workflow, so only "before" shows
        // that main held none.
        $this->history('v1.0.0', false);
        $before = $this->rev('HEAD');
        $this->addWorkflow();
        $this->commit('Release every merge');
        $this->commit('Break the API');
        $this->commit('Fix');

        $plan = $this->plan(['before' => $before]);
        $this->assertSame(1, $plan['exit'], $plan['output']);
        $this->assertStringContainsString('::error::The push that adds the release workflow carries [bump:none] or the next release\'s [version:X.Y.Z] on its HEAD', $plan['output']);

        // A push event that names no "before", or a new branch's, is held to
        // the same.
        $this->assertSame(1, $this->plan(['before' => ''])['exit']);
        $this->assertSame(1, $this->plan(['before' => str_repeat('0', 40)])['exit']);

        $this->commit("Merge\n\n[bump:minor]");
        $this->assertSame(1, $this->plan(['before' => $before])['exit']);

        $this->commit("Merge\n\n[version:2.0.0]");
        $this->assertReleases('2.0.0', $this->plan(['before' => $before]));

        $this->commit("Merge\n\n[bump:none]");
        $plan = $this->plan(['before' => $before]);
        $this->assertSame(0, $plan['exit'], $plan['output']);
        $this->assertSame('false', $plan['outputs']['release']);

        // A later push, whose main before it holds the workflow, reads the
        // markers since v1.0.0: [version:2.0.0] among them.
        $this->commit('Fix again');
        $this->assertReleases('2.0.0', $this->plan());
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
     * is there too; markers on earlier commits never silence one.
     *
     * @dataProvider notificationProvider
     */
    public function testSkipNotificationOnHeadSilencesTheAnnouncement(array $earlier, string $head, string $notify): void
    {
        $this->history('v1.4.2');
        foreach ($earlier as $message) {
            $this->commit($message);
        }
        $this->commit($head);

        $this->assertSame($notify, $this->plan()['outputs']['notify'] ?? null);
    }

    public function notificationProvider(): array
    {
        return [
            'nothing' => [[], 'Merge', 'true'],
            '[skip notification] on HEAD' => [[], "Merge\n\n[skip notification]", 'false'],
            'with [notify] beside it' => [[], "Merge\n\n[skip notification] [notify]", 'true'],
            'with [notify] on another line' => [[], "Merge\n\n[skip notification]\n[notify]", 'true'],
            '[skip notification] earlier only' => [["Fix\n\n[skip notification]"], 'Merge', 'true'],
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
        $script = file_get_contents($this->root() . '/.github/scripts/release-plan.sh');
        $line = "tr -d '\\r' | grep -E '^[[:space:]]*(\\[[^][]*\\][[:space:]]*)+$' || true";
        $this->assertSame(1, substr_count($script, $line));
        $anywhere = $this->dir . '/anywhere.sh';
        file_put_contents($anywhere, str_replace($line, "tr -d '\\r'", $script));

        $this->history('v1.4.2');
        $this->commit("Merge pull request #3\n\nThis is not a [bump:minor], only a fix.");

        $this->assertReleases('1.4.3', $this->plan());
        $this->assertReleases('1.5.0', $this->plan([], $anywhere));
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
     */
    public function testThePackagesFilesNameNoVersion(): void
    {
        $composer = json_decode(file_get_contents($this->root() . '/composer.json'), true);
        $conformance = file_get_contents($this->root() . '/CONFORMANCE.md');

        $this->assertArrayNotHasKey('version', $composer);
        $this->assertMatchesRegularExpression('/^This file grades \*\*langsys\/langsys-php\*\* against SDK\s+specification \*\*\d+\.\d+\.\d+\*\*:/m', $conformance);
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
     * One release at a time: the release job alone carries the concurrency
     * group, which queues runs and never cancels one.
     */
    public function testReleasesWaitInOneQueue(): void
    {
        $workflow = $this->workflow('release.yml');

        $this->assertArrayNotHasKey('concurrency', $workflow);
        foreach ($workflow['jobs'] as $name => $job) {
            if ($name === 'release') {
                $this->assertSame(['group' => 'release', 'queue' => 'max'], $job['concurrency'] ?? null);
            } else {
                $this->assertArrayNotHasKey('concurrency', $job, $name);
            }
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

        $this->assertSame(['contents' => 'write'], $job['permissions'] ?? null);
        $this->assertIsInt($plan);
        $this->assertGreaterThan($plan, $publish);
        $this->assertSame('plan', $job['steps'][$plan]['id'] ?? null);
        $this->assertSame("steps.plan.outputs.release == 'true'", $job['steps'][$publish]['if'] ?? null);
        $this->assertSame($job['steps'][$plan]['env']['NOTES_FILE'], $job['steps'][$publish]['env']['NOTES_FILE']);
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
     * the script reads it from the event file.
     */
    public function testTheDryRunIsHandedNoSecret(): void
    {
        $job = $this->workflow('release.yml')['jobs']['dry-run'];
        $step = $job['steps'][1];

        $this->assertSame('bash .github/scripts/release-plan.sh', $step['run'] ?? null);
        $this->assertSame(['DRY_RUN', 'NOTES_FILE'], array_keys($step['env']));
        $this->assertSame('true', $step['env']['DRY_RUN']);
        $this->assertArrayNotHasKey('permissions', $job);
    }

    /**
     * Nothing else publishes: no workflow runs on a published release or a
     * pushed tag, which a tag made with the workflow's own token would never
     * start anyway.
     */
    public function testNoOtherWorkflowPublishes(): void
    {
        foreach (glob($this->root() . '/.github/workflows/*.yml') as $file) {
            $on = WorkflowYaml::read(file_get_contents($file))['on'];
            $this->assertArrayNotHasKey('release', $on, basename($file));
            $this->assertArrayNotHasKey('tags', is_array($on['push'] ?? null) ? $on['push'] : [], basename($file));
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
     * A fresh repository on main: a first commit holding the release
     * workflow (unless $workflow is false), tagged $tag when one is given.
     */
    private function history(?string $tag = 'v1.0.0', bool $workflow = true): void
    {
        exec('rm -rf ' . escapeshellarg($this->repo));
        mkdir($this->repo);
        $this->git('init', '-q', '-b', 'main');
        file_put_contents($this->repo . '/README.md', "A package\n");
        if ($workflow) {
            $this->addWorkflow();
        }
        $this->git('add', '-A');
        $this->commit('Start');
        if ($tag !== null) {
            $this->tag($tag);
        }
    }

    private function addWorkflow(): void
    {
        @mkdir($this->repo . '/.github/workflows', 0777, true);
        file_put_contents($this->repo . '/' . self::WORKFLOW, "name: Release\n");
        $this->git('add', '-A');
    }

    /** Commit $message as written, a minute after the commit before it. */
    private function commit(string $message): string
    {
        $file = $this->dir . '/message';
        file_put_contents($file, $message);
        $this->clock += 60;
        $this->git('commit', '-q', '--allow-empty', '--cleanup=verbatim', '-F', $file);

        return $this->rev('HEAD');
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
     * Run the plan as a push to main does: GITHUB_EVENT_NAME push, with the
     * event's "before" (HEAD's first parent unless given).
     *
     * @return array{exit: int, output: string, outputs: array, notes: string}
     */
    private function plan(array $env = [], ?string $script = null): array
    {
        $event = $this->dir . '/push.json';
        $before = $env['before'] ?? trim($this->git('rev-parse', '-q', '--verify', 'HEAD^1'));
        unset($env['before']);
        file_put_contents($event, json_encode(['before' => $before]));
        @unlink($this->dir . '/output');
        @unlink($this->dir . '/notes.md');

        $process = proc_open(
            ['bash', $script ?? $this->root() . '/.github/scripts/release-plan.sh'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $this->repo,
            $env + [
                'PATH' => getenv('PATH'),
                'HOME' => $this->dir,
                'GIT_CONFIG_NOSYSTEM' => '1',
                'TMPDIR' => $this->dir . '/tmp',
                'NOTES_FILE' => $this->dir . '/notes.md',
                'GITHUB_OUTPUT' => $this->dir . '/output',
                'GITHUB_EVENT_NAME' => 'push',
                'GITHUB_EVENT_PATH' => $event,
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

    private function assertReleases(string $version, array $plan): void
    {
        $this->assertSame(0, $plan['exit'], $plan['output']);
        $this->assertSame(
            ['release' => 'true', 'version' => $version, 'tag' => 'v' . $version, 'notify' => $plan['outputs']['notify'] ?? null],
            $plan['outputs'],
            $plan['output']
        );
    }

    /**
     * Run publish-release.sh for v1.0.1 against a stand-in gh: the release
     * read answers 'found', '404' or 'fail', and making one 'ok' or 'fail'.
     *
     * @return array{exit: int, output: string, gh: string[]}
     */
    private function publish(string $read, string $create = 'ok'): array
    {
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
            $this->dir,
            [
                'PATH' => $this->dir . '/bin:' . getenv('PATH'),
                'HOME' => $this->dir,
                'TMPDIR' => $this->dir . '/tmp',
                'GH_LOG' => $this->dir . '/gh.log',
                'READ' => $read,
                'CREATE' => $create,
                'VERSION' => '1.0.1',
                'TAG' => 'v1.0.1',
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
