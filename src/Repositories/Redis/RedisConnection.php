<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Repositories\Redis;

use PhpMqtt\Client\Exceptions\RepositoryException;
use PhpMqtt\Client\Exceptions\RepositoryLockedException;

/**
 * Redis command guards, optimistic transactions, Lua execution and key helpers for RedisRepository.
 *
 * @internal
 * @package PhpMqtt\Client\Repositories\Redis
 */
final class RedisConnection
{
    private const CORRUPT_PREFIX = 'Corrupt Redis repository data: ';

    private const CORRUPT_UNEXPECTED_KEY_TYPE = 'key [%s] has unexpected Redis type [%s].';

    private const CORRUPT_STALE_SEQUENCE = 'repository sequence counter is stale.';

    private const MAX_LUA_SAFE_INTEGER = 9007199254740991;

    /** @var \Redis */
    private object $connection;

    private int $watchRetries;

    private int $retryDelayMs;

    /** @var array<string, string> */
    private array $scriptShas = [];

    /**
     * Creates a guarded Redis connection wrapper.
     *
     * @param \Redis $connection A connected Redis client instance.
     *
     * @throws RepositoryException
     */
    public function __construct(object $connection, int $watchRetries, int $retryDelayMs)
    {
        if (!extension_loaded('redis')) {
            throw new RepositoryException('The RedisRepository requires the redis PHP extension (ext-redis) to be installed and enabled.');
        }

        if (!is_a($connection, 'Redis')) {
            throw new RepositoryException('The RedisRepository requires an injected \\Redis connection instance.');
        }

        if (method_exists($connection, 'isConnected') && !$connection->isConnected()) {
            throw new RepositoryException('Redis repository storage error: the injected Redis connection is not connected.');
        }

        $this->connection   = $connection;
        $this->watchRetries = $watchRetries;
        $this->retryDelayMs = $retryDelayMs;
    }

    /**
     * Sets one hash field only when absent, translating Redis errors.
     *
     * @throws RepositoryException
     */
    public function insertHashFieldIfAbsent(string $key, string $field, string $value): bool
    {
        $this->clearLastError();
        $result = $this->guardRedisCommand(
            fn (): mixed => $this->connection->hSetNx($key, $field, $value),
            'HSETNX',
            $key
        );

        if ($result === false) {
            if ($this->currentError() !== null) {
                throw $this->translateRedisError('HSETNX', $key);
            }

            return false;
        }

        return (bool) $result;
    }

    /**
     * Scans Redis keys matching a literal glob pattern and returns all matches.
     *
     * @return list<string>
     * @throws RepositoryException
     */
    public function scanKeys(string $pattern, int $count = 100): array
    {
        $iterator = null;
        $keys     = [];

        do {
            $this->clearLastError();
            $found = $this->guardRedisCommand(
                function () use (&$iterator, $pattern, $count): mixed {
                    return $this->connection->scan($iterator, $pattern, $count);
                },
                'SCAN'
            );

            if ($found === false) {
                throw $this->translateRedisError('SCAN');
            }

            if (is_array($found)) {
                foreach ($found as $key) {
                    $keys[] = (string) $key;
                }
            }
        } while (is_int($iterator) && $iterator > 0);

        return $keys;
    }

    /**
     * Gets a string value from Redis, returning null when the key does not exist.
     *
     * @throws RepositoryException
     */
    public function getStringValue(string $key): ?string
    {
        $this->clearLastError();
        $value = $this->guardRedisCommand(fn (): mixed => $this->connection->get($key), 'GET', $key);

        if (is_string($value)) {
            return $value;
        }

        if ($value === false) {
            if ($this->currentError() !== null) {
                throw $this->translateRedisError('GET', $key);
            }

            return null;
        }

        throw new RepositoryException(sprintf('Corrupt Redis repository data: key [%s] is not a string value.', $key));
    }

    /**
     * Sets a string value only when the key does not exist yet.
     *
     * @throws RepositoryException
     */
    public function setNxStringValue(string $key, string $value): bool
    {
        $this->clearLastError();
        $result = $this->guardRedisCommand(fn (): mixed => $this->connection->setNx($key, $value), 'SETNX', $key);

        if ($result === false) {
            if ($this->currentError() !== null) {
                throw $this->translateRedisError('SETNX', $key);
            }

            return false;
        }

        if (!is_bool($result)) {
            throw new RepositoryException(sprintf('Redis repository storage error: unexpected SETNX result for key [%s].', $key));
        }

        return $result;
    }

    /**
     * Reads all fields of a Redis hash, validating its key type.
     *
     * @return array<string, string>
     * @throws RepositoryException
     */
    public function hGetAllValues(string $key): array
    {
        $this->clearLastError();
        $result = $this->guardRedisCommand(fn (): mixed => $this->connection->hGetAll($key), 'HGETALL', $key);

        if ($result === false) {
            throw $this->translateRedisError('HGETALL', $key);
        }

        if (!is_array($result)) {
            throw new RepositoryException(sprintf('Redis repository storage error: unexpected HGETALL result for key [%s].', $key));
        }

        $fields = [];

        foreach ($result as $field => $value) {
            if (!is_string($value)) {
                throw new RepositoryException(sprintf(
                    'Corrupt Redis repository data: hash key [%s] field [%s] is not a string.',
                    $key,
                    (string) $field
                ));
            }

            $fields[(string) $field] = $value;
        }

        return $fields;
    }

    /**
     * Reads a single hash field, returning null when the key or field does not exist.
     *
     * @throws RepositoryException
     */
    public function hGetValue(string $key, string $field): ?string
    {
        $this->clearLastError();
        $result = $this->guardRedisCommand(fn (): mixed => $this->connection->hGet($key, $field), 'HGET', $key);

        if (is_string($result)) {
            return $result;
        }

        if ($result === false) {
            if ($this->currentError() !== null) {
                throw $this->translateRedisError('HGET', $key);
            }

            return null;
        }

        throw new RepositoryException(sprintf('Corrupt Redis repository data: hash key [%s] field [%s] is not a string.', $key, $field));
    }

    /**
     * Deletes one or more Redis keys atomically.
     *
     * @param string[] $keys
     * @throws RepositoryException
     */
    public function deleteKeys(array $keys): void
    {
        if ($keys === []) {
            return;
        }

        $this->clearLastError();
        $result = $this->guardRedisCommand(fn (): mixed => $this->connection->del($keys), 'DEL', implode(',', $keys));

        if ($result === false) {
            throw $this->translateRedisError('DEL', implode(',', $keys));
        }
    }

    /**
     * Watches the given keys for optimistic transaction execution.
     *
     * @param string[] $keys
     * @throws RepositoryException
     */
    private function watchKeys(array $keys): void
    {
        $this->clearLastError();
        $result = $this->guardRedisCommand(fn (): mixed => $this->connection->watch($keys), 'WATCH', implode(',', $keys));

        if ($result === false) {
            throw $this->translateRedisError('WATCH', implode(',', $keys));
        }
    }

    /**
     * Releases all current WATCH registrations.
     */
    private function unwatchKeys(): void
    {
        $this->connection->unwatch();
    }

    /**
     * Starts a MULTI transaction.
     *
     * @throws RepositoryException
     */
    private function startMulti(): void
    {
        $this->clearLastError();
        $result = $this->guardRedisCommand(fn (): mixed => $this->connection->multi(), 'MULTI');

        if ($result === false) {
            throw $this->translateRedisError('MULTI');
        }
    }

    /**
     * Executes the current MULTI transaction, returning null on a WATCH conflict.
     *
     * @return array<int, mixed>|null
     * @throws RepositoryException
     */
    private function execTransaction(): ?array
    {
        $this->clearLastError();
        $result = $this->guardRedisCommand(fn (): mixed => $this->connection->exec(), 'EXEC');

        if ($result === false) {
            if ($this->currentError() !== null) {
                throw $this->translateRedisError('EXEC');
            }

            return null;
        }

        if (!is_array($result)) {
            throw new RepositoryException('Redis repository storage error: unexpected EXEC result.');
        }

        return $result;
    }

    /**
     * Clears the client's last Redis error string when supported.
     */
    private function clearLastError(): void
    {
        if (method_exists($this->connection, 'clearLastError')) {
            $this->connection->clearLastError();
        }
    }

    /**
     * Returns the client's last Redis error string, when present.
     */
    private function currentError(): ?string
    {
        if (!method_exists($this->connection, 'getLastError')) {
            return null;
        }

        $error = $this->connection->getLastError();

        return is_string($error) && $error !== '' ? $error : null;
    }

    /**
     * Executes a Redis client call and translates client-level failures into repository exceptions.
     *
     * @template T
     * @param callable(): T $command
     * @return T
     * @throws RepositoryException
     */
    public function guardRedisCommand(callable $command, string $operation, string $key = ''): mixed
    {
        try {
            return $command();
        } catch (RepositoryException $exception) {
            throw $exception;
        } catch (\InvalidArgumentException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            $suffix = $key === '' ? '' : sprintf(' for key [%s]', $key);

            throw new RepositoryException(
                sprintf('Redis repository storage error during %s%s: %s', $operation, $suffix, $exception->getMessage()),
                0,
                $exception
            );
        }
    }

    /**
     * Translates the current Redis error into a repository exception.
     */
    private function translateRedisError(string $operation, string $key = ''): RepositoryException
    {
        $error = $this->currentError() ?? 'unknown Redis error';
        $this->clearLastError();
        $suffix = $key === '' ? '' : sprintf(' for key [%s]', $key);

        if (stripos($error, 'WRONGTYPE') !== false) {
            return new RepositoryException(sprintf(
                'Corrupt Redis repository data: unexpected Redis key type during %s%s (%s).',
                $operation,
                $suffix,
                $error
            ));
        }

        return new RepositoryException(sprintf('Redis repository storage error during %s%s: %s', $operation, $suffix, $error));
    }

    /**
     * Returns the Redis type of a key (`none` for a missing key).
     *
     * @throws RepositoryException
     */
    public function keyType(string $key): string
    {
        $this->clearLastError();
        $type = $this->guardRedisCommand(
            fn (): mixed => $this->connection->type($key),
            'TYPE',
            $key
        );

        if ($type === false) {
            if ($this->currentError() !== null) {
                throw $this->translateRedisError('TYPE', $key);
            }

            return 'none';
        }

        if (!is_int($type)) {
            throw new RepositoryException(sprintf('Redis repository storage error: unexpected TYPE result for key [%s].', $key));
        }

        return match ($type) {
            0       => 'none',
            1       => 'string',
            2       => 'set',
            3       => 'list',
            4       => 'zset',
            5       => 'hash',
            6       => 'stream',
            default => 'unknown(' . $type . ')',
        };
    }

    /**
     * Rejects a key that exists with a type other than hash.
     *
     * @throws RepositoryException
     */
    public function assertHashOrMissing(string $key): void
    {
        $type = $this->keyType($key);

        if ($type !== 'none' && $type !== 'hash') {
            throw new RepositoryException(sprintf(
                self::CORRUPT_PREFIX . self::CORRUPT_UNEXPECTED_KEY_TYPE,
                $key,
                $type
            ));
        }
    }

    /**
     * Returns the number of fields in a Redis hash (`0` for a missing key).
     *
     * @throws RepositoryException
     */
    public function hashLength(string $key): int
    {
        $this->clearLastError();
        $result = $this->guardRedisCommand(
            fn (): mixed => $this->connection->hLen($key),
            'HLEN',
            $key
        );

        if ($result === false) {
            if ($this->currentError() !== null) {
                throw $this->translateRedisError('HLEN', $key);
            }

            return 0;
        }

        if (!is_int($result)) {
            throw new RepositoryException(sprintf('Redis repository storage error: unexpected HLEN result for key [%s].', $key));
        }

        return $result;
    }

    /**
     * Rejects a key that exists with a type other than sorted set.
     *
     * @throws RepositoryException
     */
    public function assertSequenceIndexOrMissing(string $key): void
    {
        $type = $this->keyType($key);

        if ($type !== 'none' && $type !== 'zset') {
            throw new RepositoryException(sprintf(
                self::CORRUPT_PREFIX . self::CORRUPT_UNEXPECTED_KEY_TYPE,
                $key,
                $type
            ));
        }
    }

    /**
     * Returns the number of live sequences in the sequence sorted set (`0` for a missing key).
     *
     * @throws RepositoryException
     */
    public function sequenceCount(string $key): int
    {
        $this->clearLastError();
        $result = $this->guardRedisCommand(
            fn (): mixed => $this->connection->zCard($key),
            'ZCARD',
            $key
        );

        if ($result === false) {
            if ($this->currentError() !== null) {
                throw $this->translateRedisError('ZCARD', $key);
            }

            return 0;
        }

        if (!is_int($result)) {
            throw new RepositoryException(sprintf('Redis repository storage error: unexpected ZCARD result for key [%s].', $key));
        }

        return $result;
    }

    /**
     * Returns whether one sequence number is currently registered as live.
     *
     * @throws RepositoryException
     */
    public function sequenceExists(string $key, string $member): bool
    {
        $this->clearLastError();
        $result = $this->guardRedisCommand(
            fn (): mixed => $this->connection->zScore($key, $member),
            'ZSCORE',
            $key
        );

        if ($result === false) {
            if ($this->currentError() !== null) {
                throw $this->translateRedisError('ZSCORE', $key);
            }

            return false;
        }

        return true;
    }

    /**
     * Returns the highest live sequence number (`0` when the sequence index is empty).
     *
     * @throws RepositoryException
     */
    public function highestLiveSequence(string $key): int
    {
        $this->clearLastError();
        $result = $this->guardRedisCommand(
            fn (): mixed => $this->connection->zRevRange($key, 0, 0, true),
            'ZREVRANGE',
            $key
        );

        if ($result === false) {
            if ($this->currentError() !== null) {
                throw $this->translateRedisError('ZREVRANGE', $key);
            }

            return 0;
        }

        if (!is_array($result)) {
            throw new RepositoryException(sprintf('Redis repository storage error: unexpected ZREVRANGE result for key [%s].', $key));
        }

        if ($result === []) {
            return 0;
        }

        $score = reset($result);

        if (!is_int($score) && !is_float($score) && !(is_string($score) && is_numeric($score))) {
            throw new RepositoryException(self::CORRUPT_PREFIX . 'live sequence high-water mark is invalid.');
        }

        $value = (int) $score;

        if ($value < 1 || $value > self::MAX_LUA_SAFE_INTEGER || (float) $value !== (float) $score) {
            throw new RepositoryException(self::CORRUPT_PREFIX . 'live sequence high-water mark is out of range.');
        }

        return $value;
    }

    /**
     * Rejects a next-sequence counter that is lower than the highest live sequence.
     *
     * @throws RepositoryException
     */
    public function assertSequenceCounterNotStale(string $key, int $nextSequence): void
    {
        if ($this->highestLiveSequence($key) > $nextSequence) {
            throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_STALE_SEQUENCE);
        }
    }

    /**
     * Executes a Redis Lua script by SHA with an automatic EVAL fallback when the script cache was flushed.
     *
     * @param string[] $keys
     * @param string[] $arguments
     */
    public function evaluateLuaScript(string $script, array $keys, array $arguments): mixed
    {
        $combined = array_merge($keys, $arguments);
        $keyCount = count($keys);
        $sha      = $this->scriptShas[$script] ??= sha1($script); // NOSONAR: Redis EVALSHA protocol requires the SHA1 digest of the script.

        $this->clearLastError();

        try {
            $result = $this->connection->evalSha($sha, $combined, $keyCount);
        } catch (RepositoryException | \InvalidArgumentException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new RepositoryException(
                sprintf('Redis repository storage error during EVALSHA: %s', $exception->getMessage()),
                0,
                $exception
            );
        }

        if ($result === false) {
            $error = $this->currentError();

            if ($error === null || stripos($error, 'NOSCRIPT') === false) {
                throw $this->translateRedisError('Lua script execution');
            }

            $this->clearLastError();
            $result = $this->guardRedisCommand(
                fn (): mixed => $this->connection->eval($script, $combined, $keyCount),
                'EVAL'
            );

            if ($result === false) {
                throw $this->translateRedisError('Lua script execution');
            }
        }

        return $result;
    }

    /**
     * Executes an optimistic WATCH/MULTI/EXEC transaction with bounded retries on contention.
     *
     * The prepare callback performs reads and returns the method result together with an optional
     * queue callback that enqueues writes inside MULTI. Returning a null queue callback means no
     * writes are required; the watch is released immediately.
     *
     * @param string[] $watchKeys
     * @param callable(): array{0: mixed, 1: ?callable} $prepare
     * @return mixed
     * @throws RepositoryException
     */
    public function transaction(array $watchKeys, callable $prepare): mixed
    {
        for ($attempt = 0; $attempt <= $this->watchRetries; $attempt++) {
            if ($attempt > 0 && $this->retryDelayMs > 0) {
                usleep($this->retryDelayMs * 1000);
            }

            $watched = false;
            $inMulti = false;

            try {
                $this->watchKeys($watchKeys);
                $watched = true;

                $prepared = $prepare();
                $result   = $prepared[0];
                $queue    = $prepared[1];

                if ($queue === null) {
                    $this->unwatchKeys();

                    return $result;
                }

                $this->startMulti();
                $inMulti = true;
                $queue($this->connection);

                $execResult = $this->execTransaction();

                if ($execResult === null) {
                    $watched = false;
                    $inMulti = false;

                    continue;
                }

                $this->assertTransactionSucceeded($execResult);

                return $result;
            } catch (\Throwable $exception) {
                $this->releaseTransactionState($inMulti, $watched);

                if ($exception instanceof RepositoryException || $exception instanceof \InvalidArgumentException) {
                    throw $exception;
                }

                throw new RepositoryException('Redis repository storage error: ' . $exception->getMessage(), 0, $exception);
            }
        }

        throw new RepositoryLockedException(
            'The Redis repository could not commit because of concurrent writes to the session (watch retries exhausted).'
        );
    }

    /**
     * Discards or unwatches the connection after a failed transaction attempt.
     */
    private function releaseTransactionState(bool $inMulti, bool $watched): void
    {
        if ($inMulti) {
            try {
                $this->connection->discard();
            } catch (\Throwable) {
                // The connection state is reset by Redis when the client disconnects.
            }

            return;
        }

        if (!$watched) {
            return;
        }

        try {
            $this->unwatchKeys();
        } catch (\Throwable) {
            // Ignore cleanup failures; the original exception is more relevant.
        }
    }

    /**
     * Rejects transactions whose EXEC replies contain a failed command result.
     *
     * @param array<int, mixed> $execResult
     * @throws RepositoryException
     */
    private function assertTransactionSucceeded(array $execResult): void
    {
        foreach ($execResult as $entry) {
            if ($entry === false) {
                throw new RepositoryException('Redis repository transaction command failed.');
            }
        }
    }
}
