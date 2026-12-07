<?php

namespace Langsys\SDK\Tests\Http;

use Langsys\SDK\Config;
use Langsys\SDK\Http\HttpClient;
use PHPUnit\Framework\TestCase;

class HttpClientTest extends TestCase
{
    /**
     * TRIPWIRE — when this test fails, a fix is required elsewhere.
     *
     * `Client::resolveWriteDecision()` answers a 'read' key `false` straight from
     * the cached key_type, with no per-request call. That is only correct while
     * this SDK sends no write grant: the server's gate is
     * `type-allows-write OR valid-grant`, so a grant can make a read key
     * write-enabled, and a cached key_type could never know.
     *
     * Any grant implementation must send the token as `X-Write-Grant`, so this
     * assertion breaks the moment grant support lands.
     *
     * **When it does: remove the `KEY_TYPE_READ` short-circuit in
     * `Client::resolveWriteDecision()` so read keys resolve per request, like
     * 'ip_write'.** Do not simply update this test.
     *
     * Asserted on the header rather than on a config flag: the header is what
     * the server gates on, so this fires regardless of how grant support is
     * eventually configured, and cannot be bypassed by an implementation that
     * invents a different config shape. Matched case-insensitively, because HTTP
     * header names are case-insensitive and a guard that catches only one casing
     * is a guard someone walks past by accident.
     */
    public function testNoWriteGrantHeaderIsSent()
    {
        $client = new HttpClient(new Config([
            'api_key' => 'test-api-key',
            'project_id' => 'test-project-id',
        ]));

        $method = new \ReflectionMethod($client, 'getHeaders');
        $method->setAccessible(true);
        $headers = $method->invoke($client);

        foreach ($headers as $header) {
            $this->assertStringNotContainsStringIgnoringCase(
                'write-grant',
                $header,
                'Grant support has landed - remove the read-key short-circuit in Client::resolveWriteDecision()'
            );
        }
    }

    /**
     * Some endpoints answer 204 with no content-type and a zero-length body.
     * Decoding that unconditionally raises a parse error on a SUCCESSFUL
     * response.
     */
    public function testEmptyBodyOnSuccessIsNotAParseError()
    {
        $this->assertSame([], $this->handle('', 204));
        $this->assertSame([], $this->handle('', 200));
        $this->assertSame([], $this->handle("\n", 204));
    }

    /**
     * An empty body on an error status is still that error, not a parse failure.
     */
    public function testEmptyBodyOnErrorStatusRaisesTheMatchingException()
    {
        $this->expectException(\Langsys\SDK\Exception\AuthenticationException::class);
        $this->handle('', 401);
    }

    public function testEmptyBodyOnValidationErrorRaisesValidationException()
    {
        $this->expectException(\Langsys\SDK\Exception\ValidationException::class);
        $this->handle('', 422);
    }

    public function testMalformedJsonStillRaisesAParseError()
    {
        $this->expectException(\Langsys\SDK\Exception\ApiException::class);
        $this->expectExceptionMessage('Failed to parse JSON response');
        $this->handle('{not json', 200);
    }

    public function testWellFormedSuccessIsDecoded()
    {
        $this->assertSame(['a' => 1], $this->handle('{"a":1}', 200));
    }

    private function handle($body, $httpCode)
    {
        $client = new HttpClient(new Config([
            'api_key' => 'test-api-key',
            'project_id' => 'test-project-id',
        ]));

        $method = new \ReflectionMethod($client, 'handleResponse');
        $method->setAccessible(true);

        return $method->invoke($client, $body, $httpCode);
    }

    public function testAuthenticatesWithTheXAuthorizationHeader()
    {
        $client = new HttpClient(new Config([
            'api_key' => 'test-api-key',
            'project_id' => 'test-project-id',
        ]));

        $method = new \ReflectionMethod($client, 'getHeaders');
        $method->setAccessible(true);

        $this->assertContains('X-Authorization: test-api-key', $method->invoke($client));
    }

    /**
     * Langsys can turn a flat phrase into a plural or select in a target locale,
     * and the API flattens it to its `other` branch for a client that does not
     * send `X-Langsys-Capabilities: icu`: a count of 1 then renders the plural
     * ("Tienes 1 mensajes nuevos."). Asserted on the catalog read the stand-in
     * API received.
     */
    public function testACatalogReadAsksForRawIcu()
    {
        $catalog = null;

        $requests = $this->requestsReceivedBy(function ($base) use (&$catalog) {
            $client = new \Langsys\SDK\Client('test-api-key', 'project-icu', [
                'cache' => new \Langsys\SDK\Cache\NullCache(),
                'api_url' => $base,
            ]);

            $catalog = $client->getTranslations('es-es');
        });

        $this->assertSame([], $catalog, 'the catalog read must complete');

        $reads = array_values(array_filter($requests, function ($request) {
            return parse_url($request['uri'], PHP_URL_PATH) === '/translations';
        }));

        $this->assertCount(1, $reads, 'getTranslations() must read the catalog');
        $this->assertSame('GET', $reads[0]['method']);
        $this->assertSame('icu', $reads[0]['capabilities']);
    }

    /**
     * The reference lists arrive on the API's routes: currencies, countries
     * and dial codes with the display locale in the path, the locale lists
     * with it in the query.
     */
    public function testTheReferenceListsArriveOnTheirRoutes()
    {
        $requests = $this->requestsReceivedBy(function ($base) {
            $client = new \Langsys\SDK\Client('test-api-key', 'project-ref', [
                'cache' => new \Langsys\SDK\Cache\NullCache(),
                'api_url' => $base,
                'error_log' => false,
            ]);
            $client->setLocale('es-es');

            $client->getCurrencies();
            $client->getCountries();
            $client->getDialCodes();
            $client->getLocalesFormat();
            $client->getLocalesFormat('flat');
            $client->getLocalesFormat('data');
        });

        $reads = array_values(array_filter(array_column($requests, 'uri'), function ($uri) {
            return strpos($uri, '/authorize-project/') !== 0;
        }));

        $this->assertSame([
            '/currencies/es-es',
            '/countries/es-es',
            '/countries/dial-codes/es-es',
            '/locales?locales%5B0%5D=es-es&append_target_locales=0',
            '/locales/flat?locales%5B0%5D=es-es&append_target_locales=0',
            '/locales/data?locales%5B0%5D=es-es&append_target_locales=0',
        ], $reads);
    }

    /**
     * SRV-2: credentials live on each Client, never on the process, so two
     * Clients for two projects taking turns in one process each send under
     * their own key and project, and one given none sends under the
     * environment's.
     */
    public function testTwoClientsInOneProcessEachSendUnderTheirOwnKey()
    {
        $key = getenv('LANGSYS_API_KEY');
        $project = getenv('LANGSYS_PROJECT_ID');
        putenv('LANGSYS_API_KEY=key-env');
        putenv('LANGSYS_PROJECT_ID=project-env');

        try {
            $requests = $this->requestsReceivedBy(function ($base) {
                $options = ['cache' => new \Langsys\SDK\Cache\NullCache(), 'api_url' => $base, 'error_log' => false];
                $a = new \Langsys\SDK\Client('key-a', 'project-a', $options);
                $b = new \Langsys\SDK\Client('key-b', 'project-b', $options);
                $env = new \Langsys\SDK\Client(null, null, $options);

                foreach ([$a, $b, $a, $env, $b] as $client) {
                    $client->getTranslations('es-es', false);
                }
            });
        } finally {
            putenv($key === false ? 'LANGSYS_API_KEY' : 'LANGSYS_API_KEY=' . $key);
            putenv($project === false ? 'LANGSYS_PROJECT_ID' : 'LANGSYS_PROJECT_ID=' . $project);
        }

        $sent = [];
        foreach ($requests as $request) {
            if (parse_url($request['uri'], PHP_URL_PATH) === '/translations') {
                parse_str((string) parse_url($request['uri'], PHP_URL_QUERY), $query);
                $sent[] = [$request['authorization'], isset($query['project_id']) ? $query['project_id'] : null];
            }
        }

        $this->assertSame([
            ['key-a', 'project-a'],
            ['key-b', 'project-b'],
            ['key-a', 'project-a'],
            ['key-env', 'project-env'],
            ['key-b', 'project-b'],
        ], $sent);
    }

    /**
     * WIRE-4: a client built without credentials sends nothing, on every path,
     * asserted on what the stand-in API received. The control is the same
     * calls with credentials, which do arrive.
     *
     * @dataProvider credentialsProvider
     */
    public function testAClientWithoutCredentialsSendsNothing($apiKey, $projectId)
    {
        $drive = function ($apiKey, $projectId) {
            return function ($base) use ($apiKey, $projectId) {
                $client = new \Langsys\SDK\Client($apiKey, $projectId, [
                    'cache' => new \Langsys\SDK\Cache\NullCache(),
                    'api_url' => $base,
                    'warn_runtime_requirements' => false,
                    'runtime_registration' => true,
                ]);
                $client->setLocale('es-es');

                $client->translate('Hello, {name}', null, 'UI', null, ['name' => 'Sarah']);
                $client->translateContentBlock('<div><p>One</p><p>Two</p></div>', 'UI');
                $client->translatePage('<html><body><p>Page text</p></body></html>');
                $client->resolveRequestLocale([], ['send_vary' => false]);
                $client->flushPendingRegistrations();

                try {
                    $client->translations()->getFlat('es-es');
                } catch (\Langsys\SDK\Exception\LangsysException $e) {
                    // Refused without credentials; answered with them.
                }
            };
        };

        $this->assertSame([], $this->requestsReceivedBy($drive($apiKey, $projectId)));
        $this->assertNotEmpty($this->requestsReceivedBy($drive('test-api-key', 'project-wire4')), 'control: with credentials the same calls reach the API');
    }

    public function credentialsProvider()
    {
        return [
            'neither' => ['', ''],
            'no API key' => ['', 'project-wire4'],
            'no project id' => ['test-api-key', ''],
        ];
    }

    // =========================================================================
    // WIRE-5 — an integrator must be able to point the SDK at a double
    // =========================================================================

    /**
     * The row for this rule cited `src/Config.php` and the README. That is a
     * claim that the knob EXISTS, which is not the rule: WIRE-5 is about a
     * request arriving somewhere else. A wrong precedence between the option and
     * the env var, a base URL read but never threaded into cURL, a hard-coded
     * host on one endpoint - every one of those satisfies the old evidence and
     * defeats the rule.
     *
     * So this stands up a real server on a loopback port, points an otherwise
     * untouched Client at it, and asserts on what the server RECEIVED.
     *
     * @dataProvider redirectionMechanismProvider
     */
    public function testRedirectedRequestsActuallyArriveAtTheDouble($mechanism)
    {
        $projectId = 'project-' . $mechanism;
        $base = null;

        $requests = $this->requestsReceivedBy(function ($url) use ($mechanism, $projectId, &$base) {
            $base = $url;

            // An explicit NullCache instance, and the reason is worth recording.
            // `'cache' => 'memory'` is not a thing: initializeCache() only takes
            // a CacheInterface INSTANCE by that key and otherwise falls back to
            // the cache_driver setting, whose default is a FileCache in the
            // system temp directory. So the string silently bought a real
            // ON-DISK cache, shared across runs - the first run passed, cached
            // the authorize response, and every run after it asserted on a cache
            // hit that issued no request at all. A test that passes once and
            // then can never fail again.
            $cache = new \Langsys\SDK\Cache\NullCache();

            // The integration is UNTOUCHED in the env-var case - that is the
            // load-bearing half of the rule. A constructor option requires
            // editing the caller; an env var does not.
            try {
                if ($mechanism === 'env') {
                    putenv('LANGSYS_API_URL=' . $base);
                    $client = new \Langsys\SDK\Client('test-api-key', $projectId, ['cache' => $cache]);
                } else {
                    $client = new \Langsys\SDK\Client('test-api-key', $projectId, [
                        'cache' => $cache,
                        'api_url' => $base,
                    ]);
                }

                $client->authorize();
            } finally {
                if ($mechanism === 'env') {
                    putenv('LANGSYS_API_URL');
                }
            }
        });

        $this->assertNotEmpty($requests, 'no request reached the double - the redirection did not take effect');

        $request = reset($requests);
        $this->assertSame('GET', $request['method']);
        $this->assertStringContainsString('authorize-project/' . $projectId, $request['uri']);
        $this->assertSame(parse_url($base, PHP_URL_HOST) . ':' . parse_url($base, PHP_URL_PORT), $request['host'], 'the Host header must follow the redirect too');
        $this->assertTrue($request['has_auth'], 'credentials must still be sent to the redirected host');
    }

    public function redirectionMechanismProvider()
    {
        return [
            'constructor option' => ['option'],
            'environment variable' => ['env'],
        ];
    }

    /**
     * CACHE-3: a conditional catalog read answers its status and response
     * headers beside the body, so the caller can keep the `ETag` that came
     * with a catalog. Read off a real answer over a socket.
     */
    public function testAConditionalGetAnswersTheStatusAndHeadersBesideTheBody()
    {
        $answer = null;

        $requests = $this->requestsReceivedBy(function ($base) use (&$answer) {
            $answer = $this->httpAt($base)->getConditional('translations', ['locale' => 'es-es']);
        }, 'catalog-etag-double.php');

        $this->assertCount(1, $requests);
        $this->assertArrayNotHasKey('if-none-match', $requests[0]['headers'], 'nothing is held, so nothing is named');
        $this->assertSame(200, $answer['status']);
        $this->assertSame('W/"0123456789abcdef0123456789abcdef"', $answer['headers']['etag']);
        $this->assertSame('true', $answer['headers']['x-langsys-write-enabled']);
        $this->assertSame(['UI' => ['Hello' => 'Hola']], $answer['data']['data']);
    }

    /**
     * The ETag goes back byte for byte, `W/` prefix and quotes included, and a
     * `304 Not Modified` is an answer: its status, its headers and no body.
     */
    public function testAConditionalGetSendsTheTagAsReceivedAndReadsANotModifiedAnswer()
    {
        $answer = null;
        $tag = 'W/"0123456789abcdef0123456789abcdef"';

        $requests = $this->requestsReceivedBy(function ($base) use (&$answer, $tag) {
            $answer = $this->httpAt($base)->getConditional('translations', ['locale' => 'es-es'], $tag);
        }, 'catalog-etag-double.php');

        $this->assertSame($tag, $requests[0]['headers']['if-none-match']);
        $this->assertSame('icu', $requests[0]['headers']['x-langsys-capabilities'], 'the request inputs are the catalog read\'s own');
        $this->assertSame(304, $answer['status']);
        $this->assertSame([], $answer['data']);
        $this->assertSame($tag, $answer['headers']['etag']);
        $this->assertSame('true', $answer['headers']['x-langsys-write-enabled']);
    }

    /**
     * A 304 to a conditional read is the answer asked for, logged as one and
     * not as a request that went wrong.
     */
    public function testANotModifiedAnswerIsLoggedAsInformation()
    {
        $logger = new \Langsys\SDK\Tests\Support\SpyLogger();

        $this->requestsReceivedBy(function ($base) use ($logger) {
            $this->httpAt($base, $logger)->getConditional('translations', [], 'W/"0123456789abcdef0123456789abcdef"');
        }, 'catalog-etag-double.php');

        $this->assertSame(['API request not modified'], $logger->messagesAt('info'));
        $this->assertSame([], $logger->messagesAt('warning'));
        $this->assertSame([], $logger->messagesAt('error'));
    }

    /**
     * The ETag belongs to one read. A request after it, and one after a
     * conditional read that failed, names nothing.
     */
    public function testTheTagIsSentOnItsOwnRequestOnly()
    {
        $requests = $this->requestsReceivedBy(function ($base) {
            $http = $this->httpAt($base);
            $http->getConditional('translations', [], 'W/"0123456789abcdef0123456789abcdef"');
            $http->get('translations');

            $failing = new class (new Config(['api_key' => 'test-api-key', 'project_id' => 'test-project-id', 'api_url' => $base])) extends HttpClient {
                public $fail = true;

                protected function handleResponse($response, $httpCode)
                {
                    if ($this->fail) {
                        $this->fail = false;
                        throw new \Langsys\SDK\Exception\ApiException('refused', 500);
                    }

                    return parent::handleResponse($response, $httpCode);
                }
            };

            try {
                $failing->getConditional('translations', [], 'W/"held"');
                $this->fail('the conditional read must fail');
            } catch (\Langsys\SDK\Exception\ApiException $e) {
            }
            $failing->get('translations');
        }, 'catalog-etag-double.php');

        $this->assertCount(4, $requests);
        $this->assertArrayHasKey('if-none-match', $requests[0]['headers'], 'control: the conditional read names the ETag');
        $this->assertArrayNotHasKey('if-none-match', $requests[1]['headers']);
        $this->assertSame('W/"held"', $requests[2]['headers']['if-none-match']);
        $this->assertArrayNotHasKey('if-none-match', $requests[3]['headers']);
    }

    /**
     * A value that is not one header value is never sent: a held ETag comes
     * from a cache other processes write to, and a line break in it would add
     * a header of its own to the request.
     *
     * @dataProvider notATagProvider
     */
    public function testAValueThatIsNotOneHeaderValueIsNotSent($value)
    {
        $answer = null;

        $requests = $this->requestsReceivedBy(function ($base) use (&$answer, $value) {
            $answer = $this->httpAt($base)->getConditional('translations', [], $value);
        }, 'catalog-etag-double.php');

        $this->assertArrayNotHasKey('if-none-match', $requests[0]['headers']);
        $this->assertArrayNotHasKey('x-injected', $requests[0]['headers']);
        $this->assertSame(200, $answer['status'], 'the read is answered in full');
    }

    public function notATagProvider()
    {
        return [
            'a line break' => ["W/\"a\"\r\nX-Injected: 1"],
            'a bare newline' => ["W/\"a\"\nX-Injected: 1"],
            'a newline at its end' => ["W/\"a\"\n"],
            'a control character' => ["W/\"a\x00\""],
            'a byte outside ASCII' => ["W/\"caf\xE9\""],
            'a space' => ['W/"a b"'],
            'empty' => [''],
            'not a string' => [['W/"a"']],
            'longer than any ETag' => [str_repeat('a', 1025)],
        ];
    }

    /**
     * A client that replaces get() - a test double, an app's own transport -
     * answers a conditional read as a plain 200 with no headers: an answer
     * with nothing to revalidate, so its caller fetches in full as before.
     */
    public function testAClientThatReplacesGetAnswersAConditionalReadAsAPlain200()
    {
        $http = new class (new Config(['api_key' => 'test-api-key', 'project_id' => 'test-project-id'])) extends HttpClient {
            public function get($endpoint, array $params = [])
            {
                return ['data' => ['UI' => ['Hello' => 'Hola']]];
            }
        };

        $this->assertSame(
            ['status' => 200, 'headers' => [], 'data' => ['data' => ['UI' => ['Hello' => 'Hola']]]],
            $http->getConditional('translations', [], 'W/"held"')
        );
    }

    /**
     * CACHE-3 end to end over a socket: a Client fetches the catalog, and when
     * it is due a second Client on the same cache names its ETag, is answered
     * 304 with no body, and renders from the catalog held.
     */
    public function testACatalogDueForRefreshIsRevalidatedOverTheWire()
    {
        $dir = sys_get_temp_dir() . '/langsys-wire-revalidation-' . getmypid() . '-' . mt_rand();
        $cache = new \Langsys\SDK\Cache\FileCache($dir, 3600);
        $rendered = [];

        try {
            $requests = $this->requestsReceivedBy(function ($base) use ($cache, &$rendered) {
                foreach ([0, 3600] as $later) {
                    $client = new class ('test-api-key', 'project-etag', ['cache' => $cache, 'api_url' => $base, 'error_log' => false]) extends \Langsys\SDK\Client {
                        public $later = 0;

                        protected function currentTime()
                        {
                            return microtime(true) + $this->later;
                        }
                    };
                    $client->later = $later;
                    $rendered[] = $client->translate('Hello', 'es-es', 'UI');
                }
            }, 'catalog-etag-double.php');
        } finally {
            $cache->clear();
            @rmdir($dir);
        }

        $reads = array_values(array_filter($requests, function ($request) {
            return parse_url($request['uri'], PHP_URL_PATH) === '/translations';
        }));

        $this->assertSame(['Hola', 'Hola'], $rendered);
        $this->assertCount(2, $reads);
        $this->assertArrayNotHasKey('if-none-match', $reads[0]['headers']);
        $this->assertSame('W/"0123456789abcdef0123456789abcdef"', $reads[1]['headers']['if-none-match']);
        $this->assertSame($reads[0]['uri'], $reads[1]['uri']);
    }

    /**
     * The headers kept are the final answer's: an interim `100 Continue`
     * block, and its headers, are left behind at the next status line.
     */
    public function testTheHeadersKeptAreTheFinalAnswersOwn()
    {
        $method = new \ReflectionMethod(HttpClient::class, 'withHeaderLine');
        $method->setAccessible(true);

        $headers = [];
        foreach ([
            "HTTP/1.1 100 Continue\r\n",
            "ETag: W/\"interim\"\r\n",
            "X-Interim: 1\r\n",
            "\r\n",
            "HTTP/1.1 304 Not Modified\r\n",
            "ETag:  W/\"final\" \r\n",
            "X-Langsys-Write-Enabled: false\r\n",
            "\r\n",
        ] as $line) {
            $headers = $method->invoke(null, $headers, $line);
        }

        $this->assertSame(['etag' => 'W/"final"', 'x-langsys-write-enabled' => 'false'], $headers);
    }

    private function httpAt($base, $logger = null)
    {
        return new HttpClient(new Config([
            'api_key' => 'test-api-key',
            'project_id' => 'test-project-id',
            'api_url' => $base,
        ]), $logger);
    }

    /**
     * Run $drive against a stand-in API on a loopback port, and return the
     * requests the API received, oldest first. $drive is passed the base URL to
     * point a Client at. $double names the stand-in, a router in tests/fixtures.
     *
     * @return array[]
     */
    private function requestsReceivedBy(callable $drive, $double = 'wire5-double.php')
    {
        $log = tempnam(sys_get_temp_dir(), 'langsys-wire5-');
        $port = $this->freePort();
        $router = dirname(__DIR__) . '/fixtures/' . $double;

        $descriptors = [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']];
        // Non-blocking, so reading stderr for a diagnostic cannot hang the suite.
        $server = proc_open(
            sprintf('exec php -S 127.0.0.1:%d %s', $port, escapeshellarg($router)),
            $descriptors,
            $pipes,
            null,
            // getenv(), not $_ENV: under the default variables_order the CLI
            // populates neither $_ENV nor $HTTP_ENV_VARS, so passing $_ENV hands
            // the child an environment with no PATH and `php` is never found.
            array_merge(getenv(), ['LANGSYS_WIRE5_LOG' => $log])
        );

        $this->assertIsResource($server, 'could not start the stand-in API');
        stream_set_blocking($pipes[2], false);

        try {
            // Deliberately an assertion, not markTestSkipped(). A test that
            // quietly skips when its subject fails to come up is a test that can
            // never fail, which is the only outcome worse than not having it.
            $this->assertTrue(
                $this->waitForPort($port),
                'the stand-in API never accepted a connection: ' . stream_get_contents($pipes[2])
            );

            $drive('http://127.0.0.1:' . $port);

            $lines = array_filter(explode("\n", (string) file_get_contents($log)));

            return array_values(array_map(function ($line) {
                return json_decode($line, true);
            }, $lines));
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_terminate($server);
            proc_close($server);
            @unlink($log);
        }
    }

    private function freePort()
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $name = stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    private function waitForPort($port, $timeoutSeconds = 5)
    {
        $deadline = microtime(true) + $timeoutSeconds;

        while (microtime(true) < $deadline) {
            $connection = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $errstr, 0.1);

            if ($connection !== false) {
                fclose($connection);
                return true;
            }

            usleep(50000);
        }

        return false;
    }
}
