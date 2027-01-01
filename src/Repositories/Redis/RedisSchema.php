<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Repositories\Redis;

use PhpMqtt\Client\Exceptions\RepositoryException;
use PhpMqtt\Client\Exceptions\RepositorySchemaMismatchException;

/**
 * Redis schema version validation and migration for RedisRepository.
 *
 * @internal
 * @package PhpMqtt\Client\Repositories\Redis
 */
final class RedisSchema
{
    public const VERSION = 1;

    private const CREATED_WITH = 'php-mqtt/client RedisRepository';

    private const SCHEMA_METADATA_CONTEXT = 'Redis repository schema metadata';

    /**
     * Compare-and-set helper used while migrating schema metadata.
     */
    private const COMPARE_AND_SET_LUA = <<<'LUA'
        local current = redis.call('GET', KEYS[1])

        if current ~= ARGV[1] then
            return 0
        end

        redis.call('SET', KEYS[1], ARGV[2])

        return 1
        LUA;


    private RedisConnection $connection;

    private RedisRecordCodec $codec;

    private string $keyPrefix;

    private string $schemaKey;

    public function __construct(
        RedisConnection $connection,
        RedisRecordCodec $codec,
        string $keyPrefix,
        string $schemaKey,
    )
    {
        $this->connection = $connection;
        $this->codec      = $codec;
        $this->keyPrefix  = $keyPrefix;
        $this->schemaKey  = $schemaKey;
    }

    /**
     * Ensures the repository schema metadata exists and is compatible with this implementation.
     *
     * @throws RepositoryException
     */
    public function initialize(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $raw = $this->connection->getStringValue($this->schemaKey);

            if ($raw === null) {
                [$completed, $raw] = $this->resolveMissingSchema();

                if ($completed) {
                    return;
                }

                if ($raw === null) {
                    continue;
                }
            }

            if ($this->validateOrMigrateSchema($raw)) {
                return;
            }
        }

        throw new RepositoryException('Could not migrate the Redis repository schema metadata because of concurrent updates.');
    }

    /**
     * Creates missing schema metadata when the prefix is unused, or returns existing metadata that appeared concurrently.
     *
     * @return array{0: bool, 1: ?string}
     * @throws RepositoryException
     */
    private function resolveMissingSchema(): array
    {
        if ($this->hasExistingPrefixKeyWithoutSchema()) {
            $raw = $this->connection->getStringValue($this->schemaKey);

            if ($raw === null) {
                throw new RepositoryException(
                    'Corrupt Redis repository schema metadata: ' . self::SCHEMA_METADATA_CONTEXT . ' is missing while session data exists.'
                );
            }

            return [false, $raw];
        }

        $encoded = $this->codec->encodeJson([
            'version'      => self::VERSION,
            'created_with' => self::CREATED_WITH,
        ]);

        return [$this->connection->setNxStringValue($this->schemaKey, $encoded), null];
    }

    /**
     * Validates stored schema metadata and migrates older versions with compare-and-set.
     *
     * @throws RepositoryException
     */
    private function validateOrMigrateSchema(string $raw): bool
    {
        $data    = $this->codec->decodeJsonObject($raw, self::SCHEMA_METADATA_CONTEXT);
        $version = $this->codec->requireFieldInt($data, 'version', self::SCHEMA_METADATA_CONTEXT);

        if ($version < 0) {
            throw new RepositoryException('Corrupt Redis repository schema metadata: schema version must be a non-negative integer.');
        }

        if ($version > self::VERSION) {
            throw new RepositorySchemaMismatchException(self::VERSION, $version);
        }

        $this->codec->assertAllowedKeys($data, ['version', 'created_with'], self::SCHEMA_METADATA_CONTEXT);

        if ($version < self::VERSION) {
            $this->assertValidCreatedWith($data, allowDefault: true);

            $encoded = $this->codec->encodeJson([
                'version'      => self::VERSION,
                'created_with' => self::CREATED_WITH,
            ]);

            return $this->connection->evaluateLuaScript(self::COMPARE_AND_SET_LUA, [$this->schemaKey], [$raw, $encoded]) === 1;
        }

        $this->assertValidCreatedWith($data, allowDefault: false);

        return true;
    }

    /**
     * Validates the created_with marker of stored schema metadata.
     *
     * @param array<string, mixed> $data
     * @throws RepositoryException
     */
    private function assertValidCreatedWith(array $data, bool $allowDefault): void
    {
        if ($allowDefault && !array_key_exists('created_with', $data)) {
            return;
        }

        $createdWith = $this->codec->requireFieldString($data, 'created_with', self::SCHEMA_METADATA_CONTEXT);

        if ($createdWith === '') {
            throw new RepositoryException('Corrupt Redis repository schema metadata: created_with must not be empty.');
        }
    }

    /**
     * Determines whether any Redis key exists under the repository prefix without valid schema metadata.
     *
     * @throws RepositoryException
     */
    private function hasExistingPrefixKeyWithoutSchema(): bool
    {
        $pattern = $this->escapeRedisGlob($this->keyPrefix . '{') . '*';

        foreach ($this->connection->scanKeys($pattern) as $key) {
            if ($key === $this->schemaKey || !str_starts_with($key, $this->keyPrefix)) {
                continue;
            }

            $suffix = substr($key, strlen($this->keyPrefix));

            if (preg_match('/^\\{[0-9a-f]{64}\\}:(?:meta|state|outgoing|incoming|subscriptions|sequences)$/', $suffix) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Escapes Redis glob metacharacters so a literal prefix can be used in a SCAN MATCH pattern.
     */
    private function escapeRedisGlob(string $value): string
    {
        return str_replace(['\\', '*', '?', '[', ']'], ['\\\\', '\\*', '\\?', '\\[', '\\]'], $value);
    }
}
