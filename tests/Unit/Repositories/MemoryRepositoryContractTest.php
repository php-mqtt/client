<?php

declare(strict_types=1);

namespace Tests\Unit\Repositories;

use PhpMqtt\Client\Contracts\Repository;
use PhpMqtt\Client\Repositories\MemoryRepository;
use Tests\Contract\RepositoryContractTestCase;

/**
 * Runs the shared repository conformance suite against the in-memory repository.
 *
 * @package Tests\Unit\Repositories
 */
class MemoryRepositoryContractTest extends RepositoryContractTestCase
{
    /**
     * {@inheritDoc}
     */
    protected function createRepository(): Repository
    {
        return new MemoryRepository();
    }
}
