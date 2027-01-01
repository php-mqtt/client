<?php

declare(strict_types=1);

namespace Tests\Unit\Repositories;

use PhpMqtt\Client\Contracts\Repository;
use PhpMqtt\Client\Repositories\SqliteRepository;
use Tests\Contract\RepositoryContractTestCase;

/**
 * Runs the shared repository conformance suite against the SQLite repository using an in-memory database.
 *
 * @package Tests\Unit\Repositories
 */
class SqliteRepositoryContractTest extends RepositoryContractTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('The pdo_sqlite extension is required for SQLite repository contract tests.');
        }
    }

    /**
     * {@inheritDoc}
     */
    protected function createRepository(): Repository
    {
        return SqliteRepository::createForFile(
            ':memory:',
            'contract-session',
            synchronous: SqliteRepository::SYNCHRONOUS_NORMAL
        );
    }
}
