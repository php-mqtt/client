<?php

declare(strict_types=1);

namespace Tests\Helpers;

use PhpMqtt\Client\Exceptions\RepositoryException;

/**
 * Redis availability, connection and key-cleanup helpers for Redis repository tests.
 *
 * @package Tests\Helpers
 */
trait RedisTestHelpers
{
    /**
     * Returns the Redis host used by the tests (`MQTT_REDIS_HOST`, default `127.0.0.1`).
     */
    protected function redisHost(): string
    {
        $host = getenv('MQTT_REDIS_HOST');

        return is_string($host) && $host !== '' ? $host : '127.0.0.1';
    }

    /**
     * Returns the Redis port used by the tests (`MQTT_REDIS_PORT`, default `6379`).
     */
    protected function redisPort(): int
    {
        $port = getenv('MQTT_REDIS_PORT');

        return is_string($port) && $port !== '' ? (int) $port : 6379;
    }

    /**
     * Creates a fresh connected Redis client for the configured test server.
     */
    protected function createRedisConnection(): object
    {
        if (!extension_loaded('redis')) {
            throw new RepositoryException('The redis extension is not loaded.');
        }

        $connection = new \Redis();
        $connected  = $connection->connect($this->redisHost(), $this->redisPort(), 1.0);

        if (!$connected) {
            throw new RepositoryException(sprintf(
                'Could not connect to Redis at %s:%d.',
                $this->redisHost(),
                $this->redisPort()
            ));
        }

        return $connection;
    }

    /**
     * Skips the current test with a clear message when Redis or the redis extension is unavailable.
     */
    protected function requireRedis(): void
    {
        if (!extension_loaded('redis')) {
            $this->markTestSkipped('The redis extension is required for Redis repository tests.');
        }

        try {
            $connection = $this->createRedisConnection();
            $connection->ping();
        } catch (\Throwable $exception) {
            $this->markTestSkipped(sprintf(
                'Redis is not available for Redis repository tests at %s:%d: %s',
                $this->redisHost(),
                $this->redisPort(),
                $exception->getMessage()
            ));
        }
    }

    /**
     * Creates a unique Redis key prefix for one test so tests never interfere with each other.
     */
    protected function uniqueRedisPrefix(): string
    {
        return 'php-mqtt:test:' . bin2hex(random_bytes(8)) . ':';
    }

    /**
     * Deletes all Redis keys below one test key prefix.
     */
    protected function clearRedisPrefix(string $prefix): void
    {
        if (!extension_loaded('redis')) {
            return;
        }

        try {
            $connection = $this->createRedisConnection();
            $iterator   = null;
            $pattern    = str_replace(
                ['\\', '*', '?', '[', ']'],
                ['\\\\', '\\*', '\\?', '\\[', '\\]'],
                $prefix
            ) . '*';

            do {
                $keys = $connection->scan($iterator, $pattern, 1000);

                if (is_array($keys)) {
                    $matched = [];

                    foreach ($keys as $key) {
                        if (str_starts_with((string) $key, $prefix)) {
                            $matched[] = (string) $key;
                        }
                    }

                    if ($matched !== []) {
                        $connection->del($matched);
                    }
                }
            } while (is_int($iterator) && $iterator > 0);
        } catch (\Throwable) {
            // Best-effort cleanup only; individual tests use unique prefixes in the first place.
        }
    }
}
