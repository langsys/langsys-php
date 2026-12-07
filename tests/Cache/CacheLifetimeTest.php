<?php

namespace Langsys\SDK\Tests\Cache;

use Langsys\SDK\Cache\FileCache;
use Langsys\SDK\Cache\RedisCache;
use PHPUnit\Framework\TestCase;

/**
 * The built-in cache drivers state the lifetime they give an entry set
 * without one, which the Client reads as how long a catalog stays fresh.
 */
class CacheLifetimeTest extends TestCase
{
    /**
     * @dataProvider lifetimeProvider
     */
    public function testTheFileDriverStatesItsOwnLifetime($given, $stated): void
    {
        $dir = sys_get_temp_dir() . '/langsys-lifetime-' . getmypid() . '-' . mt_rand();
        $cache = new FileCache($dir, $given);

        try {
            $this->assertSame($stated, $cache->getDefaultTtl());
        } finally {
            @rmdir($dir);
        }
    }

    /**
     * Built without its constructor, which needs a Redis server to connect
     * to: the lifetime is read off the driver alone.
     *
     * @dataProvider lifetimeProvider
     */
    public function testTheRedisDriverStatesItsOwnLifetime($given, $stated): void
    {
        $class = new \ReflectionClass(RedisCache::class);
        $cache = $class->newInstanceWithoutConstructor();
        $lifetime = $class->getProperty('defaultTtl');
        $lifetime->setAccessible(true);
        $lifetime->setValue($cache, $given);

        $this->assertSame($stated, $cache->getDefaultTtl());
    }

    public function lifetimeProvider()
    {
        return [
            'seconds' => [120, 120],
            'no end' => [0, 0],
            'seconds read from the environment, as text' => ['900', 900],
        ];
    }
}
