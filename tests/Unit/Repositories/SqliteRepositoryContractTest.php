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
