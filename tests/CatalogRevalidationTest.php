<?php

namespace Langsys\SDK\Tests;

use Langsys\SDK\Cache\FileCache;
use Langsys\SDK\Client;
use Langsys\SDK\Exception\ApiException;
use Langsys\SDK\Exception\LangsysException;
use Langsys\SDK\Html\PageTranslator;
use Langsys\SDK\Messages\ServerMessage;
use Langsys\SDK\Snapshot\Snapshot;
use Langsys\SDK\Tests\Mock\ArrayCache;
use Langsys\SDK\Tests\Mock\MockHttpClient;
use Langsys\SDK\Tests\Support\SpyLogger;
use PHPUnit\Framework\TestCase;

/**
 * CACHE-3: a catalog is kept with the ETag it arrived with, past its
 * freshness, and when it is due the SDK asks whether it changed instead of
 * downloading it again. `304 Not Modified` keeps the catalog held.
 *
 * Each `request()` is a new Client on one shared cache and one clock, as two
 * requests on one host are.
 */
class CatalogRevalidationTest extends TestCase
{
    const KEY = 'catalog_project-id_es-es_icu';
    const TTL = 900;

    /** @var MockHttpClient */
    private $http;

    /** @var ArrayCache */
    private $cache;

    /** @var \stdClass */
    private $clock;

    protected function setUp(): void
    {
        $this->http = new MockHttpClient();
        $this->http->setResponse('GET', 'authorize-project/project-id', [
            'data' => ['key_type' => 'write', 'write_enabled' => true, 'base_locale' => 'en-us'],
        ]);
        $this->http->setResponse('POST', 'translatable-items', ['status' => true]);
        $this->cache = new ArrayCache();
        $this->clock = new \stdClass();
        $this->clock->now = 1700000000.0;
    }

    private function request(array $options = [], $locale = 'es-es', $project = 'project-id')
    {
        $client = new class ('test-api-key', $project, $options + ['cache' => $this->cache, 'cache_ttl' => self::TTL, 'error_log' => false]) extends Client {
            /** @var \stdClass */
            public $clock;

            protected function currentTime()
            {
                return $this->clock->now;
            }
        };
        $client->clock = $this->clock;

        $reflection = new \ReflectionClass(Client::class);
        $property = $reflection->getProperty('http');
        $property->setAccessible(true);
        $property->setValue($client, $this->http);

        foreach (['translations', 'translatableItems'] as $name) {
            $resource = $reflection->getProperty($name);
            $resource->setAccessible(true);
            $object = $resource->getValue($client);
            $inner = (new \ReflectionClass($object))->getProperty('http');
            $inner->setAccessible(true);
            $inner->setValue($object, $this->http);
        }

        $client->setLocale($locale);

        return $client;
    }

    /**
     * The catalog reads the API received, oldest first.
     *
     * @return array[]
     */
    private function catalogReads()
    {
        return array_values(array_filter($this->http->getRequests(), function ($request) {
            return $request['method'] === 'GET' && $request['endpoint'] === 'translations';
        }));
    }

    private function registered()
    {
        $phrases = [];
        foreach ($this->http->getRequests() as $request) {
            if ($request['method'] === 'POST') {
                foreach ($request['data']['translatable_items'] as $item) {
                    if (isset($item['phrase'])) {
                        $phrases[] = $item['phrase'];
                    }
                }
            }
        }

        return $phrases;
    }

    public function testACatalogDueForRefreshIsRevalidatedAndTheOneHeldIsKept(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');

        $this->assertSame('Hola', $this->request()->translate('Hello', null, 'UI'));
        $this->assertArrayNotHasKey('if_none_match', $this->catalogReads()[0], 'nothing was held, so nothing is named');

        // The held copy is marked, so a render after the refresh shows which
        // catalog it came from: the one held, or one downloaded again.
        $this->cache->entries[self::KEY]['catalog']['UI']['Hello'] = 'Hola (held)';

        $this->clock->now += self::TTL;
        $this->assertSame('Hola (held)', $this->request()->translate('Hello', null, 'UI'));

        $reads = $this->catalogReads();
        $this->assertCount(2, $reads, 'a catalog due for refresh asks the API once');
        $this->assertSame('W/"one"', $reads[1]['if_none_match']);
        $this->assertSame($reads[0]['params'], $reads[1]['params'], 'the revalidation is the same read');
    }

    public function testANotModifiedAnswerRestartsTheCatalogsFreshness(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $this->request()->translate('Hello', null, 'UI');

        $this->clock->now += self::TTL;
        $this->request()->translate('Hello', null, 'UI');
        $this->assertCount(2, $this->catalogReads(), 'control: the catalog was due and was revalidated');

        $this->clock->now += self::TTL - 1;
        $this->assertSame('Hola', $this->request()->translate('Hello', null, 'UI'));
        $this->assertCount(2, $this->catalogReads(), 'fresh again for its whole lifetime, counted from the 304');

        $this->clock->now += 1;
        $this->request()->translate('Hello', null, 'UI');
        $this->assertCount(3, $this->catalogReads(), 'and due again when that lifetime ends');
    }

    public function testAFreshCatalogIsServedWithoutAsking(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $this->request()->translate('Hello', null, 'UI');

        $this->clock->now += self::TTL - 1;
        $this->assertSame('Hola', $this->request()->translate('Hello', null, 'UI'));
        $this->assertCount(1, $this->catalogReads());
    }

    public function testAChangedCatalogReplacesTheOneHeldAndItsETag(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $this->request()->translate('Hello', null, 'UI');

        $this->http->serveCatalog(['UI' => ['Hello' => 'Buenas']], 'W/"two"');
        $this->clock->now += self::TTL;
        $this->assertSame('Buenas', $this->request()->translate('Hello', null, 'UI'));
        $this->assertSame('W/"one"', $this->catalogReads()[1]['if_none_match'], 'control: the held ETag was named and no longer matched');

        $this->clock->now += self::TTL;
        $this->assertSame('Buenas', $this->request()->translate('Hello', null, 'UI'));
        $this->assertSame('W/"two"', $this->catalogReads()[2]['if_none_match'], 'the new catalog is revalidated by its own ETag');
    }

    /**
     * An API that sends no ETag gives nothing to revalidate: the catalog is
     * downloaded in full each time it is due, and an ETag held from an earlier
     * answer is dropped with the catalog it came with.
     */
    public function testAnAnswerWithoutAnETagIsDownloadedInFullWhenDue(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $this->request()->translate('Hello', null, 'UI');

        $this->http->serveCatalog(['UI' => ['Hello' => 'Buenas']], null);
        $this->clock->now += self::TTL;
        $this->assertSame('Buenas', $this->request()->translate('Hello', null, 'UI'));
        $this->assertSame('W/"one"', $this->catalogReads()[1]['if_none_match'], 'control: an ETag was held until this answer');

        $this->http->serveCatalog(['UI' => ['Hello' => 'Saludos']], null);
        $this->clock->now += self::TTL;
        $this->assertSame('Saludos', $this->request()->translate('Hello', null, 'UI'));
        $this->assertArrayNotHasKey('if_none_match', $this->catalogReads()[2]);
        $this->assertCount(3, $this->catalogReads());
    }

    /**
     * An ETag is sent only for a catalog held whole. A cold cache, and an
     * entry that holds an ETag without a catalog to keep, name nothing: a 304
     * would leave nothing to render.
     *
     * @dataProvider notHeldWholeProvider
     */
    public function testNoETagIsSentForACatalogThatIsNotHeldWhole($entry): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        if ($entry !== null) {
            $this->cache->entries[self::KEY] = $entry;
        }

        $this->assertSame('Hola', $this->request()->translate('Hello', null, 'UI'), 'a 304 would have rendered source');
        $this->assertArrayNotHasKey('if_none_match', $this->catalogReads()[0]);
        $this->assertSame(['UI' => ['Hello' => 'Hola']], $this->cache->entries[self::KEY]['catalog'], 'the entry is replaced by the catalog fetched');
    }

    public function notHeldWholeProvider()
    {
        return [
            'nothing held' => [null],
            'an ETag with no catalog' => [['etag' => 'W/"one"', 'fetched_at' => 0]],
            'an ETag with a catalog that is not one' => [['etag' => 'W/"one"', 'fetched_at' => 0, 'catalog' => ['UI' => 'Hola']]],
            'a catalog with no time it was fetched' => [['etag' => 'W/"one"', 'catalog' => ['UI' => ['Hello' => 'Hola (held)']]]],
            'a catalog whose time is not one' => [['etag' => 'W/"one"', 'fetched_at' => 'yesterday', 'catalog' => ['UI' => ['Hello' => 'Hola (held)']]]],
            'a catalog as earlier versions stored it' => [['UI' => ['Hello' => 'Hola (held)']]],
            'text' => ['W/"one"'],
        ];
    }

    /**
     * An entry that is not a catalog is removed, not met again on every
     * request: with the API down, nothing writes over it.
     */
    public function testAnEntryThatIsNotACatalogIsRemovedEvenWhenTheFetchFails(): void
    {
        $this->cache->entries[self::KEY] = ['etag' => 'W/"one"', 'fetched_at' => 0, 'catalog' => 'not a catalog'];
        $this->http->answerWith('GET', 'translations', function () {
            throw new ApiException('Could not connect', 0);
        });

        $this->assertSame('Hello', $this->request()->translate('Hello', null, 'UI'));
        $this->assertCount(1, $this->catalogReads(), 'control: the API was asked');
        $this->assertArrayNotHasKey(self::KEY, $this->cache->entries);
    }

    /**
     * A held value that cannot be sent back as an ETag is no ETag. The
     * catalog beside it still serves while fresh, and when due it is
     * downloaded with nothing named.
     *
     * @dataProvider notAnETagProvider
     */
    public function testACatalogHeldWithAValueThatIsNoETagServesAndNamesNothing($value): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $this->cache->entries[self::KEY] = ['etag' => $value, 'fetched_at' => (int) $this->clock->now, 'catalog' => ['UI' => ['Hello' => 'Hola (held)']]];

        $this->assertSame('Hola (held)', $this->request()->translate('Hello', null, 'UI'), 'fresh, the catalog held serves');
        $this->assertSame([], $this->catalogReads());

        $this->clock->now += self::TTL;
        $this->assertSame('Hola', $this->request()->translate('Hello', null, 'UI'));
        $this->assertArrayNotHasKey('if_none_match', $this->catalogReads()[0]);
        $this->assertSame('W/"one"', $this->cache->entries[self::KEY]['etag'], 'the download brings its own ETag');
    }

    public function notAnETagProvider()
    {
        return [
            'not text' => [['W/"one"']],
            'a line break' => ["W/\"one\"\r\nX-Injected: 1"],
            'empty' => [''],
        ];
    }

    /**
     * The entry under the key earlier versions wrote is theirs: it is neither
     * read as a catalog nor removed, so a process still on that version keeps
     * its cache while both run on one store.
     */
    public function testAnEntryWrittenByAnEarlierVersionIsNeitherReadNorRemoved(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $this->cache->entries['translations_project-id_es-es'] = ['UI' => ['Hello' => 'Hola (2.2)']];

        $this->assertSame('Hola', $this->request()->translate('Hello', null, 'UI'));
        $this->assertSame(['UI' => ['Hello' => 'Hola (2.2)']], $this->cache->entries['translations_project-id_es-es']);
    }

    /**
     * The ETag belongs to one catalog: a project, a locale and the request
     * inputs. A read for another locale or another project on the same cache
     * names nothing.
     */
    public function testAnETagIsNeverSentForAnotherCatalog(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $this->http->setResponse('GET', 'authorize-project/other-project', ['data' => ['key_type' => 'read', 'write_enabled' => false, 'base_locale' => 'en-us']]);
        $this->request()->translate('Hello', null, 'UI');
        $this->clock->now += self::TTL;

        $this->request([], 'fr-fr')->translate('Hello', null, 'UI');
        $this->request([], 'es-es', 'other-project')->translate('Hello', null, 'UI');

        $reads = $this->catalogReads();
        $this->assertCount(3, $reads);
        $this->assertArrayNotHasKey('if_none_match', $reads[1], 'another locale');
        $this->assertArrayNotHasKey('if_none_match', $reads[2], 'another project');

        $this->request()->translate('Hello', null, 'UI');
        $this->assertSame('W/"one"', $this->catalogReads()[3]['if_none_match'], 'control: the catalog it came with is still revalidated by it');
        $this->assertSame(
            ['catalog_other-project_es-es_icu', 'catalog_project-id_es-es_icu', 'catalog_project-id_fr-fr_icu'],
            array_values(array_filter(array_keys($this->sorted($this->cache->entries)), function ($key) {
                return strpos($key, 'catalog_') === 0;
            })),
            'each catalog is held under its project, its locale and the capabilities its read sent'
        );
    }

    private function sorted(array $entries)
    {
        ksort($entries);

        return $entries;
    }

    /**
     * The entry is the catalog, the ETag and when it was fetched, and nothing
     * else: no write decision and no project setting rides in it (GATE-3,
     * GATE-4). It is kept a week past its freshness so there is something to
     * revalidate.
     */
    public function testTheEntryHoldsTheCatalogItsETagAndItsAgeForAWeekPastItsFreshness(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"', [
            'X-Langsys-Write-Enabled' => 'true',
            'X-Langsys-Discovery-Base-Locale-Only' => 'true',
        ]);

        $this->request()->translate('Hello', null, 'UI');

        $this->assertSame(
            ['etag' => 'W/"one"', 'fetched_at' => 1700000000, 'catalog' => ['UI' => ['Hello' => 'Hola']]],
            $this->cache->entries[self::KEY]
        );
        $this->assertSame(self::TTL + 7 * 86400, $this->cache->ttls[self::KEY]);

        $this->clock->now += self::TTL;
        $this->request()->translate('Hello', null, 'UI');

        $this->assertSame(
            ['etag' => 'W/"one"', 'fetched_at' => 1700000000 + self::TTL, 'catalog' => ['UI' => ['Hello' => 'Hola']]],
            $this->cache->entries[self::KEY],
            'a 304 writes the same catalog back with its new age'
        );
        $this->assertSame(self::TTL + 7 * 86400, $this->cache->ttls[self::KEY]);
    }

    /**
     * The week past its freshness never takes the lifetime out of an integer's
     * range: a freshness that leaves no room for it is kept for the longest
     * lifetime there is. A lifetime that is no integer is one a cache may read
     * as none, and drop the catalog.
     *
     * @dataProvider longestLifetimeProvider
     */
    public function testALifetimeTooLongToAddAWeekToIsTheLongestThereIs($freshFor, $lifetime): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');

        $this->request(['cache_ttl' => $freshFor])->translate('Hello', null, 'UI');

        $this->assertSame($lifetime, $this->cache->ttls[self::KEY]);

        $this->clock->now += 10 * 365 * 86400;
        $this->request(['cache_ttl' => $freshFor])->translate('Hello', null, 'UI');
        $this->assertCount(1, $this->catalogReads(), 'and it is still fresh ten years on');
    }

    public function longestLifetimeProvider()
    {
        return [
            'the last freshness with room for the week' => [PHP_INT_MAX - 7 * 86400, PHP_INT_MAX],
            'one second more' => [PHP_INT_MAX - 7 * 86400 + 1, PHP_INT_MAX],
            'the longest freshness' => [PHP_INT_MAX, PHP_INT_MAX],
            'a number too long to hold, written for "forever"' => ['99999999999999999999', PHP_INT_MAX],
            'control: ten years' => [10 * 365 * 86400 + 1, 10 * 365 * 86400 + 1 + 7 * 86400],
        ];
    }

    /**
     * A lifetime of 0 means a catalog that never goes stale: it is never asked
     * about again, and it is written with no lifetime of the SDK's, so the
     * cache keeps it for as long as the cache itself keeps an entry.
     */
    public function testACatalogThatNeverGoesStaleIsNeverAskedAbout(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $this->request(['cache_ttl' => 0])->translate('Hello', null, 'UI');
        $this->assertArrayHasKey(self::KEY, $this->cache->ttls);
        $this->assertNull($this->cache->ttls[self::KEY], 'no lifetime was passed');

        $this->clock->now += 365 * 86400;
        $this->assertSame('Hola', $this->request(['cache_ttl' => 0])->translate('Hello', null, 'UI'));
        $this->assertCount(1, $this->catalogReads());
    }

    /**
     * A cache driver built with a lifetime of its own decides the catalog's
     * freshness, as it did when the entry expired with it.
     */
    public function testACacheDriversOwnLifetimeIsTheCatalogsFreshness(): void
    {
        $dir = sys_get_temp_dir() . '/langsys-revalidation-' . getmypid() . '-' . mt_rand();
        $cache = new FileCache($dir, 60);

        try {
            $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
            $this->request(['cache' => $cache])->translate('Hello', null, 'UI');

            $this->clock->now += 59;
            $this->request(['cache' => $cache])->translate('Hello', null, 'UI');
            $this->assertCount(1, $this->catalogReads(), 'fresh inside the driver\'s 60 seconds');

            $this->clock->now += 1;
            $this->assertSame('Hola', $this->request(['cache' => $cache])->translate('Hello', null, 'UI'));
            $this->assertCount(2, $this->catalogReads(), 'and due after them, though cache_ttl says an hour');
            $this->assertSame('W/"one"', $this->catalogReads()[1]['if_none_match'], 'the file cache kept the entry past its freshness');
        } finally {
            $cache->clear();
            @rmdir($dir);
        }
    }

    /**
     * CACHE-2: a catalog already held keeps serving. A refresh that fails
     * never replaces it and never renders source in its place, and inside the
     * failure's window it serves without asking again.
     */
    public function testARefreshThatFailsKeepsServingTheCatalogHeld(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $this->request()->translate('Hello', null, 'UI');
        $held = $this->cache->entries[self::KEY];

        $this->http->answerWith('GET', 'translations', function () {
            throw new ApiException('Could not connect', 0);
        });
        $this->clock->now += self::TTL;
        $client = $this->request();

        $this->assertSame('Hola', $client->translate('Hello', null, 'UI'));
        $this->assertCount(2, $this->catalogReads(), 'control: the refresh was tried and failed');
        $this->assertSame($held, $this->cache->entries[self::KEY], 'the failure leaves what is held as it was');

        // The next request on the same long-lived Client, inside the window.
        $client->resetRequestState();
        $client->setLocale('es-es');
        $this->clock->now += 2.5;
        $this->assertSame('Hola', $client->translate('Hello', null, 'UI'));
        $this->assertCount(2, $this->catalogReads(), 'inside the window nothing is asked');

        $client->resetRequestState();
        $client->setLocale('es-es');
        $this->clock->now += 0.5;
        $this->assertSame('Hola', $client->translate('Hello', null, 'UI'));
        $this->assertCount(3, $this->catalogReads(), 'after the window the refresh is tried again');
        $this->assertSame('W/"one"', $this->catalogReads()[2]['if_none_match']);
    }

    /**
     * A catalog held serves its request whole: once a miss is queued, a phrase
     * it holds still renders.
     */
    public function testACatalogHeldStillServesOnceTheRequestQueuedAMiss(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $this->request()->translate('Hello', null, 'UI');

        $client = $this->request();
        $this->assertSame('Not in the catalog', $client->translate('Not in the catalog', null, 'UI'));
        $this->assertTrue($client->hasPendingRegistrations(), 'control: the miss was queued');
        $this->assertSame('Hola', $client->translate('Hello', null, 'UI'));
        $this->assertCount(1, $this->catalogReads());
    }

    public function heldCatalogAgeProvider()
    {
        return ['fresh' => [0], 'due, its refresh failing' => [self::TTL]];
    }

    /**
     * A catalog whose refresh failed renders what it holds and decides no
     * miss (WIRE-4): a failed catalog fetch queues nothing, on any read path,
     * and the flush says the write was skipped.
     *
     * @dataProvider readPathProvider
     */
    public function testAMissIsNotQueuedAgainstACatalogWhoseRefreshFailed(callable $read, array $options = []): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $this->request()->translate('Hello', null, 'UI');
        $this->http->answerWith('GET', 'translations', function () {
            throw new ApiException('Could not connect', 0);
        });
        $this->clock->now += self::TTL;

        $client = $this->request($options);
        $read($client);
        $this->assertCount(2, $this->catalogReads(), 'control: the refresh was tried and failed');
        $this->assertFalse($client->hasPendingRegistrations());
        $this->assertSame('Hola', $client->translate('Hello', null, 'UI'), 'what the catalog holds still renders');

        $result = $client->flushPendingRegistrations();
        $this->assertFalse($result['success']);
        $this->assertSame('catalog_unavailable', $result['reason']);
        $this->assertSame([], $this->registered());

        // Control: the same read queues its miss once the catalog is read.
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $client = $this->request($options);
        $read($client);
        $this->assertTrue($client->hasPendingRegistrations(), 'control: against a catalog that was read, this read queues its miss');
    }

    public function readPathProvider()
    {
        $messages = ['messages_category' => 'Messages', 'runtime_registration' => true];

        return [
            'a phrase' => [function (Client $client) {
                $client->translate('Not held', null, 'UI');
            }],
            'a phrase, its locale spelled another way' => [function (Client $client) {
                $client->translate('Not held', 'es_ES', 'UI');
            }],
            'a rich phrase' => [function (Client $client) {
                $client->translateRich('Not <a href="/terms">held</a>', null, 'UI');
            }],
            'a content block' => [function (Client $client) {
                $client->translateContentBlock('<div><p>Not</p><p>held</p></div>', 'UI');
            }],
            'a content block stamped with its id' => [function (Client $client) {
                $client->translateContentBlock('<div data-ls-contentblock="stamped-id"><p>Not <b>held</b></p></div>', 'UI');
            }],
            'a page' => [function (Client $client) {
                $client->translatePage('<html><body><p>Not held</p></body></html>', 'UI');
            }],
            'a page holding a content block' => [function (Client $client) {
                $client->translatePage('<html><body><div><p>Not <b>held</b> here</p></div></body></html>', 'UI');
                if ($client->hasPendingRegistrations()) {
                    \PHPUnit\Framework\Assert::assertNotSame([], $client->getPendingContentBlocks(), 'control: the page queues a content block');
                }
            }],
            'a message' => [function (Client $client) {
                $client->translateMessage(ServerMessage::make('required', 'The name is required.'));
            }, $messages],
            'a message emitted' => [function (Client $client) {
                $client->emitMessage(ServerMessage::make('required', 'The name is required.'));
            }, $messages],
        ];
    }

    /**
     * The catalog decides misses again as soon as a refresh succeeds, a 304
     * included; inside the failure's window it still decides none.
     */
    public function testMissesAreDecidedAgainOnceTheRefreshSucceeds(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $this->request()->translate('Hello', null, 'UI');
        $this->http->answerWith('GET', 'translations', function () {
            throw new ApiException('Could not connect', 0);
        });
        $this->clock->now += self::TTL;

        $client = $this->request();
        $client->translate('Not held', null, 'UI');

        // The next request on the same long-lived Client, inside the window.
        $client->resetRequestState();
        $client->setLocale('es-es');
        $this->clock->now += 1;
        $client->translate('Not held', null, 'UI');
        $this->assertCount(2, $this->catalogReads(), 'control: inside the window nothing is asked');
        $this->assertFalse($client->hasPendingRegistrations());
        $this->assertSame('catalog_unavailable', $client->flushPendingRegistrations()['reason']);

        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $client->resetRequestState();
        $client->setLocale('es-es');
        $this->clock->now += 3;
        $client->translate('Not held', null, 'UI');
        $this->assertTrue($client->flushPendingRegistrations()['success']);
        $this->assertSame(['Not held'], $this->registered());
    }

    /**
     * A catalog that could not be read is no longer unavailable once another
     * request has cached it: read fresh from the cache, it decides misses.
     */
    public function testACatalogAnotherRequestCachedDecidesMisses(): void
    {
        $this->http->answerWith('GET', 'translations', function () {
            throw new ApiException('Could not connect', 0);
        });
        $client = $this->request();
        $client->translate('Not held', null, 'UI');
        $this->assertSame('catalog_unavailable', $client->flushPendingRegistrations()['reason'], 'control: nothing held, nothing decided');

        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $this->request()->translate('Hello', null, 'UI');

        $this->assertSame('Hola', $client->translate('Hello', null, 'UI'), 'inside its own failure window, read from the cache');
        $client->translate('Not held', null, 'UI');
        $this->assertTrue($client->hasPendingRegistrations());
    }

    /**
     * A caller that names no locale queues as it always did.
     */
    public function testAMissQueuedWithNoLocaleNamedIsQueued(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $client = $this->request();

        $client->queuePhraseForRegistration('A phrase', 'UI');
        $client->queueContentBlockForRegistration('<p>One</p><p>Two</p>', 'UI', 'block-id', ['One', 'Two']);

        $this->assertCount(1, $client->getPendingPhrases());
        $this->assertCount(1, $client->getPendingContentBlocks());
    }

    /**
     * An answer that is not a catalog is a failed refresh like any other: the
     * catalog held keeps serving and is left as it was.
     *
     * @dataProvider notACatalogProvider
     */
    public function testAnAnswerThatIsNotACatalogKeepsServingTheCatalogHeld($data): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $this->request()->translate('Hello', null, 'UI');
        $held = $this->cache->entries[self::KEY];

        $this->http->answerWith('GET', 'translations', function () use ($data) {
            return ['status' => 200, 'headers' => ['ETag' => 'W/"two"'], 'data' => $data];
        });
        $this->clock->now += self::TTL;

        $this->assertSame('Hola', $this->request()->translate('Hello', null, 'UI'));
        $this->assertCount(2, $this->catalogReads());
        $this->assertSame($held, $this->cache->entries[self::KEY]);
    }

    public function notACatalogProvider()
    {
        return [
            'no data' => [['status' => true]],
            'a page of HTML, decoded to nothing' => [[]],
            'data that is a string' => [['data' => 'maintenance']],
            'a category that is no map' => [['data' => ['UI' => 'Hola']]],
        ];
    }

    /**
     * A catalog that keeps serving past a refresh that failed is one an
     * operator has to hear about at the default log level, whatever the
     * failure was.
     */
    public function testARefreshThatFailsIsLoggedAsAWarning(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $this->request()->translate('Hello', null, 'UI');
        $this->http->answerWith('GET', 'translations', function () {
            return ['status' => 200, 'headers' => [], 'data' => []];
        });
        $this->clock->now += self::TTL;

        $logger = new SpyLogger();
        $this->request(['logger' => $logger])->translate('Hello', null, 'UI');

        $this->assertSame(['Translations refresh failed; the catalog held keeps serving'], $logger->messagesAt('warning'));
        $this->assertSame([], $logger->messagesAt('error'));
    }

    /**
     * A read that bypasses the cache has no catalog held to fall back on: when
     * the API fails, so does it.
     */
    public function testAReadThatBypassesTheCacheFailsWhenTheApiDoes(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $this->request()->translate('Hello', null, 'UI');
        $this->http->answerWith('GET', 'translations', function () {
            throw new ApiException('Could not connect', 0);
        });

        $this->expectException(ApiException::class);
        $this->request()->getTranslations('es-es', false);
    }

    /**
     * An ETag that could not be kept or sent back never costs the catalog its
     * place in the cache: the file cache stores entries as JSON, which a byte
     * outside UTF-8 cannot enter.
     */
    public function testACatalogWhoseETagCannotBeKeptIsStillCached(): void
    {
        $dir = sys_get_temp_dir() . '/langsys-revalidation-' . getmypid() . '-' . mt_rand();
        $cache = new FileCache($dir, self::TTL);

        try {
            $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], "W/\"caf\xE9\"");
            $this->request(['cache' => $cache])->translate('Hello', null, 'UI');
            $this->assertSame('Hola', $this->request(['cache' => $cache])->translate('Hello', null, 'UI'));
            $this->assertCount(1, $this->catalogReads(), 'the catalog was cached');

            $this->clock->now += self::TTL;
            $this->request(['cache' => $cache])->translate('Hello', null, 'UI');
            $this->assertArrayNotHasKey('if_none_match', $this->catalogReads()[1], 'and names no ETag when it is due');
        } finally {
            $cache->clear();
            @rmdir($dir);
        }
    }

    /**
     * A catalog held is the live catalog. A snapshot answers the phrases it
     * holds until the live catalog is read, and a catalog read from the cache
     * is that read, when it is fresh and when its refresh failed: from then on
     * the catalog the API last sent answers, not the one shipped with the app.
     *
     * @dataProvider heldCatalogAgeProvider
     */
    public function testACatalogHeldIsTheLiveCatalogASnapshotYieldsTo($age): void
    {
        $payload = [
            'project_id' => 'project-id',
            'generated_at' => '2026-09-25T00:00:00Z',
            'base_locale' => 'en-us',
            'locales' => ['es-es'],
            'categories' => ['UI'],
            'catalog' => ['es-es' => ['UI' => ['Hello' => 'Hola (snapshot)']]],
        ];
        $snapshot = Snapshot::load(json_encode(
            ['format' => Snapshot::FORMAT, 'version' => Snapshot::VERSION] + $payload + ['checksum' => 'sha256:' . hash('sha256', Snapshot::canonical($payload))]
        ));

        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola', 'Bye' => 'Adiós']], 'W/"one"');
        $this->request()->translate('Bye', null, 'UI');
        $this->http->answerWith('GET', 'translations', function () {
            throw new ApiException('Could not connect', 0);
        });
        $this->clock->now += $age;

        $client = $this->request(['snapshot' => $snapshot]);
        $this->assertSame('Hola (snapshot)', $client->translate('Hello', null, 'UI'), 'control: before a read, the snapshot answers');
        $this->assertSame('Adiós', $client->translate('Bye', null, 'UI'), 'a phrase the snapshot lacks is read from the catalog held');
        $this->assertSame('Hola', $client->translate('Hello', null, 'UI'), 'and that catalog now answers');
        $this->assertNull($client->seedCatalog('es-es'));
    }

    /**
     * A 304 is a successful fetch for CACHE-2: it ends the failure window, so
     * the next failure starts again at 3 seconds instead of doubling.
     */
    public function testANotModifiedAnswerEndsAFailureWindow(): void
    {
        $catalog = ['UI' => ['Hello' => 'Hola']];
        $this->http->serveCatalog($catalog, 'W/"one"');
        $this->request()->translate('Hello', null, 'UI');

        $fail = function () {
            throw new ApiException('Could not connect', 0);
        };
        $next = function (Client $client, $seconds) {
            $client->resetRequestState();
            $client->setLocale('es-es');
            $this->clock->now += $seconds;

            return $client->translate('Hello', null, 'UI');
        };

        $this->http->answerWith('GET', 'translations', $fail);
        $this->clock->now += self::TTL;
        $client = $this->request();
        $client->translate('Hello', null, 'UI');
        $this->assertCount(2, $this->catalogReads(), 'control: the first failure');

        $this->http->serveCatalog($catalog, 'W/"one"');
        $next($client, 3);
        $this->assertCount(3, $this->catalogReads(), 'control: after the window the catalog is revalidated');

        $this->http->answerWith('GET', 'translations', $fail);
        $next($client, self::TTL);
        $this->assertCount(4, $this->catalogReads(), 'control: the second failure');

        $next($client, 3);
        $this->assertCount(5, $this->catalogReads(), 'its window is 3 seconds again: one that had doubled would still be closed');
    }

    /**
     * A 304 decides nothing about writing. This core takes the write decision
     * from the authorization the API answers in the request that writes, so
     * the header a 304 carries neither grants it nor, by its absence, refuses
     * it, and the API's own answer does both.
     *
     * @dataProvider writeDecisionProvider
     */
    public function testTheWriteDecisionAfterANotModifiedAnswerIsTheAuthorizationsOwn(array $headers, $authorized, array $registers): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"', $headers);
        $this->request()->translate('Hello', null, 'UI');

        $this->http->setResponse('GET', 'authorize-project/project-id', [
            'data' => ['key_type' => 'write', 'write_enabled' => $authorized, 'base_locale' => 'en-us'],
        ]);
        $this->clock->now += self::TTL;
        $client = $this->request();
        $client->translate('Not in the catalog', null, 'UI');
        $this->assertSame('W/"one"', $this->catalogReads()[1]['if_none_match'], 'control: the catalog was revalidated');

        $client->flushPendingRegistrations();

        $this->assertSame($registers, $this->registered());
        $this->assertSame($authorized, $client->canWrite());
    }

    public function writeDecisionProvider()
    {
        return [
            'the 304 says true, the authorization false' => [['X-Langsys-Write-Enabled' => 'true'], false, []],
            'the 304 says false, the authorization true' => [['X-Langsys-Write-Enabled' => 'false'], true, ['Not in the catalog']],
            'the 304 carries no header, the authorization true' => [[], true, ['Not in the catalog']],
            'the 304 carries no header, the authorization false' => [[], false, []],
        ];
    }

    /**
     * A registration may have changed the catalog, so the one held is due at
     * once: it stays in the cache with its ETag, and the next request asks
     * the API about it. A registration that changed nothing is answered 304,
     * and the catalog is fresh again.
     */
    public function testARegistrationLeavesTheCatalogHeldAndDue(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $client = $this->request();
        $client->translate('Not held', null, 'UI');
        $this->assertTrue($client->flushPendingRegistrations()['success']);
        $this->assertSame(['Not held'], $this->registered(), 'control: the miss was registered');

        $this->assertArrayHasKey(self::KEY, $this->cache->entries, 'the catalog is still held');
        $this->assertSame('W/"one"', $this->cache->entries[self::KEY]['etag']);
        $this->assertSame(['UI' => ['Hello' => 'Hola']], $this->cache->entries[self::KEY]['catalog'], 'as the API sent it, without what the request queued');
        $this->assertSame(self::TTL + Client::CATALOG_HOLD, $this->cache->ttls[self::KEY]);

        // The next request, a second later: by its age the catalog is fresh.
        $this->clock->now += 1;
        $this->assertSame('Hola', $this->request()->translate('Hello', null, 'UI'));
        $this->assertCount(2, $this->catalogReads(), 'the API is asked');
        $this->assertSame('W/"one"', $this->catalogReads()[1]['if_none_match']);
        $this->assertSame((int) $this->clock->now, $this->cache->entries[self::KEY]['fetched_at']);

        $this->clock->now += 1;
        $this->request()->translate('Hello', null, 'UI');
        $this->assertCount(2, $this->catalogReads(), 'answered 304, it is fresh again');
    }

    /**
     * The Client that registered asks too, on its next request.
     */
    public function testTheClientThatRegisteredAsksAboutTheCatalogOnItsNextRequest(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $client = $this->request();
        $client->translate('Not held', null, 'UI');
        $client->flushPendingRegistrations();

        $client->resetRequestState();
        $client->setLocale('es-es');
        $this->assertSame('Hola', $client->translate('Hello', null, 'UI'));
        $this->assertCount(2, $this->catalogReads());
        $this->assertSame('W/"one"', $this->catalogReads()[1]['if_none_match']);
    }

    /**
     * A read later in the request that registered asks as well: the request's
     * own copy of the catalog is from before the registration.
     */
    public function testAReadAfterTheFlushInTheSameRequestAsksAboutTheCatalog(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $client = $this->request();
        $client->translate('Not held', null, 'UI');
        $client->flushPendingRegistrations();
        $this->assertCount(1, $this->catalogReads(), 'control: the flush itself reads no catalog');

        $this->assertSame('Hola', $client->translate('Hello', null, 'UI'));
        $this->assertCount(2, $this->catalogReads());
        $this->assertSame('W/"one"', $this->catalogReads()[1]['if_none_match']);
    }

    /**
     * A registration that changed the catalog is answered in full, and the
     * new catalog replaces the one held.
     */
    public function testACatalogARegistrationChangedIsDownloadedByTheNextRequest(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $client = $this->request();
        $client->translate('Not held', null, 'UI');
        $client->flushPendingRegistrations();

        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola', 'Not held' => '']], 'W/"two"');
        $this->request()->translate('Hello', null, 'UI');

        $this->assertSame('W/"one"', $this->catalogReads()[1]['if_none_match']);
        $this->assertSame('W/"two"', $this->cache->entries[self::KEY]['etag']);
        $this->assertSame(['UI' => ['Hello' => 'Hola', 'Not held' => '']], $this->cache->entries[self::KEY]['catalog']);
    }

    /**
     * When the read after a registration fails, the catalog held keeps
     * serving (CACHE-2) and decides no miss, so nothing registers twice.
     */
    public function testAfterARegistrationAFailedRefreshStillServesTheCatalogHeld(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $client = $this->request();
        $client->translate('Not held', null, 'UI');
        $client->flushPendingRegistrations();

        $this->http->answerWith('GET', 'translations', function () {
            throw new ApiException('Could not connect', 0);
        });
        $next = $this->request();
        $this->assertSame('Hola', $next->translate('Hello', null, 'UI'));
        $next->translate('Not held', null, 'UI');
        $this->assertSame('catalog_unavailable', $next->flushPendingRegistrations()['reason']);
        $this->assertSame(['Not held'], $this->registered(), 'registered once');
    }

    /**
     * A catalog that never goes stale by its age is still asked about after a
     * registration, once.
     */
    public function testACatalogThatNeverGoesStaleIsAskedAboutAfterARegistration(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $client = $this->request(['cache_ttl' => 0]);
        $client->translate('Not held', null, 'UI');
        $client->flushPendingRegistrations();
        $this->assertArrayHasKey(self::KEY, $this->cache->ttls);
        $this->assertNull($this->cache->ttls[self::KEY], 'no lifetime was passed');

        $this->request(['cache_ttl' => 0])->translate('Hello', null, 'UI');
        $this->assertCount(2, $this->catalogReads());
        $this->assertSame('W/"one"', $this->catalogReads()[1]['if_none_match']);

        $this->clock->now += 365 * 86400;
        $this->request(['cache_ttl' => 0])->translate('Hello', null, 'UI');
        $this->assertCount(2, $this->catalogReads(), 'and never again by its age');
    }

    /**
     * With no catalog held a registration stores none, and an entry that is
     * not a catalog is removed, not kept.
     *
     * @dataProvider nothingHeldProvider
     */
    public function testARegistrationWithNoCatalogHeldStoresNone($entry): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $client = $this->request();
        $client->translate('Not held', null, 'UI');

        unset($this->cache->entries[self::KEY]);
        if ($entry !== null) {
            $this->cache->entries[self::KEY] = $entry;
        }
        $client->flushPendingRegistrations();

        $this->assertSame(['Not held'], $this->registered(), 'control: the miss was registered');
        $this->assertArrayNotHasKey(self::KEY, $this->cache->entries);
    }

    public function nothingHeldProvider()
    {
        return [
            'nothing held' => [null],
            'an entry that is no catalog' => ['text'],
            'an ETag with no catalog' => [['etag' => 'W/"one"', 'fetched_at' => 0]],
        ];
    }

    /**
     * A sync that registered leaves the catalog held and due as a flush does,
     * whatever the spelling of its locale.
     *
     * @dataProvider localeSpellingProvider
     */
    public function testASyncThatRegisteredLeavesTheCatalogHeldAndDue($spelling): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $this->request()->translate('Hello', null, 'UI');

        $this->assertTrue($this->request()->sync([['phrase' => 'New', 'category' => 'UI']], $spelling)['synced']);
        $this->assertSame('W/"one"', $this->cache->entries[self::KEY]['etag'], 'the catalog is still held');

        $reads = count($this->catalogReads());
        $this->assertSame('Hola', $this->request()->translate('Hello', null, 'UI'));
        $this->assertCount($reads + 1, $this->catalogReads(), 'the next request asks about it');
        $this->assertSame('W/"one"', $this->catalogReads()[$reads]['if_none_match']);
    }

    /**
     * A flush that sent only a content block marks the catalog as one that
     * sent phrases does.
     */
    public function testAFlushThatSentOnlyAContentBlockLeavesTheCatalogDue(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $client = $this->request();
        $client->translate('Hello', null, 'UI');
        $client->queueContentBlockForRegistration('<p>Block text</p>', 'UI', 'block-1', ['Block text'], null, 'es-es');

        $result = $client->flushPendingRegistrations();
        $this->assertSame([0, 1], [$result['phrases'], $result['content_blocks']], 'control: only the block was sent');

        $this->assertSame(0, $this->cache->entries[self::KEY]['fetched_at']);
        $this->request()->translate('Hello', null, 'UI');
        $this->assertCount(2, $this->catalogReads(), 'the next request asks about it');
    }

    /**
     * A flush that registered part of what it held changed the catalog as
     * much as one that registered all of it.
     */
    public function testAFlushThatRegisteredOnlyPartLeavesTheCatalogDue(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $this->http->answerWith('POST', 'translatable-items', function ($request) {
            foreach ($request['data']['translatable_items'] as $item) {
                if (isset($item['type']) && $item['type'] === 'content_block') {
                    throw new ApiException('Refused', 500);
                }
            }

            return ['status' => true];
        });
        $client = $this->request();
        $client->translate('Not held', null, 'UI');
        $client->queueContentBlockForRegistration('<p>Block text</p>', 'UI', 'block-1', ['Block text'], null, 'es-es');

        $result = $client->flushPendingRegistrations();
        $this->assertFalse($result['success'], 'control: the block was refused');
        $this->assertSame(1, $result['phrases'], 'control: the phrase was registered');

        $this->assertSame(0, $this->cache->entries[self::KEY]['fetched_at']);
    }

    /**
     * Marking the catalog due is the cache's work, and a cache that fails at
     * it undoes nothing the API accepted: the flush and the sync report what
     * they registered, and the failure is logged as a warning.
     *
     * @dataProvider cacheFailureProvider
     */
    public function testACacheThatFailsAtTheMarkFailsNeitherTheFlushNorTheSync($method): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $this->request()->translate('Hello', null, 'UI');

        // The cache fails from the moment the API accepts a registration.
        $this->http->answerWith('POST', 'translatable-items', function () use ($method) {
            $this->cache->refuses = [$method];

            return ['status' => true];
        });

        $logger = new SpyLogger();
        $client = $this->request(['logger' => $logger]);
        $client->translate('Not held', null, 'UI');
        $this->assertTrue($client->flushPendingRegistrations()['success'], 'the registration succeeded; only the mark failed');
        $this->assertSame(['The cached catalog could not be marked due for refresh'], $logger->messagesAt('warning'));

        $this->cache->refuses = [];
        $result = $this->request()->sync([['phrase' => 'New', 'category' => 'UI']], 'es-es');
        $this->assertTrue($result['synced']);
        $this->assertSame(['Not held', 'New'], $this->registered());
        $this->assertSame([$method], $this->cache->refuses, 'control: the cache failed under the sync too');
    }

    /**
     * A miss is marked against the catalog it was read in, whatever the
     * request's own locale: the next request reads that catalog again, finds
     * the phrase, and registers nothing.
     *
     * @dataProvider requestLocaleProvider
     */
    public function testAMissReadInAnotherLocaleIsRegisteredOnce($requestLocale): void
    {
        $this->serveCatalogThatGains('New phrase');

        for ($job = 0; $job < 3; $job++) {
            $client = $this->request([], $requestLocale);
            $client->translate('New phrase', 'fr-fr', 'UI');
            $client->flushPendingRegistrations();
        }

        $this->assertSame(['New phrase'], $this->registered());
        $this->assertSame(['fr-fr', 'fr-fr'], array_column(array_column($this->catalogReads(), 'params'), 'locale'), 'read whole, then once more when it is due; the third job finds it fresh');
    }

    public function requestLocaleProvider()
    {
        return [
            'another locale' => ['es-es'],
            'the same locale' => ['fr-fr'],
        ];
    }

    /**
     * One client that serves many jobs, as a queue worker is.
     */
    public function testAWorkersMissInAnotherLocaleIsRegisteredOnce(): void
    {
        $this->serveCatalogThatGains('New phrase');
        $client = $this->request();

        for ($job = 0; $job < 3; $job++) {
            $client->translate('New phrase', 'fr-fr', 'UI');
            $client->flushPendingRegistrations();
        }

        $this->assertSame(['New phrase'], $this->registered());
    }

    /**
     * A phrase missed in two locales marks both catalogs, though it is queued
     * once.
     */
    public function testAPhraseMissedInTwoLocalesLeavesBothCatalogsDue(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $client = $this->request([], 'es-es');
        $client->translate('New phrase', 'fr-fr', 'UI');
        $client->translate('New phrase', 'de-de', 'UI');
        $client->translate('Hello', 'pt-br', 'UI');

        $result = $client->flushPendingRegistrations();
        $this->assertSame(1, $result['phrases'], 'control: queued once');

        $this->assertSame(0, $this->cache->entries['catalog_project-id_fr-fr_icu']['fetched_at']);
        $this->assertSame(0, $this->cache->entries['catalog_project-id_de-de_icu']['fetched_at']);
        $this->assertSame((int) $this->clock->now, $this->cache->entries['catalog_project-id_pt-br_icu']['fetched_at'], 'a catalog no miss was read in stays fresh');
    }

    /**
     * A content block marks the catalog it was missed in as a phrase does.
     */
    public function testAContentBlockMissedInAnotherLocaleLeavesThatCatalogDue(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $client = $this->request([], 'es-es');
        $client->translate('Hello', 'fr-fr', 'UI');
        $client->queueContentBlockForRegistration('<p>Block text</p>', 'UI', 'block-1', ['Block text'], null, 'fr-fr');
        $client->queueContentBlockForRegistration('<p>Block text</p>', 'UI', 'block-1', ['Block text'], null, 'de-de');
        $client->getTranslations('de-de');

        $result = $client->flushPendingRegistrations();
        $this->assertSame([0, 1], [$result['phrases'], $result['content_blocks']], 'control: only the block was sent, once');

        $this->assertSame(0, $this->cache->entries['catalog_project-id_fr-fr_icu']['fetched_at']);
        $this->assertSame(0, $this->cache->entries['catalog_project-id_de-de_icu']['fetched_at'], 'and a locale it was missed in again');
    }

    /**
     * What a flush could not send is still marked against its catalog when a
     * later flush sends it.
     */
    public function testAMissSentByALaterFlushStillLeavesItsCatalogDue(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $refuse = true;
        $this->http->answerWith('POST', 'translatable-items', function () use (&$refuse) {
            if ($refuse) {
                throw new ApiException('Refused', 500);
            }

            return ['status' => true];
        });
        $client = $this->request([], 'es-es');
        $client->translate('New phrase', 'fr-fr', 'UI');

        $this->assertSame(1, $client->flushPendingRegistrations()['retained'], 'control: the first flush sent nothing');
        $this->assertSame((int) $this->clock->now, $this->cache->entries['catalog_project-id_fr-fr_icu']['fetched_at'], 'and marked nothing');

        $refuse = false;
        $this->clock->now += 600;
        $this->assertSame(1, $client->flushPendingRegistrations()['phrases']);
        $this->assertSame(0, $this->cache->entries['catalog_project-id_fr-fr_icu']['fetched_at']);
    }

    /**
     * A flush that sent only part of what it held marks the catalogs of what
     * it sent. What it could not send keeps its catalog fresh until the flush
     * that sends it.
     *
     * @dataProvider refusedKindProvider
     */
    public function testAPartialFlushMarksOnlyTheCatalogsOfWhatItSent($refused, $sent, $kept): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $refuse = true;
        $this->http->answerWith('POST', 'translatable-items', function ($request) use (&$refuse, $refused) {
            foreach ($request['data']['translatable_items'] as $item) {
                $block = isset($item['type']) && $item['type'] === 'content_block';
                if ($refuse && $block === ($refused === 'blocks')) {
                    throw new ApiException('Refused', 500);
                }
            }

            return ['status' => true];
        });
        $client = $this->request([], 'es-es');
        $client->translate('New phrase', 'fr-fr', 'UI');
        $client->getTranslations('de-de');
        $client->queueContentBlockForRegistration('<p>Block text</p>', 'UI', 'block-1', ['Block text'], null, 'de-de');

        $result = $client->flushPendingRegistrations();
        $this->assertSame([1, 1], [$result['phrases'] + $result['content_blocks'], $result['retained']], 'control: one sent, one kept');

        $this->assertSame(0, $this->cache->entries['catalog_project-id_' . $sent . '_icu']['fetched_at']);
        $this->assertSame((int) $this->clock->now, $this->cache->entries['catalog_project-id_' . $kept . '_icu']['fetched_at'], 'the catalog of what was not sent stays fresh');

        $refuse = false;
        $this->clock->now += 600;
        $result = $client->flushPendingRegistrations();
        $this->assertSame(1, $result['phrases'] + $result['content_blocks'], 'control: the rest was sent');
        $this->assertSame(0, $this->cache->entries['catalog_project-id_' . $kept . '_icu']['fetched_at'], 'and its catalog is due once it is');
    }

    public function refusedKindProvider()
    {
        return [
            'the content blocks are refused' => ['blocks', 'fr-fr', 'de-de'],
            'the phrases are refused' => ['phrases', 'de-de', 'fr-fr'],
        ];
    }

    /**
     * A miss queued again with no locale named was read in the request's own
     * catalog too.
     *
     * @dataProvider queuedAgainProvider
     */
    public function testAMissQueuedAgainWithNoLocaleNamedLeavesTheRequestsCatalogDue(callable $queue): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $client = $this->request([], 'es-es');
        $client->getTranslations('es-es');
        $client->getTranslations('fr-fr');
        $queue($client, 'fr-fr');
        $queue($client, null);

        $client->flushPendingRegistrations();

        $this->assertSame(0, $this->cache->entries['catalog_project-id_fr-fr_icu']['fetched_at']);
        $this->assertSame(0, $this->cache->entries[self::KEY]['fetched_at']);
    }

    public function queuedAgainProvider()
    {
        return [
            'a phrase' => [function (Client $client, $locale) {
                $client->queuePhraseForRegistration('New phrase', 'UI', null, $locale);
            }],
            'a content block' => [function (Client $client, $locale) {
                $client->queueContentBlockForRegistration('<p>Block text</p>', 'UI', 'block-1', ['Block text'], null, $locale);
            }],
        ];
    }

    /**
     * A queue dropped because the request may not write takes its catalogs
     * with it: a later flush that may write marks nothing for them.
     */
    public function testAQueueDroppedForARequestThatMayNotWriteMarksNothingLater(): void
    {
        $this->http->setResponse('GET', 'authorize-project/project-id', [
            'data' => ['key_type' => 'write', 'write_enabled' => false, 'base_locale' => 'en-us'],
        ]);
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $client = $this->request([], 'es-es');
        $client->translate('Dropped phrase', 'fr-fr', 'UI');
        $client->queueContentBlockForRegistration('<p>Block text</p>', 'UI', 'block-1', ['Block text'], null, 'fr-fr');
        $this->assertSame('not_write_enabled', $client->flushPendingRegistrations()['reason'], 'control: the queue was dropped');

        $this->http->setResponse('GET', 'authorize-project/project-id', [
            'data' => ['key_type' => 'write', 'write_enabled' => true, 'base_locale' => 'en-us'],
        ]);
        $client->authorize(true);
        $client->translate('Sent phrase', null, 'UI');
        $this->assertSame(1, $client->flushPendingRegistrations()['phrases'], 'control: the later flush registered');

        $this->assertSame(0, $this->cache->entries[self::KEY]['fetched_at'], 'control: its own catalog is due');
        $this->assertSame((int) $this->clock->now, $this->cache->entries['catalog_project-id_fr-fr_icu']['fetched_at']);
    }

    /**
     * A page and a server message mark the catalog they were read in.
     */
    public function testAPageAndAMessageLeaveTheCatalogTheyWereReadInDue(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $client = $this->request([], 'es-es');
        $client->getTranslations('es-es');

        (new PageTranslator($client, $client->getTranslatableAttributes()))->translate('<html><body><p>Brand new page text</p></body></html>', 'fr-fr', 'UI');
        $client->translateMessage(['template' => 'A server template', 'message' => 'A server template'], 'de-de');

        $result = $client->flushPendingRegistrations();
        $this->assertGreaterThan(1, $result['phrases'] + $result['content_blocks'], 'control: both were sent');

        $this->assertSame(0, $this->cache->entries['catalog_project-id_fr-fr_icu']['fetched_at']);
        $this->assertSame(0, $this->cache->entries['catalog_project-id_de-de_icu']['fetched_at']);
        $this->assertSame((int) $this->clock->now, $this->cache->entries[self::KEY]['fetched_at'], 'a catalog nothing was missed in stays fresh');
    }

    /**
     * A request's catalog is read from the cache or the API however many
     * misses were queued before its first read: a queued miss is noted only
     * in a catalog the request already holds.
     *
     * @dataProvider queuedBeforeTheReadProvider
     */
    public function testAMissQueuedBeforeTheRequestsCatalogIsReadLeavesItToBeRead(callable $queue): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $client = $this->request([], 'es-es');
        $queue($client);

        $this->assertSame('Hola', $client->translate('Hello', null, 'UI'));
        $this->assertSame('Hola', $client->translate('Hello', 'fr-fr', 'UI'), 'and a catalog named at the queue');

        $client->flushPendingRegistrations();
        $this->assertNotContains('Hello', $this->registered(), 'what the catalog holds is not registered again');
    }

    public function queuedBeforeTheReadProvider()
    {
        return [
            'a miss in another locale' => [function (Client $client) {
                $client->translate('New phrase', 'fr-fr', 'UI');
            }],
            'a miss in another locale after a flush' => [function (Client $client) {
                $client->translate('Hello', null, 'UI');
                $client->translate('First', null, 'UI');
                $client->flushPendingRegistrations();
                $client->translate('New phrase', 'fr-fr', 'UI');
            }],
            'a phrase queued with no locale named' => [function (Client $client) {
                $client->queuePhraseForRegistration('New phrase', 'UI');
            }],
            'a phrase queued against a locale not read' => [function (Client $client) {
                $client->queuePhraseForRegistration('New phrase', 'UI', null, 'fr-fr');
            }],
            'a content block queued with no locale named' => [function (Client $client) {
                $client->queueContentBlockForRegistration('<p>Block text</p>', 'UI', 'block-1', ['Block text']);
            }],
            'a content block queued against a locale not read' => [function (Client $client) {
                $client->queueContentBlockForRegistration('<p>Block text</p>', 'UI', 'block-1', ['Block text'], null, 'fr-fr');
            }],
        ];
    }

    /**
     * A queued miss is noted in the catalog it was read in, where a later
     * read in the request finds it.
     */
    public function testAQueuedMissIsNotedInTheCatalogItWasReadIn(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $client = $this->request([], 'es-es');
        $client->getTranslations('es-es');
        $client->translate('New phrase', 'fr-fr', 'UI');

        $this->assertSame(['UI' => ['Hello' => 'Hola', 'New phrase' => '']], $client->getTranslations('fr-fr'));
        $this->assertSame(['UI' => ['Hello' => 'Hola']], $client->getTranslations('es-es'));
    }

    /**
     * A content block is noted there as a phrase is.
     */
    public function testAQueuedContentBlockIsNotedInTheCatalogItWasReadIn(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $client = $this->request([], 'es-es');
        $client->getTranslations('es-es');
        $client->getTranslations('fr-fr');
        $client->queueContentBlockForRegistration('<p>Block text</p>', 'UI', 'block-1', ['Block text'], null, 'fr-fr');

        $this->assertSame(['UI' => ['Hello' => 'Hola', 'block-1' => ['Block text' => '']]], $client->getTranslations('fr-fr'));
        $this->assertSame(['UI' => ['Hello' => 'Hola']], $client->getTranslations('es-es'));
    }

    /**
     * A miss queued with no locale named was read in the request's own, and a
     * locale is the same catalog however it is spelled.
     *
     * @dataProvider queuedLocaleProvider
     */
    public function testAMissQueuedDirectlyLeavesItsCatalogDue($named, $key): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $client = $this->request([], 'es-es');
        $client->getTranslations('es-es');
        $client->getTranslations('fr-fr');
        $client->queuePhraseForRegistration('New phrase', 'UI', null, $named);
        $client->queuePhraseForRegistration('New phrase', 'UI', null, $named);

        $locale = substr($key, strlen('catalog_project-id_'), 5);
        $this->assertSame('', $client->getTranslations($locale)['UI']['New phrase'], 'noted in that catalog');

        $client->flushPendingRegistrations();
        $this->assertSame(0, $this->cache->entries[$key]['fetched_at']);
    }

    public function queuedLocaleProvider()
    {
        return [
            'no locale named' => [null, self::KEY],
            'a locale as the SDK spells it' => ['fr-fr', 'catalog_project-id_fr-fr_icu'],
            'a locale spelled another way' => ['fr_FR', 'catalog_project-id_fr-fr_icu'],
        ];
    }

    /**
     * A catalog is marked for the misses a flush sent, not for those an
     * earlier flush sent or the request gave up.
     *
     * @dataProvider missesNoLongerQueuedProvider
     */
    public function testAFlushLeavesFreshTheCatalogOfAMissItDidNotSend(callable $end): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $client = $this->request([], 'es-es');
        $client->translate('New phrase', 'fr-fr', 'UI');
        $end($client);

        $client->setLocale('es-es');
        $client->translate('Hello', 'fr-fr', 'UI');
        $fresh = $this->cache->entries['catalog_project-id_fr-fr_icu']['fetched_at'];
        $this->assertGreaterThan(0, $fresh, 'control: read again, the catalog is fresh');

        $client->translate('Another phrase', null, 'UI');
        $this->assertSame(1, $client->flushPendingRegistrations()['phrases']);

        $this->assertSame(0, $this->cache->entries[self::KEY]['fetched_at'], 'control: the catalog it was read in is due');
        $this->assertSame($fresh, $this->cache->entries['catalog_project-id_fr-fr_icu']['fetched_at']);
    }

    public function missesNoLongerQueuedProvider()
    {
        return [
            'sent by an earlier flush' => [function (Client $client) {
                $client->flushPendingRegistrations();
            }],
            'dropped at the request boundary' => [function (Client $client) {
                $client->resetRequestState();
            }],
            'cleared from the queue' => [function (Client $client) {
                $client->clearPendingRegistrations();
            }],
        ];
    }

    /**
     * A phrase cut short is still held back when the whole one is only
     * queued, with no catalog read in the request.
     */
    public function testATruncatedPhraseIsHeldBackWhenTheWholeOneIsOnlyQueued(): void
    {
        $client = $this->request([], 'es-es');
        $client->queuePhraseForRegistration('Read the whole story of the harbour', 'UI');
        $client->queuePhraseForRegistration('Read the whole story…', 'UI');
        $client->queuePhraseForRegistration('Read the whole story…', 'Other');

        $this->assertSame(
            ['UI::Read the whole story of the harbour', 'Other::Read the whole story…'],
            array_keys($client->getPendingPhrases())
        );
    }

    /**
     * Serve a catalog that holds a phrase from the moment it is registered,
     * under a new ETag, as the API does.
     *
     * @param string $phrase
     * @return void
     */
    private function serveCatalogThatGains($phrase)
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $this->http->answerWith('POST', 'translatable-items', function () use ($phrase) {
            $this->http->serveCatalog(['UI' => ['Hello' => 'Hola', $phrase => '']], 'W/"two"');

            return ['status' => true];
        });
    }

    public function cacheFailureProvider()
    {
        return ['the read fails' => ['get'], 'the write fails' => ['set']];
    }

    public function localeSpellingProvider()
    {
        return ['canonical' => ['es-es'], 'region in capitals' => ['es-ES'], 'underscore' => ['es_ES']];
    }

    /**
     * A 304 to a read that named nothing is not an answer the SDK can use:
     * there is no catalog to keep. It fails as any failed fetch does, and
     * nothing is cached.
     */
    public function testANotModifiedAnswerToAReadThatNamedNothingIsAFailedFetch(): void
    {
        $this->http->answerWith('GET', 'translations', function () {
            return ['status' => 304, 'headers' => ['ETag' => 'W/"one"'], 'data' => []];
        });

        $this->assertSame('Hello', $this->request()->translate('Hello', null, 'UI'));
        $this->assertCount(1, $this->catalogReads(), 'control: the API was asked');
        $this->assertArrayNotHasKey(self::KEY, $this->cache->entries);
    }

    /**
     * A 304 names the catalog's current ETag. When it differs from the one
     * sent - a proxy's `-gzip` suffix dropped, a weak form of a strong one -
     * the one the answer carries is kept.
     */
    public function testTheETagANotModifiedAnswerCarriesIsTheOneKept(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one-gzip"');
        $this->request()->translate('Hello', null, 'UI');

        $this->http->answerWith('GET', 'translations', function () {
            return ['status' => 304, 'headers' => ['ETag' => 'W/"one"'], 'data' => []];
        });
        $this->clock->now += self::TTL;
        $this->assertSame('Hola', $this->request()->translate('Hello', null, 'UI'));
        $this->assertSame('W/"one"', $this->cache->entries[self::KEY]['etag']);

        $this->http->answerWith('GET', 'translations', function () {
            return ['status' => 304, 'headers' => [], 'data' => []];
        });
        $this->clock->now += self::TTL;
        $this->assertSame('Hola', $this->request()->translate('Hello', null, 'UI'));
        $this->assertSame('W/"one"', $this->cache->entries[self::KEY]['etag'], 'a 304 without one leaves the ETag held');
    }

    /**
     * A read that bypasses the cache is a download in full: it names nothing
     * and leaves the entry alone.
     */
    public function testAReadThatBypassesTheCacheNamesNothing(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $this->request()->translate('Hello', null, 'UI');
        $held = $this->cache->entries[self::KEY];
        $writes = $this->cache->writes;

        $this->clock->now += self::TTL;
        $this->assertSame(['UI' => ['Hello' => 'Hola']], $this->request()->getTranslations('es-es', false));

        $this->assertArrayNotHasKey('if_none_match', $this->catalogReads()[1]);
        $this->assertSame($held, $this->cache->entries[self::KEY]);
        $this->assertSame($writes, $this->cache->writes);
    }

    public function testClearingALocalesCacheRemovesItsCatalog(): void
    {
        $this->http->serveCatalog(['UI' => ['Hello' => 'Hola']], 'W/"one"');
        $client = $this->request();
        $client->translate('Hello', null, 'UI');
        $this->assertArrayHasKey(self::KEY, $this->cache->entries, 'control: the catalog is held');

        $client->clearCache('es-es');

        $this->assertArrayNotHasKey(self::KEY, $this->cache->entries);
        $this->request()->translate('Hello', null, 'UI');
        $this->assertArrayNotHasKey('if_none_match', $this->catalogReads()[1], 'with nothing held, nothing is named');
    }
}
