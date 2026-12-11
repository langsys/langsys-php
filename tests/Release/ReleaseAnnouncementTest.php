<?php

namespace Langsys\SDK\Tests\Release;

use PHPUnit\Framework\TestCase;

/**
 * .github/scripts/announce-release.sh announces a version in the Langsys Logs
 * channel in Mattermost, as the langsys bot (spec rule REL-1), or, with
 * NOTICE=failure, reports a failed release run there; in a dry run it prints
 * the message instead of posting it. The release run (release.yml) runs it
 * for real; CI and announce-release.yml run it as a dry run.
 *
 * The script runs here as it does on GitHub, against stand-ins: a `gh` that
 * serves the tag's release, the run's start and jobs, and the pull requests
 * GitHub lists for HEAD, PHP's own web server playing both Packagist and a
 * Mattermost that answers 201 only to the exact post, and wrappers around jq,
 * curl and git that record what each call was given. On CI these tests run on
 * Linux, whose 128 KiB limit on one argument the script must respect; so
 * there they may not skip.
 *
 * The workflow files are read too, since a test of the script passes whatever
 * wraps it.
 */
class ReleaseAnnouncementTest extends TestCase
{
    /** The post of v2.3.1 above its notes, as the Langsys API's deploy notice is laid out. */
    private const HEADER = '##### langsys/langsys-php - :rocket: Release v2.3.1 successful';
    private const FACTS = "`Version` 2.3.1\n"
        . "`Registry` [Packagist](https://packagist.org/packages/langsys/langsys-php#v2.3.1)\n"
        . "`Release notes` [GitHub](https://github.com/langsys/langsys-php/releases/tag/v2.3.1)";

    /**
     * Every secret holds this, so a test can see that none is printed: the
     * server's address in its host name, which curl's own errors would name,
     * and in its path.
     */
    private const SECRET = 'SECRET-7f3a';
    private const TOKEN = 'bot-token-SECRET-7f3a';
    private const CHANNEL = 'channel-SECRET-7f3a';

    /** Notes holding what would break a JSON or shell string they were pasted into. */
    private const RISKY = "Quotes \" ' and `ticks` \$(touch /tmp/langsys-pwned) \${HOME} \\ %s\r\nLine two\r\n";

    /** @var string */
    private static $dir;
    /** @var resource|null */
    private static $server;
    /** @var int */
    private static $port;
    /** @var int */
    private static $closedPort;
    /** @var resource|null A socket that accepts connections and never answers. */
    private static $silent;
    /** @var string */
    private static $silentAddress;

    public static function setUpBeforeClass(): void
    {
        if (!self::toolsArePresent()) {
            return;
        }

        self::$dir = sys_get_temp_dir() . '/langsys-announce-' . getmypid() . '-' . mt_rand();
        mkdir(self::$dir . '/bin', 0777, true);

        // gh, answering only the calls the script has to make, recording each
        // and whether a secret reached its environment, and refusing any
        // other: a run's jobs, from $FAKE_JOBS through its --jq filter; the
        // run's start, $FAKE_RUN_STARTED, or a failure when it is not set; the
        // pull requests GitHub lists for a commit, $FAKE_PULLS's file, a
        // failure for "fail", or none when it is not set; the latest release;
        // and a tag's release, which is $FAKE_RELEASE's file when the tag is
        // its tag_name, a 404 for "404", or a failure. Every tool the
        // stand-ins run themselves is named by its full path.
        $jq = trim((string) shell_exec('command -v jq'));
        file_put_contents(self::$dir . '/bin/gh', implode("\n", [
            '#!/bin/sh',
            'echo "$*" >> "$GH_LOG"',
            self::secretInEnvironment('gh'),
            'refuse() { echo "gh: refused: $*" >&2; exit 1; }',
            'case "$*" in',
            '    "api repos/langsys/langsys-php/actions/runs/"[0-9]*"/attempts/"[0-9]*"/jobs --paginate --jq "*)',
            '        [ -n "$FAKE_JOBS" ] || { echo "gh: Server Error (HTTP 500)" >&2; exit 1; }',
            '        filter=; previous=; for a in "$@"; do [ "$previous" = --jq ] && filter=$a; previous=$a; done',
            '        exec ' . escapeshellarg($jq) . ' -r "$filter" "$FAKE_JOBS" ;;',
            '    "api repos/langsys/langsys-php/actions/runs/"[0-9]*" --jq .run_started_at")',
            '        [ "$#" -eq 4 ] || refuse "$@"',
            '        [ -n "$FAKE_RUN_STARTED" ] || { echo "gh: Server Error (HTTP 500)" >&2; exit 1; }',
            '        echo "$FAKE_RUN_STARTED"; exit 0 ;;',
            '    "api --paginate repos/langsys/langsys-php/commits/"*"/pulls?per_page=100")',
            '        [ "$#" -eq 3 ] || refuse "$@"',
            '        case "$FAKE_PULLS" in',
            '            "") echo "[]"; exit 0 ;;',
            '            fail) echo "gh: Server Error (HTTP 500)" >&2; exit 1 ;;',
            '        esac',
            '        exec /bin/cat "$FAKE_PULLS" ;;',
            '    "api repos/langsys/langsys-php/releases/latest") tag= ;;',
            '    "api repos/langsys/langsys-php/releases/tags/v"*) tag=${2#repos/langsys/langsys-php/releases/tags/}; [ "$#" -eq 2 ] || refuse "$@" ;;',
            '    *) refuse "$@" ;;',
            'esac',
            'case "$FAKE_RELEASE" in',
            '    404) [ -z "$tag" ] || [ -z "$TAG" ] || [ "$tag" = "$TAG" ] || refuse "$@"',
            '         echo \'{"message": "Not Found"}\'; echo "gh: Not Found (HTTP 404)" >&2; exit 1 ;;',
            '    ""|fail) echo "gh: Server Error (HTTP 500)" >&2; exit 1 ;;',
            'esac',
            '[ -z "$tag" ] || [ "$(' . escapeshellarg($jq) . ' -r .tag_name "$FAKE_RELEASE")" = "$tag" ] || refuse "$@"',
            'cat "$FAKE_RELEASE"',
            '',
        ]));
        chmod(self::$dir . '/bin/gh', 0755);

        // jq, curl and git, each logging the longest argument and the size of
        // the environment it was given, whether an argument or the environment
        // held a secret, and, for curl, a post.
        foreach (['jq', 'curl', 'git'] as $tool) {
            $real = trim((string) shell_exec('command -v ' . $tool));
            file_put_contents(self::$dir . '/bin/' . $tool, implode("\n", [
                '#!/bin/sh',
                'longest=0',
                'for a in "$@"; do',
                '    [ "${#a}" -gt "$longest" ] && longest=${#a}',
                '    case "$a" in *' . self::SECRET . '*|*' . strtolower(self::SECRET) . '*) echo "' . $tool . ' secret in an argument" >> "$CALLS_LOG" ;; esac',
                '    [ "$a" = --data-binary ] && echo "' . $tool . ' post" >> "$CALLS_LOG"',
                'done',
                self::secretInEnvironment($tool),
                'echo "' . $tool . ' $longest $(/usr/bin/env | /usr/bin/wc -c | /usr/bin/tr -d \' \')" >> "$CALLS_LOG"',
                'exec ' . escapeshellarg($real) . ' "$@"',
                '',
            ]));
            chmod(self::$dir . '/bin/' . $tool, 0755);
        }

        file_put_contents(self::$dir . '/packagist.json', json_encode(['packages' => ['langsys/langsys-php' => [
            ['version' => 'v2.3.1', 'version_normalized' => '2.3.1.0'],
            ['version' => 'v2.4.0', 'version_normalized' => '2.4.0.0'],
        ]]]));
        file_put_contents(self::$dir . '/expect.json', json_encode(['token' => self::TOKEN, 'channel' => self::CHANNEL]));

        // Mattermost answers 201 only to the exact post, 400 to anything else;
        // a path starting /sNNN answers NNN, for a server that refuses. Under
        // /late, Packagist lists no version on its first read.
        file_put_contents(self::$dir . '/router.php', <<<'PHP'
<?php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && preg_match('#^/s(\d{3})/#', $path, $m)) {
    $expect = json_decode(file_get_contents(__DIR__ . '/expect.json'), true);
    $headers = array_change_key_case(getallheaders(), CASE_LOWER);
    $post = [
        'path' => $path,
        'authorization' => isset($headers['authorization']) ? $headers['authorization'] : '',
        'type' => isset($headers['content-type']) ? $headers['content-type'] : '',
        'body' => file_get_contents('php://input'),
    ];
    file_put_contents(__DIR__ . '/posts.log', json_encode($post) . "\n", FILE_APPEND);
    $body = json_decode($post['body'], true);
    $exact = preg_match('#/api/v4/posts$#', $path)
        && $post['authorization'] === 'Bearer ' . $expect['token']
        && $post['type'] === 'application/json'
        && is_array($body) && array_keys($body) === ['channel_id', 'message']
        && $body['channel_id'] === $expect['channel'] && is_string($body['message']);
    http_response_code($m[1] === '201' ? ($exact ? 201 : 400) : (int) $m[1]);
    header('Content-Type: application/json');
    echo '{"id": "post"}';
    return true;
}
if (preg_match('#^(/late)?/p2/langsys/langsys-php\.json$#', $path, $m)) {
    header('Content-Type: application/json');
    if (!empty($m[1])) {
        $reads = (int) @file_get_contents(__DIR__ . '/late.count') + 1;
        file_put_contents(__DIR__ . '/late.count', (string) $reads);
        if ($reads < 2) {
            echo '{"packages": {"langsys/langsys-php": []}}';
            return true;
        }
    }
    readfile(__DIR__ . '/packagist.json');
    return true;
}
http_response_code(404);
return true;
PHP
        );

        self::$port = self::freePort();
        do {
            self::$closedPort = self::freePort();
        } while (self::$closedPort === self::$port);
        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, self::$dir . '/router.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        for ($i = 0; $i < 100; $i++) {
            $probe = @fsockopen('127.0.0.1', self::$port, $errno, $error, 0.1);
            if ($probe) {
                fclose($probe);
                break;
            }
            usleep(50000);
        }

        self::$silent = stream_socket_server('tcp://127.0.0.1:0');
        self::$silentAddress = stream_socket_get_name(self::$silent, false);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
        if (self::$silent) {
            fclose(self::$silent);
            self::$silent = null;
        }
        if (self::$dir && is_dir(self::$dir)) {
            exec('rm -rf ' . escapeshellarg(self::$dir));
        }
    }

    protected function setUp(): void
    {
        if (self::toolsArePresent()) {
            foreach (['posts.log', 'calls.log', 'gh.log', 'late.count'] as $log) {
                @unlink(self::$dir . '/' . $log);
            }
            exec('rm -rf ' . escapeshellarg(self::$dir . '/tmp'));
            mkdir(self::$dir . '/tmp');

            return;
        }

        $missing = 'The release announcement needs bash, jq and curl on a Unix system';
        if (getenv('CI') === 'true') {
            $this->fail($missing . ', and CI must run these tests.');
        }
        $this->markTestSkipped($missing . '.');
    }

    public function testATagPackagistListsIsAnnouncedOnceAsTheBot(): void
    {
        $run = $this->run_($this->release('v2.3.1', 'Short notes.'));

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertStringContainsString('Announced langsys/langsys-php v2.3.1 in Langsys Logs', $run['output']);
        $this->assertStringNotContainsString('::warning::', $run['output']);
        $this->assertSame(['api repos/langsys/langsys-php/releases/tags/v2.3.1'], $run['gh']);
        $this->assertCount(1, $run['posts']);
        $this->assertSame('/s201/' . self::SECRET . '/api/v4/posts', $run['posts'][0]['path']);
        $this->assertSame('Bearer ' . self::TOKEN, $run['posts'][0]['authorization']);
        $this->assertSame('application/json', $run['posts'][0]['type']);
        $this->assertSame(
            ['channel_id' => self::CHANNEL, 'message' => "##### langsys/langsys-php - :rocket: Release v2.3.1 successful\n"
                . "`Version` 2.3.1\n"
                . "`Registry` [Packagist](https://packagist.org/packages/langsys/langsys-php#v2.3.1)\n"
                . "`Release notes` [GitHub](https://github.com/langsys/langsys-php/releases/tag/v2.3.1)\n"
                . "\n"
                . "**Changes:**\n"
                . 'Short notes.'],
            json_decode($run['posts'][0]['body'], true)
        );
        $this->assertStringNotContainsStringIgnoringCase(self::SECRET, $run['output']);
        $this->assertContains('curl post', $run['calls'], 'The post went around the recorder.');
        $this->assertSame([], preg_grep('/secret/', $run['calls']), 'A program the script ran was handed a secret.');
    }

    /**
     * A real run is the default: a caller that sets no DRY_RUN posts.
     */
    public function testARunWithoutDryRunPosts(): void
    {
        $run = $this->run_($this->release('v2.3.1', 'Notes.'), ['DRY_RUN' => null]);

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertStringNotContainsString('::warning::', $run['output']);
        $this->assertCount(1, $run['posts']);
    }

    /**
     * The script polls: a version Packagist lists only on a later read is
     * announced once it does.
     */
    public function testAVersionPackagistListsOnALaterReadIsAnnounced(): void
    {
        $run = $this->run_($this->release('v2.3.1', 'Notes.'), [
            'PACKAGIST_REPO' => 'http://127.0.0.1:' . self::$port . '/late',
            'PACKAGIST_WAIT' => '10',
            'PACKAGIST_POLL' => '1',
        ]);

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertStringContainsString('Packagist lists langsys/langsys-php v2.3.1', $run['output']);
        $this->assertSame('2', file_get_contents(self::$dir . '/late.count'));
        $this->assertCount(1, $run['posts']);
    }

    /**
     * A Mattermost that accepts the connection and never answers ends the
     * post at its timeout, with a warning.
     */
    public function testAMattermostThatNeverAnswersEndsThePostAtItsTimeout(): void
    {
        $port = substr(self::$silentAddress, strrpos(self::$silentAddress, ':') + 1);
        $start = microtime(true);
        $run = $this->run_($this->release('v2.3.1', 'Notes.'), [
            'MATTERMOST_BASE_URL' => 'http://' . strtolower(self::SECRET) . '.localhost:' . $port . '/s201/' . self::SECRET . '/api/v4',
            'MATTERMOST_TIMEOUT' => '1',
        ]);

        $this->assertLessThan(10.0, microtime(true) - $start);
        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertStringContainsString('::warning::langsys/langsys-php v2.3.1 could not be posted to Langsys Logs', $run['output']);
        $this->assertStringNotContainsStringIgnoringCase(self::SECRET, $run['output']);
    }

    /**
     * A real run that lacks a secret says so at once, before waiting for
     * Packagist.
     */
    public function testARealRunWithoutASecretWarnsBeforeWaiting(): void
    {
        $start = microtime(true);
        $run = $this->run_($this->release('v9.9.9', 'Notes.'), [
            'MATTERMOST_BOT_TOKEN' => '',
            'PACKAGIST_WAIT' => '20',
            'PACKAGIST_POLL' => '1',
        ]);

        $this->assertLessThan(5.0, microtime(true) - $start);
        $this->assertStringContainsString('::warning::The Mattermost bot secrets MATTERMOST_BOT_TOKEN are not set', $run['output']);
        $this->assertSame([], $run['posts']);
    }

    /**
     * A failed release run is reported once, with its run's page and the job
     * that failed, whatever HEAD's markers say, [skip notification] included.
     * The version appears once the run has one.
     *
     * @dataProvider failureProvider
     */
    public function testAFailedReleaseRunIsReportedOnce(?string $version, string $head, string $job, string $message): void
    {
        $run = $this->run_('fail', $this->failure($version, $head, $job));

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertStringNotContainsString('::warning::', $run['output']);
        $this->assertStringContainsString('Reported the failed release of langsys/langsys-php in Langsys Logs', $run['output']);
        $this->assertCount(1, $run['posts'], $run['output']);
        $this->assertSame(['channel_id' => self::CHANNEL, 'message' => $message], json_decode($run['posts'][0]['body'], true));
        $this->assertCount(1, preg_grep('#^api repos/langsys/langsys-php/actions/runs/4242/attempts/2/jobs #', $run['gh']), implode("\n", $run['gh']));
        $this->assertStringNotContainsStringIgnoringCase(self::SECRET, $run['output']);
        $this->assertContains('curl post', $run['calls'], 'The post went around the recorder.');
        $this->assertSame([], preg_grep('/secret/', $run['calls']), 'A program the script ran was handed a secret.');
    }

    public function failureProvider(): array
    {
        $run = '`Run` [4242](https://github.com/langsys/langsys-php/actions/runs/4242)';

        return [
            'failing at its tests, before it has a version' => [
                null, "Merge pull request #7\n\nThe description.\n\n[bump:minor]", 'CI / PHP 8.3 (ubuntu-latest)',
                "##### langsys/langsys-php - :rotating_light: Release failed\n`Failed at` CI / PHP 8.3 (ubuntu-latest)\n$run",
            ],
            'failing at its publish, with [skip notification] on HEAD' => [
                '2.4.0', "Merge pull request #8\n\n[bump:minor] [skip notification]", 'Release',
                "##### langsys/langsys-php - :rotating_light: Release v2.4.0 failed\n`Version` 2.4.0\n`Failed at` Release\n$run",
            ],
            'with [bump:none] beside a [version:X.Y.Z], which releases' => [
                '3.0.0', "Merge pull request #9\n\n[version:3.0.0] [bump:none]", 'Release',
                "##### langsys/langsys-php - :rotating_light: Release v3.0.0 failed\n`Version` 3.0.0\n`Failed at` Release\n$run",
            ],
        ];
    }

    /**
     * A merge carrying [bump:none] on a line of its pull request's
     * description releases nothing, so its failing run reports nothing, and
     * reads nothing of the run.
     */
    public function testAFailedRunOfAMergeThatReleasesNothingIsNotReported(): void
    {
        list($head, $pulls) = $this->merged('Wait for the others', "Waiting for the others.\n\n[bump:none]", 10);
        $run = $this->run_('fail', $this->failure(null, $head, 'CI / Syntax check', $pulls));

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertStringContainsString('HEAD carries [bump:none]', $run['output']);
        $this->assertSame([], $run['posts']);
        $this->assertSame(['pulls of HEAD'], $this->lookups($run));
    }

    /**
     * HEAD's markers are read as the release reads them, through the pull
     * request that merged it: a [bump:none] that GitHub's wrap leaves alone
     * on a line of the merge commit, out of a sentence of the description,
     * is no marker, so the failure is reported. The control: read from the
     * body, as for a commit no pull request merged, it silences the notice.
     */
    public function testAMarkerTheWrapLeavesAloneOnALineDoesNotSilenceTheNotice(): void
    {
        list($head, $pulls) = $this->merged('Explain the markers', "The description.\n\n" . $this->sentenceTheWrapSplits('[bump:none]'), 13);
        $this->assertContains('[bump:none]', explode("\n", $head));

        $run = $this->run_('fail', $this->failure('2.4.0', $head, 'Release', $pulls));
        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertCount(1, $run['posts'], $run['output']);
        $this->assertStringStartsWith('##### langsys/langsys-php - :rotating_light: Release v2.4.0 failed', json_decode($run['posts'][0]['body'], true)['message']);
        $this->assertSame('pulls of HEAD', $this->lookups($run)[0] ?? null);

        $control = $this->run_('fail', $this->failure('2.4.0', $head, 'Release'));
        $this->assertStringContainsString('HEAD carries [bump:none]', $control['output']);
        $this->assertSame([], $control['posts']);
    }

    /**
     * Where the release fails reading HEAD, the notice still goes out on
     * what the merge commit holds: a lookup GitHub does not answer, or a
     * description edited after the merge, is read as HEAD's body.
     *
     * @dataProvider unreadPullRequestProvider
     */
    public function testWhereThePullRequestCannotBeReadTheNoticeReadsTheBody(string $body, $pulls, bool $reported): void
    {
        $run = $this->run_('fail', $this->failure('2.4.0', "Add a feature (#14)\n\n" . $body, 'Release', $pulls));

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertStringNotContainsString('::warning::', $run['output']);
        $this->assertCount($reported ? 1 : 0, $run['posts'], $run['output']);
        $this->assertSame('pulls of HEAD', $this->lookups($run)[0] ?? null);
    }

    public function unreadPullRequestProvider(): array
    {
        return [
            'a lookup that fails, on a body that releases' => ["The feature.\n\n[bump:minor]", 'fail', true],
            'a lookup that fails, on a body carrying [bump:none]' => ["The feature.\n\n[bump:none]", 'fail', false],
            'a description given a [bump:none] after the merge' => [
                "The feature.\n\n[bump:minor]", [$this->pull(14, "The feature.\n\n[bump:minor]\n[bump:none]")], true,
            ],
            'a description whose [bump:none] was taken out after the merge' => [
                "The feature.\n\n[bump:none]", [$this->pull(14, 'The feature.')], false,
            ],
        ];
    }

    /**
     * A notice whose failed job cannot be read still goes out.
     */
    public function testAFailedRunWhoseJobsCannotBeReadIsStillReported(): void
    {
        $env = ['FAKE_JOBS' => ''] + $this->failure('2.4.0', 'Merge pull request #11', 'Release');
        $run = $this->run_('fail', $env);

        $this->assertCount(1, $run['posts'], $run['output']);
        $this->assertSame(
            "##### langsys/langsys-php - :rotating_light: Release v2.4.0 failed\n`Version` 2.4.0\n`Failed at` the release run\n"
            . '`Run` [4242](https://github.com/langsys/langsys-php/actions/runs/4242)',
            json_decode($run['posts'][0]['body'], true)['message']
        );
    }

    /**
     * Every post ends its facts with the seconds since its run started, read
     * from the run: a success, above its notes or, with none, at the end;
     * and a failure. A clock behind the run's start gives no negative time.
     */
    public function testThePostGivesTheSecondsSinceTheRunStarted(): void
    {
        $started = function (int $ago): array {
            return ['GITHUB_RUN_ID' => '4242', 'FAKE_RUN_STARTED' => gmdate('Y-m-d\TH:i:s\Z', time() - $ago)];
        };
        $read = 'api repos/langsys/langsys-php/actions/runs/4242 --jq .run_started_at';

        $start = microtime(true);
        $run = $this->run_($this->release('v2.3.1', 'Notes.'), $started(125));
        $seconds = $this->duration($run, 125, $start);
        $this->assertSame($this->announcement('v2.3.1', 'Notes.', $seconds), json_decode($run['posts'][0]['body'], true)['message']);
        $this->assertContains($read, $run['gh']);

        $start = microtime(true);
        $run = $this->run_('404', ['TAG' => 'v2.3.1'] + $started(125));
        $seconds = $this->duration($run, 125, $start);
        $this->assertSame($this->announcement('v2.3.1', '', $seconds), json_decode($run['posts'][0]['body'], true)['message']);
        $this->assertStringEndsWith("\n`Duration` {$seconds}s", json_decode($run['posts'][0]['body'], true)['message']);

        $start = microtime(true);
        $run = $this->run_('fail', $started(3725) + $this->failure('2.4.0', 'Merge pull request #12', 'Release'));
        $seconds = $this->duration($run, 3725, $start);
        $this->assertSame(
            "##### langsys/langsys-php - :rotating_light: Release v2.4.0 failed\n`Version` 2.4.0\n`Failed at` Release\n"
            . "`Run` [4242](https://github.com/langsys/langsys-php/actions/runs/4242)\n`Duration` {$seconds}s",
            json_decode($run['posts'][0]['body'], true)['message']
        );

        $run = $this->run_($this->release('v2.3.1', 'Notes.'), $started(-100));
        $this->assertSame(0, $this->duration($run, 0, microtime(true)));
    }

    /**
     * A run whose start cannot be read, and one outside GitHub, with no run
     * to read, post without the Duration line.
     *
     * @dataProvider unreadStartProvider
     */
    public function testARunWhoseStartIsNotReadPostsWithoutTheDuration(array $env, bool $asked): void
    {
        $run = $this->run_($this->release('v2.3.1', 'Notes.'), $env);

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertStringNotContainsString('::warning::', $run['output']);
        $this->assertCount(1, $run['posts'], $run['output']);
        $this->assertSame($this->announcement('v2.3.1', 'Notes.'), json_decode($run['posts'][0]['body'], true)['message']);
        $this->assertSame($asked, (bool) preg_grep('#/actions/runs/#', $run['gh']));
    }

    public function unreadStartProvider(): array
    {
        return [
            'GitHub does not answer' => [['GITHUB_RUN_ID' => '4242'], true],
            'GitHub answers what is not a time' => [['GITHUB_RUN_ID' => '4242', 'FAKE_RUN_STARTED' => 'null'], true],
            'outside GitHub, with no run' => [['FAKE_RUN_STARTED' => '2026-12-11T17:20:53Z'], false],
            'a run id that is not a number' => [['GITHUB_RUN_ID' => '42/../1', 'FAKE_RUN_STARTED' => '2026-12-11T17:20:53Z'], false],
        ];
    }

    /**
     * The failure notice is handled as an announcement is: a problem is a
     * warning that names no host and no token, and a dry run only prints.
     */
    public function testAFailureNoticeNeverFailsAndADryRunOnlyPrints(): void
    {
        $refused = $this->run_('fail', ['STATUS' => 500] + $this->failure('2.4.0', 'Merge pull request #12', 'Release'));
        $this->assertSame(0, $refused['exit'], $refused['output']);
        $this->assertStringContainsString('::warning::The failed release of langsys/langsys-php could not be reported in Langsys Logs', $refused['output']);
        $this->assertStringNotContainsStringIgnoringCase(self::SECRET, $refused['output']);

        $unset = $this->run_('fail', ['MATTERMOST_BOT_TOKEN' => ''] + $this->failure('2.4.0', 'Merge pull request #12', 'Release'));
        $this->assertSame(0, $unset['exit'], $unset['output']);
        $this->assertStringContainsString('::warning::The Mattermost bot secrets MATTERMOST_BOT_TOKEN are not set, so the failed release was not reported in Langsys Logs', $unset['output']);
        $this->assertSame([], $unset['posts']);

        $dry = $this->run_('fail', ['DRY_RUN' => 'true'] + $this->failure('2.4.0', 'Merge pull request #12', 'Release'));
        $this->assertSame(0, $dry['exit'], $dry['output']);
        $this->assertSame([], $dry['posts']);
        $this->assertSame('<MATTERMOST_BOT_CHANNEL_ID>', $this->printedPayload($dry['output'])['channel_id'] ?? null, $dry['output']);
    }

    /**
     * Pushing a tag publishes it on Packagist whether or not it has a GitHub
     * release: one without reads as a release with empty notes.
     */
    public function testATagWithNoReleaseIsAnnouncedWithoutNotes(): void
    {
        $run = $this->run_('404', ['TAG' => 'v2.3.1']);

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertCount(1, $run['posts'], $run['output']);
        $this->assertSame(self::HEADER . "\n" . self::FACTS, json_decode($run['posts'][0]['body'], true)['message']);
    }

    public function testAServerAddressEndingInASlashPostsToTheSameEndpoint(): void
    {
        $base = 'http://' . strtolower(self::SECRET) . '.localhost:' . self::$port . '/s201/' . self::SECRET . '/api/v4/';
        $run = $this->run_($this->release('v2.3.1', 'Notes.'), ['MATTERMOST_BASE_URL' => $base]);

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertStringNotContainsString('::warning::', $run['output']);
        $this->assertSame(['/s201/' . self::SECRET . '/api/v4/posts'], array_column($run['posts'], 'path'));
    }

    /**
     * The notes come last, under a blank line and the Changes line.
     *
     * @dataProvider notesProvider
     */
    public function testTheNotesAsAnnounced(string $body, ?string $notes): void
    {
        $this->assertSame(
            self::HEADER . "\n" . self::FACTS . ($notes === null ? '' : "\n\n**Changes:**\n" . $notes),
            $this->dryRunMessage($this->release('v2.3.1', $body))
        );
    }

    public function notesProvider(): array
    {
        $zw = "\u{200B}";
        $fence = "Intro\n```php\n";

        return [
            'none leave the post ending at its last fact' => ['', null],
            'only blank lines and carriage returns leave the post ending at its last fact' => ["\r\n\n  \r\n", null],
            'carriage returns and trailing blank lines go' => ["One\r\nTwo\r\n\r\n", "One\nTwo"],
            'exactly 3,000 code points stay whole' => [str_repeat('é', 3000), str_repeat('é', 3000)],
            'more are cut at 3,000 code points, not bytes' => [str_repeat('é', 3001), str_repeat('é', 3000) . '…'],
            'a cut inside a code block adds nothing after the ellipsis' => [$fence . str_repeat('x', 3100), $fence . str_repeat('x', 3000 - strlen($fence)) . '…'],
            'every @all, @channel and @here notifies no one, in any case and inside a word' => [
                'Ping @channel, @Here and @ALL: also @allison and me@here.com.',
                "Ping @{$zw}channel, @{$zw}Here and @{$zw}ALL: also @{$zw}allison and me@{$zw}here.com.",
            ],
            'other @ words stay as written' => ['Needs @babel/core and @alice.', 'Needs @babel/core and @alice.'],
            'a mention written with character references notifies no one' => [
                'Ping &#64;channel, &#x040;here, &commat;all and @&#99;hannel; &#00064;ALL, &#X40;&#x48;ere, @&#67;hannel, @a&#x4c;&#108;ison and &#0000000064;here.',
                "Ping &#64;{$zw}channel, &#x040;{$zw}here, &commat;{$zw}all and @{$zw}&#99;hannel; &#00064;{$zw}ALL, &#X40;{$zw}&#x48;ere, @{$zw}&#67;hannel, @{$zw}a&#x4c;&#108;ison and &#0000000064;{$zw}here.",
            ],
            'other @ words, and a reference with no semicolon, stay as written' => ['Needs &#64;babel/core, &#x40;alice and &#64channel.', 'Needs &#64;babel/core, &#x40;alice and &#64channel.'],
            'a mention the cut ends on still notifies no one' => [str_repeat('a', 2996) . '@allison more', str_repeat('a', 2996) . "@{$zw}all…"],
            'a line that reads as a workflow command is text' => ['::error::not a command', '::error::not a command'],
        ];
    }

    /**
     * However the cut leaves a code block or a list, both of Mattermost's
     * renderers show the links above the notes as links: CommonMark, as its
     * mobile apps read a post, and its fork of marked, as the web and desktop
     * apps do (tests/Release/marked). Nothing follows the ellipsis.
     *
     * @dataProvider cutNotesProvider
     */
    public function testACutLeavesTheLinksAsLinks(string $body): void
    {
        $this->needRenderers();
        $message = $this->dryRunMessage($this->release('v2.3.1', $body));

        $this->assertStringEndsWith('…', $message);
        $renderings = [
            'CommonMark' => (string) (new \League\CommonMark\CommonMarkConverter())->convert($message),
            'marked' => $this->renderWithMarked($message),
        ];
        foreach ($renderings as $renderer => $html) {
            $this->assertStringContainsString('<a href="https://packagist.org/packages/langsys/langsys-php#v2.3.1">Packagist</a>', $html, $renderer);
            $this->assertStringContainsString('<a href="https://github.com/langsys/langsys-php/releases/tag/v2.3.1">GitHub</a>', $html, $renderer);
        }
    }

    public function cutNotesProvider(): array
    {
        return [
            'inside a fenced code block' => ["Intro\n```php\n" . str_repeat("echo 1;\n", 500)],
            'inside one under a list item' => ["- Item:\n\n  ```php\n" . str_repeat("  echo 1;\n", 400)],
            'inside one on a list item\'s marker line' => ["- ```bash\n" . str_repeat("  echo 1\n", 400)],
            'inside a list item\'s paragraph' => ["- Item\n  " . str_repeat('word ', 700)],
        ];
    }

    /**
     * The control: below notes cut inside a fenced code block at the margin,
     * or just after its closing fence, the links would sit in the block the
     * cut leaves open, as CommonMark reads the post. A fence or paragraph in a
     * list item makes no control: the links at the margin end the item.
     * Mattermost's marked fork shows a block left open at the end of a post as
     * plain text, so only CommonMark can show it.
     *
     * @dataProvider controlProvider
     */
    public function testLinksBelowCutNotesWouldBeCode(string $body, string $end): void
    {
        $this->needRenderers();
        $message = $this->dryRunMessage($this->release('v2.3.1', $body));
        $above = self::HEADER . "\n" . self::FACTS . "\n\n**Changes:**\n";
        $this->assertStringStartsWith($above, $message);
        $this->assertStringEndsWith($end, $message);
        $below = self::HEADER . "\n\n**Changes:**\n" . substr($message, strlen($above)) . "\n\n" . self::FACTS;

        $this->assertStringNotContainsString('<a href=', (string) (new \League\CommonMark\CommonMarkConverter())->convert($below));
    }

    public function controlProvider(): array
    {
        return [
            'inside a fenced code block at the margin' => ["Intro\n```php\n" . str_repeat("echo 1;\n", 500), "echo 1;\nech…"],
            // 13 + 373 * 8 + 3 = 3,000 characters end on the closing fence.
            'just after its closing fence' => ["Intro\n```php\n" . str_repeat("echo 1;\n", 373) . "```\nAfter the block " . str_repeat('word ', 100), "\n```…"],
        ];
    }

    /**
     * Every version is a plain X.Y.Z, released from main (REL-2), so the
     * header never marks one, whatever the tag or GitHub's flag says.
     */
    public function testTheHeaderNamesOnlyThePackageAndTheVersion(): void
    {
        $message = $this->dryRunMessage($this->release('v2.4.0-beta1', 'Notes.', true));

        $this->assertStringStartsWith("##### langsys/langsys-php - :rocket: Release v2.4.0-beta1 successful\n`Version` 2.4.0-beta1\n", $message);
    }

    /**
     * The version is out when a real run starts, so nothing in it fails: what
     * would cost the post is a warning naming no host and no token.
     *
     * @dataProvider realRunProblemProvider
     */
    public function testAProblemInARealRunIsAWarning($release, array $env, string $warning, int $postsSent): void
    {
        $run = $this->run_($release, $env);

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertStringContainsString('::warning::' . $warning, $run['output']);
        $this->assertDoesNotMatchRegularExpression('/^::error::/m', $run['output']);
        $this->assertStringNotContainsStringIgnoringCase(self::SECRET, $run['output']);
        $this->assertCount($postsSent, $run['posts']);
    }

    public function realRunProblemProvider(): array
    {
        $release = $this->release('v2.3.1', 'Notes.');
        $secrets = 'The Mattermost bot secrets %s are not set, so the version was not announced';
        $notPosted = 'langsys/langsys-php v2.3.1 could not be posted to Langsys Logs';

        return [
            'Mattermost answers 500' => [$release, ['STATUS' => 500], $notPosted, 1],
            'nothing listens at Mattermost' => [$release, ['STATUS' => 'closed'], $notPosted, 0],
            'the server is not set' => [$release, ['MATTERMOST_BASE_URL' => ''], sprintf($secrets, 'MATTERMOST_BASE_URL'), 0],
            'the token is not set' => [$release, ['MATTERMOST_BOT_TOKEN' => ''], sprintf($secrets, 'MATTERMOST_BOT_TOKEN'), 0],
            'the channel is not set' => [$release, ['MATTERMOST_BOT_CHANNEL_ID' => ''], sprintf($secrets, 'MATTERMOST_BOT_CHANNEL_ID'), 0],
            'no secret is set, though a dry run would be told they are' => [
                $release,
                ['MATTERMOST_BASE_URL' => '', 'MATTERMOST_BOT_TOKEN' => '', 'MATTERMOST_BOT_CHANNEL_ID' => ''],
                sprintf($secrets, 'MATTERMOST_BASE_URL, MATTERMOST_BOT_TOKEN, MATTERMOST_BOT_CHANNEL_ID'),
                0,
            ],
            'Packagist never lists the version' => [
                $this->release('v9.9.9', 'Notes.'),
                ['PACKAGIST_WAIT' => '2', 'PACKAGIST_POLL' => '1'],
                'Packagist does not list langsys/langsys-php v9.9.9 yet, so the version was not announced',
                0,
            ],
            'the release cannot be read' => ['fail', ['TAG' => 'v2.3.1'], 'The release of v2.3.1 could not be read, so the version was not announced', 0],
            'no tag is given' => [$release, ['TAG' => ''], 'No tag was given, so the version was not announced', 0],
            'a tag that is not a version\'s, such as one with a line break' => [$release, ['TAG' => "v1\n::error::x"], 'The tag given is not a version tag, so the version was not announced', 0],
            'no package is given' => [$release, ['PACKAGE' => null], 'PACKAGE is not set, so the version was not announced', 0],
            'no repository is given' => [$release, ['GITHUB_REPOSITORY' => null], 'GITHUB_REPOSITORY is not set, so the version was not announced', 0],
        ];
    }

    /**
     * A release waits up to ten minutes for Packagist, each read ending at 20
     * seconds and never retried. The tests shorten both, since a run that
     * waited out the real window would take ten minutes, so the defaults are
     * read from the script.
     */
    public function testPackagistIsAwaitedForTenMinutesInTwentySecondReads(): void
    {
        $script = $this->script();

        $this->assertSame(1, preg_match_all('/\$\{PACKAGIST_WAIT:-(\d+)\}/', $script, $wait));
        $this->assertSame('600', $wait[1][0]);
        $this->assertSame(1, preg_match_all('/curl [^\n]*\$\{PACKAGIST_REPO:-/', $script));
        $this->assertSame(1, preg_match('/curl -fsS --max-time "\$\{PACKAGIST_TIMEOUT:-(\d+)\}" --retry 0 "\$\{PACKAGIST_REPO:-/', $script, $read));
        $this->assertSame('20', $read[1]);
    }

    /**
     * A Packagist that accepts the connection and never answers ends each
     * read at its own timeout, never retried, so the wait ends on time.
     */
    public function testAPackagistThatNeverAnswersEndsEachReadAtItsOwnTimeout(): void
    {
        $start = microtime(true);
        $run = $this->run_($this->release('v2.3.1', 'Notes.'), [
            'PACKAGIST_REPO' => 'SILENT',
            'PACKAGIST_TIMEOUT' => '1',
            'PACKAGIST_WAIT' => '2',
            'PACKAGIST_POLL' => '1',
        ]);

        $this->assertLessThan(5.0, microtime(true) - $start);
        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertStringContainsString('::warning::Packagist does not list langsys/langsys-php v2.3.1 yet, so the version was not announced', $run['output']);
        $this->assertSame([], $run['posts']);
    }

    /**
     * A real run reads the secrets' values and never what a dry run is told.
     */
    public function testARealRunReadsTheSecretsNotWhetherTheyAreSaidToBeSet(): void
    {
        $run = $this->run_($this->release('v2.3.1', 'Notes.'), [
            'HAS_MATTERMOST_BASE_URL' => 'false',
            'HAS_MATTERMOST_BOT_TOKEN' => 'false',
            'HAS_MATTERMOST_BOT_CHANNEL_ID' => 'false',
        ]);

        $this->assertStringNotContainsString('::warning::', $run['output']);
        $this->assertCount(1, $run['posts']);
    }

    /**
     * A dry run is CI's check that the step works, so a problem that would
     * cost the post fails it.
     *
     * @dataProvider dryRunFailureProvider
     */
    public function testADryRunFailsWhereARealRunWouldLoseThePost(string $release, array $env, string $error): void
    {
        $run = $this->run_($release, ['DRY_RUN' => 'true'] + $env);

        $this->assertSame(1, $run['exit'], $run['output']);
        $this->assertStringContainsString('::error::' . $error, $run['output']);
        $this->assertDoesNotMatchRegularExpression('/^::error::x/m', $run['output']);
    }

    public function dryRunFailureProvider(): array
    {
        return [
            'the tag\'s release cannot be read' => ['fail', ['TAG' => 'v2.3.1'], 'The release of v2.3.1 could not be read'],
            'the latest release cannot be read' => ['fail', ['TAG' => ''], 'The latest release could not be read'],
            'a tag that is not a version\'s, such as one with a line break' => ['fail', ['TAG' => "v1\n::error::x"], 'The tag given is not a version tag'],
        ];
    }

    /**
     * What a dry run cannot do itself, it reports, and prints the payload.
     * It is told only whether each secret is set, never a value.
     *
     * @dataProvider dryRunReportProvider
     */
    public function testADryRunReportsWhatARealRunWouldDo(array $env, string $tag, string $report): void
    {
        $run = $this->run_($this->release($tag, 'Notes.'), ['DRY_RUN' => 'true'] + $env);

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertStringContainsString($report, $run['output']);
        $this->assertNotNull($this->printedPayload($run['output']));
        $this->assertSame([], $run['posts']);
        $this->assertStringNotContainsStringIgnoringCase(self::SECRET, $run['output']);
    }

    public function dryRunReportProvider(): array
    {
        $none = ['MATTERMOST_BASE_URL' => '', 'MATTERMOST_BOT_TOKEN' => '', 'MATTERMOST_BOT_CHANNEL_ID' => ''];

        return [
            'the secrets are set, and no value is needed' => [$none, 'v2.3.1', 'Dry run: the Mattermost bot secrets are set.'],
            'two secrets are not set, though their values are' => [
                ['HAS_MATTERMOST_BOT_TOKEN' => 'false', 'HAS_MATTERMOST_BOT_CHANNEL_ID' => ''],
                'v2.3.1',
                '::warning::Dry run: the Mattermost bot secrets MATTERMOST_BOT_TOKEN, MATTERMOST_BOT_CHANNEL_ID are not set.',
            ],
            'Packagist does not list the version' => [[], 'v9.9.9', '::warning::Packagist does not list langsys/langsys-php v9.9.9; a real run would not announce it'],
        ];
    }

    /**
     * With no tag, as in CI, a dry run announces the latest release, read
     * by its tag as a real run reads a release.
     */
    public function testADryRunWithNoTagAnnouncesTheLatestRelease(): void
    {
        $run = $this->run_($this->release('v2.4.0', 'Notes of 2.4.0.'), ['DRY_RUN' => 'true', 'TAG' => '']);

        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertSame(['api repos/langsys/langsys-php/releases/latest', 'api repos/langsys/langsys-php/releases/tags/v2.4.0'], $run['gh']);
        $this->assertStringContainsString('Packagist lists langsys/langsys-php v2.4.0', $run['output']);
        $this->assertStringNotContainsString('::warning::', $run['output']);
        $this->assertSame($this->announcement('v2.4.0', 'Notes of 2.4.0.'), $this->printedPayload($run['output'])['message']);
    }

    /**
     * The dry run prints the payload with workflow commands stopped, under a
     * token no release can know in advance, and the channel as its secret's
     * name: a run outside GitHub masks nothing.
     */
    public function testADryRunPrintsThePayloadWithWorkflowCommandsStopped(): void
    {
        $tokens = [];
        foreach ([1, 2] as $run) {
            $output = $this->run_($this->release('v2.3.1', '::error::not a command'), ['DRY_RUN' => 'true'])['output'];
            $this->assertMatchesRegularExpression('/^::stop-commands::([0-9a-f]{32})\n\{.*\n\}\n::\1::\n\z/ms', strstr($output, '::stop-commands::'));
            $this->assertStringNotContainsString('::error::', strstr($output, '::stop-commands::', true));
            $this->assertSame('<MATTERMOST_BOT_CHANNEL_ID>', $this->printedPayload($output)['channel_id']);
            preg_match('/::stop-commands::([0-9a-f]{32})/', $output, $m);
            $tokens[] = $m[1];
        }

        $this->assertNotSame($tokens[0], $tokens[1]);
    }

    /**
     * Notes holding quotes, backticks, $(…), carriage returns and more than
     * 128 KiB of multi-byte text arrive intact, cut on a code point, in
     * seconds. Linux refuses one argument or one environment variable over
     * 128 KiB, so the notes go as neither: Linux would refuse them outright,
     * and anywhere the wrappers record what each jq and curl call was given.
     */
    public function testNotesBeyondWhatOneArgumentHoldsArriveIntact(): void
    {
        $kept = str_replace("\r", '', self::RISKY);
        $start = microtime(true);
        $run = $this->run_($this->release('v2.3.1', self::RISKY . str_repeat('é', 70000)));

        $this->assertLessThan(10.0, microtime(true) - $start);
        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertCount(1, $run['posts'], $run['output']);
        $this->assertSame(
            self::HEADER . "\n" . self::FACTS . "\n\n**Changes:**\n" . $kept . str_repeat('é', 3000 - strlen($kept)) . '…',
            json_decode($run['posts'][0]['body'], true)['message']
        );
        $this->assertFileDoesNotExist('/tmp/langsys-pwned');

        $sizes = preg_grep('/^\w+ \d+ \d+$/', $run['calls']);
        $this->assertNotEmpty($sizes);
        foreach ($sizes as $call) {
            list($tool, $longest, $environment) = explode(' ', $call);
            $this->assertLessThan(4096, (int) $longest, "$tool was given the notes as an argument.");
            $this->assertLessThan(65536, (int) $environment, "$tool was given the notes in its environment.");
        }
    }

    /**
     * The control: the same notes pasted into the JSON by hand break it.
     */
    public function testNotesPastedIntoJsonByHandBreakIt(): void
    {
        $this->assertNull(json_decode('{"message": "' . self::RISKY . str_repeat('é', 70000) . '"}', true));
    }

    /**
     * Every pass over the whole notes is linear: jq's regular expressions take
     * many seconds over 125,000 characters of carriage returns, and over long
     * runs of white space with text after them.
     *
     * @dataProvider longNotesProvider
     */
    public function testLongNotesAreReadQuickly(string $body): void
    {
        $start = microtime(true);
        $this->dryRunMessage($this->release('v2.3.1', $body));

        $this->assertLessThan(5.0, microtime(true) - $start);
    }

    public function longNotesProvider(): array
    {
        return [
            'carriage returns throughout' => [substr(str_repeat("- a change\r\n", 10417), 0, 125000)],
            'long runs of white space' => [str_repeat("  \r\n", 30000) . 'x'],
            'mentions throughout' => [str_repeat('@all ', 25000)],
        ];
    }

    /**
     * The workflow runs only by hand, with the version's tag, and only
     * prints.
     */
    public function testTheWorkflowRunsOnlyByHand(): void
    {
        $workflow = $this->workflow('announce-release.yml');

        $this->assertSame(['workflow_dispatch'], array_keys($workflow['on']));
        $this->assertSame('true', $workflow['on']['workflow_dispatch']['inputs']['tag']['required']);
        $this->assertSame(['dry-run'], array_keys($workflow['jobs']));
    }

    /**
     * The notes, and the commit messages and description they come from,
     * never pass through a workflow, where an expression would paste them
     * into a step's environment or its shell.
     */
    public function testNoExpressionHandsTheNotesToTheStep(): void
    {
        $files = array_map('basename', glob($this->root() . '/.github/workflows/*.yml'));
        $this->assertContains('release.yml', $files);
        foreach ($files as $file) {
            $text = $this->workflowText($file);
            $this->assertDoesNotMatchRegularExpression('/event\.release|\.body\b|head_commit|event\.commits|pull_request\.(title|body)/', $text, $file);
        }
    }

    /**
     * A manual run with a tag is a dry run, handed only whether each secret
     * is set, and may read its run's start. It fails when it fails, and its
     * time limit outlasts the wait for Packagist.
     */
    public function testAManualRunIsADryRunHandedNoSecret(): void
    {
        $job = $this->workflow('announce-release.yml')['jobs']['dry-run'];
        $step = $this->scriptStep($job);
        preg_match('/\$\{PACKAGIST_WAIT:-(\d+)\}/', $this->script(), $wait);

        $this->assertSame(['contents' => 'read', 'actions' => 'read'], $job['permissions'] ?? null);
        $this->assertArrayNotHasKey('if', $job);
        $this->assertArrayNotHasKey('if', $step);
        $this->assertArrayNotHasKey('continue-on-error', $job);
        $this->assertArrayNotHasKey('continue-on-error', $step);
        $this->assertIsNumeric($step['timeout-minutes'] ?? null);
        $this->assertGreaterThan((int) $wait[1], 60 * (int) $step['timeout-minutes']);
        $this->assertSameVariables($this->secretsSet() + [
            'GH_TOKEN' => '${{ github.token }}',
            'PACKAGE' => $this->packageName(),
            'TAG' => '${{ inputs.tag }}',
            'DRY_RUN' => 'true',
        ], $step['env']);
        $this->assertTheScriptReads(array_keys($step['env']));
    }

    /**
     * CI runs the dry run against the latest release on every pull request
     * and, called from the release run, on every merge, handed no secret, and
     * fails when it fails. It may read its run's start.
     */
    public function testCiRunsTheDryRunOnEveryMergeAndPullRequest(): void
    {
        $ci = $this->workflow('ci.yml');
        $job = $ci['jobs']['announce-dry-run'];
        $step = $this->scriptStep($job);
        $caller = $this->workflow('release.yml')['jobs']['ci'];

        $this->assertArrayHasKey('pull_request', $ci['on']);
        $this->assertArrayHasKey('workflow_call', $ci['on']);
        $this->assertSame('./.github/workflows/ci.yml', $caller['uses'] ?? null);
        $this->assertSame('inherit', $caller['secrets'] ?? null);
        $this->assertSame(['contents' => 'read', 'actions' => 'read'], $job['permissions'] ?? null);
        $this->assertArrayNotHasKey('if', $job);
        $this->assertArrayNotHasKey('continue-on-error', $job);
        $this->assertArrayNotHasKey('if', $step);
        $this->assertArrayNotHasKey('continue-on-error', $step);
        $this->assertIsNumeric($step['timeout-minutes'] ?? null);
        $this->assertSameVariables($this->secretsSet() + [
            'GH_TOKEN' => '${{ github.token }}',
            'PACKAGE' => $this->packageName(),
            'DRY_RUN' => 'true',
            'PACKAGIST_WAIT' => '0',
        ], $step['env']);
        $this->assertTheScriptReads(array_keys($step['env']));
    }

    /**
     * The release run announces the version it made, after the tag and the
     * release, only when they succeeded and HEAD's markers allow it. The
     * step never fails the release, and its time limit outlasts the wait for
     * Packagist. It is handed each secret under the name the script reads,
     * and may read its run's start.
     */
    public function testTheReleaseRunAnnouncesTheVersionItMade(): void
    {
        $job = $this->workflow('release.yml')['jobs']['release'];
        $step = $this->scriptStep($job);
        $runs = array_map(function ($step) {
            return $step['run'] ?? null;
        }, $job['steps']);
        preg_match('/\$\{PACKAGIST_WAIT:-(\d+)\}/', $this->script(), $wait);

        $this->assertSame('read', $job['permissions']['actions'] ?? null);
        $this->assertGreaterThan(array_search('bash .github/scripts/publish-release.sh', $runs, true), array_search('bash .github/scripts/announce-release.sh', $runs, true));
        $this->assertSame("steps.plan.outputs.release == 'true' && steps.plan.outputs.notify == 'true'", $step['if'] ?? null);
        $this->assertSame('true', $step['continue-on-error'] ?? null);
        $this->assertArrayNotHasKey('continue-on-error', $job);
        $this->assertArrayNotHasKey('timeout-minutes', $job);
        $this->assertGreaterThan((int) $wait[1], 60 * (int) ($step['timeout-minutes'] ?? 0));
        $this->assertSameVariables($this->secretsGiven() + [
            'GH_TOKEN' => '${{ github.token }}',
            'PACKAGE' => $this->packageName(),
            'TAG' => '${{ steps.plan.outputs.tag }}',
        ], $step['env']);
        $this->assertTheScriptReads(array_keys($step['env']));
    }

    /**
     * The failure notice runs only when a merge's run failed, never on a
     * pull request or a manual run, and never fails anything itself. It
     * reads which job failed and when the run started from the run, and the
     * pull request that merged HEAD, and is handed each secret under the
     * name the script reads.
     */
    public function testTheFailureNoticeRunsOnlyWhenAReleaseRunFailed(): void
    {
        $job = $this->workflow('release.yml')['jobs']['failure-notice'];
        $step = $this->scriptStep($job);

        $this->assertSame(['ci', 'release'], $job['needs']);
        $this->assertSame("failure() && github.event_name == 'push'", $job['if'] ?? null);
        // HEAD's markers are read from the checkout.
        $this->assertSame('actions/checkout@v4', $job['steps'][0]['uses'] ?? null);
        $this->assertSame(['contents' => 'read', 'pull-requests' => 'read', 'actions' => 'read'], $job['permissions'] ?? null);
        $this->assertArrayNotHasKey('if', $step);
        $this->assertSame('true', $step['continue-on-error'] ?? null);
        $this->assertIsNumeric($step['timeout-minutes'] ?? null);
        $this->assertSameVariables($this->secretsGiven() + [
            'GH_TOKEN' => '${{ github.token }}',
            'PACKAGE' => $this->packageName(),
            'NOTICE' => 'failure',
            'VERSION' => '${{ needs.release.outputs.version }}',
        ], $step['env']);
        $this->assertTheScriptReads(array_keys($step['env']));
    }

    // ------------------------------------------------------------------

    private static function toolsArePresent(): bool
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            return false;
        }
        foreach (['bash', 'jq', 'curl'] as $tool) {
            exec('command -v ' . $tool . ' 2>/dev/null', $out, $status);
            if ($status !== 0) {
                return false;
            }
        }

        return true;
    }

    /** A stand-in's line recording that a secret reached its environment. */
    private static function secretInEnvironment(string $tool): string
    {
        return '/usr/bin/env | /usr/bin/grep -qi ' . escapeshellarg(self::SECRET) . ' && echo "' . $tool . ' secret in its environment" >> "$CALLS_LOG"';
    }

    private static function freePort(): int
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = stream_socket_get_name($probe, false);
        fclose($probe);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    private function root(): string
    {
        return dirname(__DIR__, 2);
    }

    private function script(): string
    {
        return file_get_contents($this->root() . '/.github/scripts/announce-release.sh');
    }

    private function packageName(): string
    {
        return json_decode(file_get_contents($this->root() . '/composer.json'), true)['name'];
    }

    /** A release as GitHub's API gives it. */
    private function release(string $tag, string $body, bool $flagged = false): array
    {
        return [
            'tag_name' => $tag,
            'body' => $body,
            'prerelease' => $flagged,
            'html_url' => 'https://github.com/langsys/langsys-php/releases/tag/' . $tag,
        ];
    }

    /**
     * The post of $tag with $notes, as the Langsys API's deploy notice is
     * laid out, with a Duration line when $duration is given.
     */
    private function announcement(string $tag, string $notes = '', ?int $duration = null): string
    {
        $version = substr($tag, 1);

        return "##### langsys/langsys-php - :rocket: Release v$version successful\n"
            . "`Version` $version\n"
            . "`Registry` [Packagist](https://packagist.org/packages/langsys/langsys-php#$tag)\n"
            . "`Release notes` [GitHub](https://github.com/langsys/langsys-php/releases/tag/$tag)"
            . ($duration === null ? '' : "\n`Duration` {$duration}s")
            . ($notes === '' ? '' : "\n\n**Changes:**\n" . $notes);
    }

    /**
     * The Duration line's seconds in the run's one post, checked to lie
     * between $ago and $ago plus the time since $start.
     */
    private function duration(array $run, int $ago, float $start): int
    {
        $this->assertSame(0, $run['exit'], $run['output']);
        $this->assertCount(1, $run['posts'], $run['output']);
        $message = json_decode($run['posts'][0]['body'], true)['message'];
        $this->assertSame(1, preg_match('/\n`Duration` (\d+)s(\n|$)/', $message, $m), $message);
        $this->assertGreaterThanOrEqual($ago, (int) $m[1], $message);
        $this->assertLessThanOrEqual($ago + (int) ceil(microtime(true) - $start) + 1, (int) $m[1], $message);

        return (int) $m[1];
    }

    /** Pull request #$number, merged as HEAD, as GitHub lists it. */
    private function pull(int $number, string $description): array
    {
        return ['number' => $number, 'merge_commit_sha' => 'HEAD', 'merged_at' => '2026-12-11T17:20:50Z', 'body' => $description];
    }

    /**
     * A pull request merged as HEAD: the merge commit's message, and the
     * pull requests GitHub lists for it, another one among them.
     *
     * @return array{0: string, 1: array}
     */
    private function merged(string $title, string $description, int $number): array
    {
        return ["$title (#$number)\n\n" . $this->wrap($description), [
            ['number' => $number + 1, 'merge_commit_sha' => str_repeat('e', 40), 'merged_at' => null, 'body' => '[bump:none]'],
            $this->pull($number, $description),
        ]];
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

    /**
     * A sentence naming $marker that GitHub's wrap leaves alone on a line:
     * the words before it fill 70 columns, and a link longer than the rest
     * of the line follows it.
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

    /** What the run asked of GitHub, its lookup of HEAD's pull requests named so. */
    private function lookups(array $run): array
    {
        return array_map(function ($line) use ($run) {
            return $line === "api --paginate repos/langsys/langsys-php/commits/{$run['head']}/pulls?per_page=100" ? 'pulls of HEAD' : $line;
        }, $run['gh']);
    }

    /** What a real run is handed for each secret. */
    private function secretsGiven(): array
    {
        $given = [];
        foreach (['MATTERMOST_BASE_URL', 'MATTERMOST_BOT_TOKEN', 'MATTERMOST_BOT_CHANNEL_ID'] as $name) {
            $given[$name] = "\${{ secrets.$name }}";
        }

        return $given;
    }

    /**
     * What the failure notice is handed: the run's id and attempt, its jobs
     * as GitHub lists them with $failed failed, HEAD's message, and the pull
     * requests GitHub lists for HEAD: none, 'fail', or a list.
     *
     * @param array|string|null $pulls
     */
    private function failure(?string $version, string $head, string $failed, $pulls = null): array
    {
        $jobs = self::$dir . '/jobs.json';
        file_put_contents($jobs, json_encode(['total_count' => 3, 'jobs' => [
            ['name' => 'CI / Syntax check', 'conclusion' => 'success'],
            ['name' => $failed, 'conclusion' => 'failure'],
            ['name' => 'Failure notice', 'conclusion' => null],
        ]]));

        return [
            'NOTICE' => 'failure',
            'VERSION' => $version,
            'TAG' => null,
            'GITHUB_RUN_ID' => '4242',
            'GITHUB_RUN_ATTEMPT' => '2',
            'FAKE_JOBS' => $jobs,
            'HEAD' => $head,
            'PULLS' => $pulls,
        ];
    }

    /** What a dry run is handed for each secret. */
    private function secretsSet(): array
    {
        $set = [];
        foreach (['MATTERMOST_BASE_URL', 'MATTERMOST_BOT_TOKEN', 'MATTERMOST_BOT_CHANNEL_ID'] as $name) {
            $set['HAS_' . $name] = "\${{ secrets.$name != '' }}";
        }

        return $set;
    }

    /**
     * Run the script as the workflow does. $release is what the stand-in gh
     * serves: a release, '404' for a tag with none, or 'fail'. Mattermost
     * answers with STATUS (201 to the exact post unless given), or does not
     * listen for 'closed'. A variable given as null is not set. HEAD, when
     * given, is the message of the one commit of a repository the script
     * runs in, and PULLS the pull requests GitHub lists for it, each
     * merge_commit_sha 'HEAD' standing for its sha, or 'fail'.
     *
     * @param array|string $release
     * @return array{exit: int, output: string, posts: array, calls: string[], gh: string[], head: ?string}
     */
    private function run_($release, array $env = []): array
    {
        $file = self::$dir . '/release.json';
        @unlink($file);
        if (is_array($release)) {
            file_put_contents($file, json_encode($release));
        }

        $status = isset($env['STATUS']) ? $env['STATUS'] : 201;
        unset($env['STATUS']);
        $port = $status === 'closed' ? self::$closedPort : self::$port;
        if (isset($env['PACKAGIST_REPO']) && $env['PACKAGIST_REPO'] === 'SILENT') {
            $env['PACKAGIST_REPO'] = 'http://' . self::$silentAddress;
        }

        $env += [
            'PATH' => self::$dir . '/bin:' . getenv('PATH'),
            'HOME' => self::$dir,
            'GITHUB_REPOSITORY' => 'langsys/langsys-php',
            'PACKAGE' => 'langsys/langsys-php',
            'TAG' => is_array($release) ? $release['tag_name'] : 'v2.3.1',
            'FAKE_RELEASE' => is_array($release) ? $file : $release,
            'GH_LOG' => self::$dir . '/gh.log',
            'CALLS_LOG' => self::$dir . '/calls.log',
            'MATTERMOST_BASE_URL' => 'http://' . strtolower(self::SECRET) . '.localhost:' . $port . '/s' . (is_int($status) ? $status : 201) . '/' . self::SECRET . '/api/v4',
            'MATTERMOST_BOT_TOKEN' => self::TOKEN,
            'MATTERMOST_BOT_CHANNEL_ID' => self::CHANNEL,
            'HAS_MATTERMOST_BASE_URL' => 'true',
            'HAS_MATTERMOST_BOT_TOKEN' => 'true',
            'HAS_MATTERMOST_BOT_CHANNEL_ID' => 'true',
            'DRY_RUN' => 'false',
            'PACKAGIST_REPO' => 'http://127.0.0.1:' . self::$port,
            'PACKAGIST_WAIT' => '0',
            'TMPDIR' => self::$dir . '/tmp',
        ];
        $env = array_filter($env, function ($value) {
            return $value !== null;
        });

        // HEAD, when given, is the message of the one commit of a repository
        // the script runs in.
        $cwd = self::$dir;
        $head = null;
        if (isset($env['HEAD'])) {
            $cwd = self::$dir . '/repo';
            exec('rm -rf ' . escapeshellarg($cwd));
            mkdir($cwd);
            file_put_contents(self::$dir . '/head.msg', $env['HEAD']);
            exec('cd ' . escapeshellarg($cwd) . ' && git init -q && git -c user.name=Test -c user.email=test@example.com commit -q --allow-empty --cleanup=verbatim -F ' . escapeshellarg(self::$dir . '/head.msg') . ' 2>&1', $out, $status);
            $this->assertSame(0, $status, implode("\n", $out));
            $head = trim((string) shell_exec('git -C ' . escapeshellarg($cwd) . ' rev-parse HEAD'));
            unset($env['HEAD']);
        }
        @unlink(self::$dir . '/pulls.json');
        if (isset($env['PULLS'])) {
            if (is_array($env['PULLS'])) {
                file_put_contents(self::$dir . '/pulls.json', json_encode(array_map(function ($pull) use ($head) {
                    return ['merge_commit_sha' => $pull['merge_commit_sha'] === 'HEAD' ? $head : $pull['merge_commit_sha']] + $pull;
                }, $env['PULLS'])));
                $env['PULLS'] = self::$dir . '/pulls.json';
            }
            $env['FAKE_PULLS'] = $env['PULLS'];
            unset($env['PULLS']);
        }

        $process = proc_open(
            ['bash', $this->root() . '/.github/scripts/announce-release.sh'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            $cwd,
            $env
        );

        // A run that hangs fails here, rather than holding CI for hours.
        stream_set_blocking($pipes[1], false);
        $output = '';
        $deadline = microtime(true) + 60;
        while (!feof($pipes[1])) {
            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);
                fclose($pipes[1]);
                proc_close($process);
                $this->fail("The announcement script was still running after 60 seconds:\n" . $output);
            }
            $read = [$pipes[1]];
            $write = $except = null;
            if (stream_select($read, $write, $except, 1) > 0) {
                $output .= (string) fread($pipes[1], 65536);
            }
        }
        fclose($pipes[1]);
        $exit = proc_close($process);
        $this->assertSame([], array_values(array_diff(scandir(self::$dir . '/tmp'), ['.', '..'])), 'The run left files behind, the token among them.');

        $posts = [];
        foreach ($this->takeLog('posts.log') as $line) {
            $posts[] = json_decode($line, true);
        }

        return ['exit' => $exit, 'output' => $output, 'posts' => $posts, 'calls' => $this->takeLog('calls.log'), 'gh' => $this->takeLog('gh.log'), 'head' => $head];
    }

    private function takeLog(string $name): array
    {
        $path = self::$dir . '/' . $name;
        if (!is_file($path)) {
            return [];
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        unlink($path);

        return $lines;
    }

    private function dryRunMessage(array $release): string
    {
        $run = $this->run_($release, ['DRY_RUN' => 'true']);
        $this->assertSame(0, $run['exit'], $run['output']);
        $payload = $this->printedPayload($run['output']);
        $this->assertIsArray($payload, $run['output']);
        $this->assertSame(['channel_id', 'message'], array_keys($payload));

        return $payload['message'];
    }

    /** Both renderers are present, which CI requires. */
    private function needRenderers(): void
    {
        $missing = [];
        if (!class_exists('League\CommonMark\CommonMarkConverter')) {
            $missing[] = 'league/commonmark';
        }
        exec('command -v node 2>/dev/null', $out, $status);
        if ($status !== 0) {
            $missing[] = 'node';
        }
        if ($missing) {
            if (getenv('CI') === 'true') {
                $this->fail(implode(' and ', $missing) . ' must be present, and CI must run this test.');
            }
            $this->markTestSkipped(implode(' and ', $missing) . ' not present.');
        }
    }

    /** HTML as Mattermost's fork of marked renders the Markdown. */
    private function renderWithMarked(string $markdown): string
    {
        $process = proc_open(
            ['node', __DIR__ . '/marked/render.js'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        fwrite($pipes[0], $markdown);
        fclose($pipes[0]);
        $html = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $errors);

        return $html;
    }

    private function printedPayload(string $output): ?array
    {
        if (!preg_match('/^::stop-commands::([0-9a-f]{32})\n(.*)\n::\1::$/ms', $output, $m)) {
            return null;
        }

        return json_decode($m[2], true);
    }

    private function assertSameVariables(array $expected, array $actual): void
    {
        ksort($expected);
        ksort($actual);
        $this->assertSame($expected, $actual);
    }

    /**
     * Each variable is read by the script: directly, through the loop over
     * the secrets' names for HAS_*, or, for GH_TOKEN, by the gh it runs.
     */
    private function assertTheScriptReads(array $names): void
    {
        $code = preg_replace('/^\s*#.*$/m', '', $this->script());
        foreach ($names as $name) {
            if ($name === 'GH_TOKEN') {
                $this->assertMatchesRegularExpression('/^\s*(if ! )?gh api /m', $code, 'Nothing reads GH_TOKEN.');
            } elseif (strpos($name, 'HAS_') === 0) {
                $this->assertStringContainsString('has="HAS_$name"', $code, "Nothing reads $name.");
                $this->assertMatchesRegularExpression('/^for name in .*\b' . substr($name, 4) . '\b/m', $code, "Nothing reads $name.");
            } else {
                $this->assertMatchesRegularExpression('/\$\{?' . $name . '\b/', $code, "The script never reads $name.");
            }
        }
    }

    /** The one step that runs the announcement script. */
    private function scriptStep(array $job): array
    {
        $steps = array_values(array_filter($job['steps'], function ($step) {
            return isset($step['run']) && trim($step['run']) === 'bash .github/scripts/announce-release.sh';
        }));
        $this->assertCount(1, $steps);

        return $steps[0];
    }

    private function workflowText(string $name): string
    {
        return file_get_contents($this->root() . '/.github/workflows/' . $name);
    }

    private function workflow(string $name): array
    {
        return WorkflowYaml::read($this->workflowText($name));
    }
}
