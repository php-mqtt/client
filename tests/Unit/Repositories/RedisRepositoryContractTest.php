<?php

declare(strict_types=1);

namespace Tests\Unit\Repositories;

use PhpMqtt\Client\Contracts\Repository;
use PhpMqtt\Client\Repositories\RedisRepository;
use Tests\Contract\RepositoryContractTestCase;
use Tests\Helpers\RedisTestHelpers;

/**
 * Runs the shared repository conformance suite against the Redis repository.
 *
 * @package Tests\Unit\Repositories
 */
class RedisRepositoryContractTest extends RepositoryContractTestCase
{
    use RedisTestHelpers;

    private string $keyPrefix;

    protected function setUp(): void
    {
        parent::setUp();

        $this->requireRedis();

        $this->keyPrefix = $this->uniqueRedisPrefix();
    }

    protected function tearDown(): void
    {
        $this->clearRedisPrefix($this->keyPrefix);

        parent::tearDown();
    }

    /**
     * {@inheritDoc}
     */
    protected function createRepository(): Repository
    {
        return RedisRepository::create(
            connection: $this->createRedisConnection(),
            sessionId: 'contract-session-' . bin2hex(random_bytes(8)),
            keyPrefix: $this->keyPrefix
        );
    }
}