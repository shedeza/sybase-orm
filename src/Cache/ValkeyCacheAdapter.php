<?php

declare(strict_types=1);

namespace SybaseORM\Cache;

use Predis\ClientInterface;

/**
 * Second-level cache adapter backed by a Valkey connection via Predis.
 *
 * Wraps a Predis\ClientInterface instance and serializes values using JSON for storage.
 * JSON is preferred over PHP serialize() to prevent PHP Object Injection
 * attacks if the cache server is compromised.
 */
final class ValkeyCacheAdapter implements SecondLevelCacheInterface
{
    private ClientInterface $client;
    private string $prefix;

    /** @var list<class-string> Allowed classes for deserialization fallback */
    private array $allowedClasses;

    /**
     * @param ClientInterface $client Predis client connected to Valkey
     * @param string $prefix Key prefix for namespacing
     * @param list<class-string> $allowedClasses Classes allowed during legacy unserialize fallback
     */
    public function __construct(ClientInterface $client, string $prefix = 'sybase_orm:', array $allowedClasses = [])
    {
        $this->client = $client;
        $this->prefix = $prefix;
        $this->allowedClasses = $allowedClasses;
    }

    public function get(string $key): mixed
    {
        $value = $this->client->get($this->prefix . $key);

        if ($value === null) {
            return null;
        }

        // Try JSON decode first (secure format)
        $decoded = json_decode($value, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $decoded;
        }

        // Fallback: legacy serialized data with restricted allowed classes
        $result = @unserialize($value, ['allowed_classes' => $this->allowedClasses]);

        if ($result === false && $value !== serialize(false)) {
            // Deserialization failed — corrupted or tampered data
            return null;
        }

        return $result;
    }

    public function put(string $key, mixed $value, ?int $ttl = null): void
    {
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);

        if ($encoded === false) {
            // Fallback to serialize only if JSON encoding fails (e.g. objects with circular refs)
            $encoded = serialize($value);
        }

        $prefixedKey = $this->prefix . $key;

        if ($ttl !== null) {
            $this->client->setex($prefixedKey, $ttl, $encoded);
        } else {
            $this->client->set($prefixedKey, $encoded);
        }
    }

    public function delete(string $key): void
    {
        $this->client->del([$this->prefix . $key]);
    }

    public function has(string $key): bool
    {
        return (bool) $this->client->exists($this->prefix . $key);
    }

    public function clear(): void
    {
        // Use SCAN to find and delete only keys with our prefix
        $cursor = 0;
        do {
            /** @var array{0: string|int, 1: list<string>} $result */
            $result = $this->client->scan($cursor, [
                'MATCH' => $this->prefix . '*',
                'COUNT' => 1000,
            ]);
            $cursor = (int) $result[0];
            $keys = $result[1];
            if ($keys !== []) {
                $this->client->del($keys);
            }
        } while ($cursor !== 0);
    }
}
