<?php

namespace Langsys\SDK\Tests\Mock;

use Langsys\SDK\Cache\CacheInterface;

/**
 * A cache held in memory, shared by the Clients a test gives it to as two
 * requests on one host share a file or Redis cache. Nothing expires: `ttls`
 * records the lifetime each entry was written with.
 */
class ArrayCache implements CacheInterface
{
    /** @var array<string, mixed> */
    public $entries = [];

    /** @var array<string, int|null> The $ttl each key was last set with; null when none was passed */
    public $ttls = [];

    /** @var int */
    public $writes = 0;

    /** @var string[] The methods, of `get` and `set`, that fail with an \Error, as a driver whose store went away does */
    public $refuses = [];

    public function get($key)
    {
        $this->refuse('get');

        return array_key_exists($key, $this->entries) ? $this->entries[$key] : null;
    }

    public function set($key, $value, $ttl = null)
    {
        $this->refuse('set');

        $this->entries[$key] = $value;
        $this->ttls[$key] = $ttl;
        $this->writes++;

        return true;
    }

    public function has($key)
    {
        return array_key_exists($key, $this->entries);
    }

    public function delete($key)
    {
        unset($this->entries[$key], $this->ttls[$key]);

        return true;
    }

    public function clear()
    {
        $this->entries = [];
        $this->ttls = [];

        return true;
    }

    private function refuse($method)
    {
        if (in_array($method, $this->refuses, true)) {
            throw new \TypeError('an \Error from the cache, not an \Exception');
        }
    }
}
