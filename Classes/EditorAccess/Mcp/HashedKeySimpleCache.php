<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\Mcp;

use Psr\SimpleCache\CacheInterface;

/**
 * PSR-16 decorator for Flow's SimpleCache, whose keys may only contain `[a-zA-Z0-9_.]` (at most 64): the SDK's
 * session keys (`mcp-` + UUID) are stored under their SHA-1. Sessions are only ever read by their exact key.
 */
final class HashedKeySimpleCache implements CacheInterface
{
    public function __construct(private readonly CacheInterface $inner)
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->inner->get(self::key($key), $default);
    }

    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
    {
        return $this->inner->set(self::key($key), $value, $ttl);
    }

    public function delete(string $key): bool
    {
        return $this->inner->delete(self::key($key));
    }

    public function clear(): bool
    {
        return $this->inner->clear();
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $result = [];
        foreach ($keys as $key) {
            $result[$key] = $this->get($key, $default);
        }
        return $result;
    }

    public function setMultiple(iterable $values, null|int|\DateInterval $ttl = null): bool
    {
        $success = true;
        foreach ($values as $key => $value) {
            $success = $this->set((string)$key, $value, $ttl) && $success;
        }
        return $success;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        $success = true;
        foreach ($keys as $key) {
            $success = $this->delete($key) && $success;
        }
        return $success;
    }

    public function has(string $key): bool
    {
        return $this->inner->has(self::key($key));
    }

    private static function key(string $key): string
    {
        return sha1($key);
    }
}
