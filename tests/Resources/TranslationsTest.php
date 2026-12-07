<?php

namespace Langsys\SDK\Tests\Resources;

use Langsys\SDK\Exception\LangsysException;
use Langsys\SDK\Resources\Translations;
use Langsys\SDK\Tests\Mock\MockHttpClient;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the Translations resource.
 */
class TranslationsTest extends TestCase
{
    /**
     * @var MockHttpClient
     */
    protected $http;

    /**
     * @var Translations
     */
    protected $translations;

    protected function setUp(): void
    {
        $this->http = new MockHttpClient();
        $this->translations = new Translations($this->http, 'test-project-id');
    }

    public function testGetFlat()
    {
        $expectedResponse = [
            'status' => true,
            'words' => 100,
            'untranslated' => 10,
            'data' => [
                'UI' => [
                    'Home' => 'Inicio',
                    'About' => 'Acerca de',
                ],
            ],
        ];

        $this->http->setResponse('GET', 'translations', $expectedResponse);

        $result = $this->translations->getFlat('es-es');

        $this->assertEquals($expectedResponse, $result);

        $request = $this->http->getLastRequest();
        $this->assertEquals('GET', $request['method']);
        $this->assertEquals('translations', $request['endpoint']);
        $this->assertEquals('test-project-id', $request['params']['project_id']);
        $this->assertEquals('es-es', $request['params']['locale']);
        $this->assertEquals('flat', $request['params']['format']);
    }

    public function testGetData()
    {
        $expectedResponse = [
            'status' => true,
            'data' => [
                'UI' => [
                    ['phrase' => 'Home', 'translation' => 'Inicio'],
                ],
            ],
        ];

        $this->http->setResponse('GET', 'translations/data', $expectedResponse);

        $result = $this->translations->getData('es-es');

        $this->assertEquals($expectedResponse, $result);

        $request = $this->http->getLastRequest();
        $this->assertEquals('translations/data', $request['endpoint']);
    }

    public function testGetTranslationMap()
    {
        $response = [
            'status' => true,
            'data' => [
                'UI' => [
                    'Home' => 'Inicio',
                    'About' => 'Acerca de',
                ],
                '__uncategorized__' => [
                    'Welcome' => 'Bienvenido',
                ],
            ],
        ];

        $this->http->setResponse('GET', 'translations', $response);

        $result = $this->translations->getTranslationMap('es-es');

        $this->assertEquals($response['data'], $result);
    }

    /**
     * A response with no `data` key is rejected, not read as an empty catalog.
     *
     * This test previously asserted the opposite - that the absent key yields
     * [] - which is what let an empty-bodied 2xx from a proxy blank a project's
     * translations for the whole cache TTL. The backend never omits `data`:
     * every translations response goes through resourceResponse(), which
     * assigns it unconditionally, so an empty catalog arrives WITH the key.
     */
    public function testGetTranslationMapRejectsAResponseWithNoDataKey()
    {
        $this->http->setResponse('GET', 'translations', ['status' => true]);

        $this->expectException(LangsysException::class);
        $this->translations->getTranslationMap('es-es');
    }

    /**
     * The shape the backend actually sends for a project with no translations:
     * the key is present and empty. That IS an empty catalog and is returned as
     * one, so it can be cached normally.
     */
    public function testGetTranslationMapAcceptsAnEmptyCatalogWithTheKeyPresent()
    {
        $this->http->setResponse('GET', 'translations', ['status' => true, 'data' => []]);

        $this->assertSame([], $this->translations->getTranslationMap('es-es'));
    }

    /**
     * CACHE-3: the catalog comes back with the ETag it arrived with, and the
     * read is the flat catalog read, with nothing named when nothing is held.
     */
    public function testGetCatalogAnswersTheCatalogAndItsETag()
    {
        $this->http->serveCatalog(['UI' => ['Home' => 'Inicio']], 'W/"one"');

        $this->assertSame(
            ['not_modified' => false, 'catalog' => ['UI' => ['Home' => 'Inicio']], 'etag' => 'W/"one"'],
            $this->translations->getCatalog('es_ES')
        );
        $this->assertSame(
            ['method' => 'GET', 'endpoint' => 'translations', 'params' => ['project_id' => 'test-project-id', 'locale' => 'es-es', 'format' => 'flat']],
            $this->http->getLastRequest()
        );
    }

    public function testGetCatalogAnswersNoETagWhenTheApiSendsNone()
    {
        $this->http->serveCatalog(['UI' => ['Home' => 'Inicio']], null);

        $this->assertSame(
            ['not_modified' => false, 'catalog' => ['UI' => ['Home' => 'Inicio']], 'etag' => null],
            $this->translations->getCatalog('es-es', 'W/"held"')
        );
        $this->assertSame('W/"held"', $this->http->getLastRequest()['if_none_match'], 'control: the held ETag was named');
    }

    public function testGetCatalogReadsANotModifiedAnswer()
    {
        $this->http->serveCatalog(['UI' => ['Home' => 'Inicio']], 'W/"one"');

        $this->assertSame(
            ['not_modified' => true, 'catalog' => null, 'etag' => 'W/"one"'],
            $this->translations->getCatalog('es-es', 'W/"one"')
        );
        $this->assertSame('W/"one"', $this->http->getLastRequest()['if_none_match']);
    }

    /**
     * A 304 to a read that named nothing keeps no catalog: it is refused, as
     * an answer that is not a catalog is.
     *
     * @dataProvider namesNothingProvider
     */
    public function testGetCatalogRefusesANotModifiedAnswerToAReadThatNamedNothing($etag)
    {
        $this->http->answerWith('GET', 'translations', function () {
            return ['status' => 304, 'headers' => ['ETag' => 'W/"one"'], 'data' => []];
        });

        $this->expectException(LangsysException::class);
        $this->expectExceptionMessage('named no catalog');
        $this->translations->getCatalog('es-es', $etag);
    }

    public function namesNothingProvider()
    {
        return [
            'no ETag' => [null],
            'a value that is not one, which is never sent' => ["W/\"one\"\r\nX-Injected: 1"],
        ];
    }

    /**
     * Only a value that can be sent back, and stored by any cache, is kept as
     * the catalog's ETag.
     *
     * @dataProvider notAnETagProvider
     */
    public function testGetCatalogKeepsNoETagThatCouldNotBeSentBack($etag)
    {
        $this->http->answerWith('GET', 'translations', function () use ($etag) {
            return ['status' => 200, 'headers' => ['ETag' => $etag], 'data' => ['data' => ['UI' => ['Home' => 'Inicio']]]];
        });

        $answer = $this->translations->getCatalog('es-es');

        $this->assertNull($answer['etag']);
        $this->assertSame(['UI' => ['Home' => 'Inicio']], $answer['catalog'], 'the catalog is still answered');
    }

    public function notAnETagProvider()
    {
        return [
            'longer than any ETag' => [str_repeat('a', 1025)],
            'a byte outside ASCII' => ["W/\"caf\xE9\""],
            'a space' => ['W/"a b"'],
        ];
    }

    /**
     * An answer that is not a catalog is refused whatever its ETag, so it is
     * never cached as one.
     *
     * @dataProvider notACatalogProvider
     */
    public function testGetCatalogRefusesAnAnswerThatIsNotACatalog($data)
    {
        $this->http->answerWith('GET', 'translations', function () use ($data) {
            return ['status' => 200, 'headers' => ['ETag' => 'W/"one"'], 'data' => $data];
        });

        $this->expectException(LangsysException::class);
        $this->translations->getCatalog('es-es');
    }

    public function notACatalogProvider()
    {
        return [
            'no data key' => [['status' => true]],
            'an empty body' => [[]],
            'data is null' => [['data' => null]],
            'data is text' => [['data' => 'not a map']],
            'a category that is not a map' => [['data' => ['UI' => 'Inicio']]],
        ];
    }

    public function testGetAllPhrases()
    {
        $response = [
            'status' => true,
            'data' => [
                'UI' => [
                    'Home' => 'Inicio',
                    'About' => 'Acerca de',
                ],
                '__uncategorized__' => [
                    'Welcome' => 'Bienvenido',
                ],
            ],
        ];

        $this->http->setResponse('GET', 'translations', $response);

        $result = $this->translations->getAllPhrases('es-es');

        $this->assertContains('Home', $result);
        $this->assertContains('About', $result);
        $this->assertContains('Welcome', $result);
        $this->assertCount(3, $result);
    }

    public function testGetAllPhrasesWithContentBlocks()
    {
        $response = [
            'status' => true,
            'data' => [
                'UI' => [
                    'Home' => 'Inicio',
                    'menu-block' => [
                        'Menu' => 'Menú',
                        'Navigation' => 'Navegación',
                    ],
                ],
            ],
        ];

        $this->http->setResponse('GET', 'translations', $response);

        $result = $this->translations->getAllPhrases('es-es');

        $this->assertContains('Home', $result);
        $this->assertContains('Menu', $result);
        $this->assertContains('Navigation', $result);
        $this->assertCount(3, $result);
    }

    public function testGetStats()
    {
        $response = [
            'status' => true,
            'words' => 752,
            'untranslated' => 25,
            'data' => [],
        ];

        $this->http->setResponse('GET', 'translations', $response);

        $result = $this->translations->getStats('es-es');

        $this->assertEquals(752, $result['words']);
        $this->assertEquals(25, $result['untranslated']);
    }

    public function testGetStatsDefaultValues()
    {
        $response = [
            'status' => true,
            'data' => [],
        ];

        $this->http->setResponse('GET', 'translations', $response);

        $result = $this->translations->getStats('es-es');

        $this->assertEquals(0, $result['words']);
        $this->assertEquals(0, $result['untranslated']);
    }
}
