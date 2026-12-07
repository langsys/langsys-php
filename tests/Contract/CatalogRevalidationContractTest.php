<?php

namespace Langsys\SDK\Tests\Contract;

use Langsys\SDK\Client;
use Langsys\SDK\Tests\Mock\ArrayCache;

/**
 * CACHE-3 against the SDK test clone: a catalog due for refresh is asked
 * about by its ETag, a 304 keeps the catalog held, and a change in the API
 * is downloaded.
 *
 * A 304 and a download both render the translation, so the copy held is
 * marked before the refresh: what a lookup renders afterwards shows which of
 * the two the API answered. Each `request()` is a new Client on one shared
 * cache and one clock, as two requests on one host are.
 */
class CatalogRevalidationContractTest extends ContractTestCase
{
    const TTL = 3600;

    protected static $seed = 'catalog-revalidation';

    /** @var ArrayCache */
    private $cache;

    /** @var \stdClass */
    private $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cache = new ArrayCache();
        $this->clock = new \stdClass();
        $this->clock->now = (float) time();
    }

    private function request(World $world)
    {
        $client = new class ($world->key('write'), $world->project(), ['api_url' => self::$baseUrl, 'cache' => $this->cache, 'cache_ttl' => self::TTL]) extends Client {
            /** @var \stdClass */
            public $clock;

            protected function currentTime()
            {
                return $this->clock->now;
            }
        };
        $client->clock = $this->clock;
        $client->setLocale('es-es');

        return $client;
    }

    private function key(World $world)
    {
        return 'catalog_' . $world->project() . '_es-es_icu';
    }

    /**
     * Fetch the world's catalog, check the API sent an ETag with it, and mark
     * the copy held.
     */
    private function fetchAndMark(World $world)
    {
        $this->assertSame('Hola', $this->request($world)->translate('Hello'), 'the first read downloads the catalog');

        $key = $this->key($world);
        $this->assertArrayHasKey($key, $this->cache->entries, 'the catalog is held');
        $this->assertNotNull($this->cache->entries[$key]['etag'], 'the clone answers a catalog with an ETag');

        $marked = 0;
        foreach ($this->cache->entries[$key]['catalog'] as $category => $phrases) {
            if (isset($phrases['Hello'])) {
                $this->cache->entries[$key]['catalog'][$category]['Hello'] = 'Hola (held)';
                $marked++;
            }
        }
        $this->assertSame(1, $marked, 'the held copy is marked');
    }

    /**
     * Save a translation of the world's phrase as the project's owner does.
     */
    private function translateAsOwner(World $world, $phrase, $translation)
    {
        $rows = $this->asUser($world, '/translations/data?' . http_build_query(['project_id' => $world->project(), 'locale' => 'es-es']));
        $id = null;
        foreach (isset($rows['body']['data']) && is_array($rows['body']['data']) ? $rows['body']['data'] : [] as $items) {
            foreach (is_array($items) ? $items : [] as $row) {
                if (isset($row['phrase']) && $row['phrase'] === $phrase) {
                    $id = $row['id'];
                }
            }
        }
        $this->assertNotNull($id, "the owner's rows hold \"$phrase\"");

        $saved = $this->asUser($world, '/translations/' . rawurlencode($id), ['method' => 'PATCH', 'body' => ['locale' => 'es-es', 'translation' => $translation]]);
        $this->assertSame(200, $saved['status'], 'the owner saves a translation: ' . json_encode($saved['body']));
    }

    public function testACatalogDueForRefreshIsAnsweredNotModifiedAndTheOneHeldIsKept(): void
    {
        $world = $this->world('hello');
        $this->fetchAndMark($world);
        $fetchedAt = $this->cache->entries[$this->key($world)]['fetched_at'];

        $this->clock->now += self::TTL - 1;
        $this->assertSame('Hola (held)', $this->request($world)->translate('Hello'), 'control: fresh, the held copy serves');

        $this->clock->now += 1;
        $this->assertSame('Hola (held)', $this->request($world)->translate('Hello'), 'a download would have rendered Hola: the API answered 304 and the held catalog was kept');
        $this->assertSame($fetchedAt + self::TTL, $this->cache->entries[$this->key($world)]['fetched_at'], 'the 304 restarted its freshness, so the API was asked');
    }

    public function testATranslationChangedInTheApiIsDownloaded(): void
    {
        $world = $this->world('hello');
        $this->fetchAndMark($world);

        $this->translateAsOwner($world, 'Hello', 'Buenas');

        $this->clock->now += self::TTL;
        $this->assertSame('Buenas', $this->request($world)->translate('Hello'), 'the ETag held no longer names the catalog, so the API answers the new one');

        $this->clock->now += self::TTL;
        $this->cache->entries[$this->key($world)]['catalog'] = ['__uncategorized__' => ['Hello' => 'Buenas (held)']];
        $this->assertSame('Buenas (held)', $this->request($world)->translate('Hello'), 'and the new catalog is revalidated by its own ETag');
    }

    /**
     * Control: an ETag is named only for a catalog held whole. With the ETag
     * held and its catalog gone, naming it would be answered 304 and leave
     * nothing to render.
     */
    public function testAnETagWithoutItsCatalogIsNotNamed(): void
    {
        $world = $this->world('hello');
        $this->fetchAndMark($world);
        $etag = $this->cache->entries[$this->key($world)]['etag'];

        $this->cache->entries[$this->key($world)] = ['etag' => $etag, 'fetched_at' => (int) $this->clock->now];
        $this->clock->now += self::TTL;

        $this->assertSame('Hola', $this->request($world)->translate('Hello'), 'named, the ETag would have been answered 304 with nothing to render');
        $this->assertSame($etag, $this->cache->entries[$this->key($world)]['etag'], 'control: that ETag still names the catalog');
    }

    /**
     * After a 304 the request writes as the API decides for it: the write key
     * registers a miss, read from the catalog the API then serves.
     */
    public function testAfterANotModifiedAnswerAWriterStillRegisters(): void
    {
        $world = $this->world('hello');
        $this->fetchAndMark($world);

        $this->clock->now += self::TTL;
        $client = $this->request($world);
        $this->assertSame('Hola (held)', $client->translate('Hello'), 'control: the catalog was revalidated with a 304');
        $client->translate('Not in the catalog yet');
        $client->flushPendingRegistrations();

        $this->assertContains('Not in the catalog yet', self::anyPhrase($this->held($world->key('write'), $world->project(), 'es-es')));
    }

    /**
     * A refresh the API refuses leaves the held catalog serving (CACHE-2),
     * and a miss against it registers nothing (WIRE-4), though the key writes.
     */
    public function testARefusedRefreshKeepsServingTheCatalogHeld(): void
    {
        $world = $this->world('hello');
        $this->fetchAndMark($world);
        $this->update($world, ['faults' => [['method' => 'GET', 'path' => '/translations', 'status' => 500, 'times' => 1]]]);

        $this->clock->now += self::TTL;
        $client = $this->request($world);
        $this->assertSame('Hola (held)', $client->translate('Hello'));

        $client->translate('Missed while the refresh failed');
        $this->assertSame('catalog_unavailable', $client->flushPendingRegistrations()['reason']);
        $this->assertNotContains('Missed while the refresh failed', self::anyPhrase($this->held($world->key('write'), $world->project(), 'es-es')));

        // The next request on the same long-lived Client, after the window:
        // the fault is spent, so only a refresh that was refused explains it.
        $this->translateAsOwner($world, 'Hello', 'Buenas');
        $client->resetRequestState();
        $client->setLocale('es-es');
        $this->clock->now += 2.5;
        $this->assertSame('Hola (held)', $client->translate('Hello'), 'inside the window nothing is asked');

        $client->resetRequestState();
        $client->setLocale('es-es');
        $this->clock->now += 0.5;
        $this->assertSame('Buenas', $client->translate('Hello'), 'after the window the refresh is tried again');
    }

    /**
     * The phrases the catalog held in the cache lists, under any category.
     *
     * @return string[]
     */
    private function phrasesHeld(World $world)
    {
        $phrases = [];
        foreach ($this->cache->entries[$this->key($world)]['catalog'] as $entries) {
            foreach ($entries as $name => $value) {
                if (!is_array($value)) {
                    $phrases[] = (string) $name;
                }
            }
        }

        return $phrases;
    }

    /**
     * After a registration the catalog held is due at once and keeps its
     * ETag. The API's catalog now lists the phrase, so the ETag no longer
     * names it: the next request, with no time passed, is answered in full.
     */
    public function testAfterARegistrationTheNextRequestDownloadsTheChangedCatalog(): void
    {
        $world = $this->world('hello');
        $this->fetchAndMark($world);
        $etag = $this->cache->entries[$this->key($world)]['etag'];

        $client = $this->request($world);
        $client->translate('Registered just now');
        $this->assertTrue($client->flushPendingRegistrations()['success']);
        $this->assertSame($etag, $this->cache->entries[$this->key($world)]['etag'], 'the catalog is still held, with its ETag');
        $this->assertNotContains('Registered just now', $this->phrasesHeld($world), 'control: the copy held is the one from before');

        $this->assertSame('Hola', $this->request($world)->translate('Hello'), 'the copy held was replaced');
        $this->assertNotSame($etag, $this->cache->entries[$this->key($world)]['etag']);
        $this->assertContains('Registered just now', $this->phrasesHeld($world));
    }

    /**
     * When the read after a registration is refused, the catalog held keeps
     * serving (CACHE-2).
     */
    public function testAfterARegistrationARefusedRefreshStillServesTheCatalogHeld(): void
    {
        $world = $this->world('hello');
        $this->fetchAndMark($world);

        $client = $this->request($world);
        $client->translate('Registered just now');
        $this->assertTrue($client->flushPendingRegistrations()['success']);

        $this->update($world, ['faults' => [['method' => 'GET', 'path' => '/translations', 'status' => 500, 'times' => 1]]]);
        $next = $this->request($world);
        $this->assertSame('Hola (held)', $next->translate('Hello'));

        // The refresh was asked for and refused: a catalog still fresh would
        // have decided this miss and sent it.
        $next->translate('Missed while the refresh is refused');
        $this->assertSame('catalog_unavailable', $next->flushPendingRegistrations()['reason']);
    }
}
