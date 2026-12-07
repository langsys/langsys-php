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

    public function get($key)
    {
        return array_key_exists($key, $this->entries) ? $this->entries[$key] : null;
    }

    public function set($key, $value, $ttl = null)
    {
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
}
