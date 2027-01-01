<?php

declare(strict_types=1);

namespace Tests\Unit\Repositories;

use PhpMqtt\Client\Contracts\Repository;
use PhpMqtt\Client\Repositories\SqliteRepository;
use Tests\Contract\RepositoryContractTestCase;

/**
 * Runs the shared repository conformance suite against the SQLite repository using file databases.
 *
 * Each repository uses its own SQLite database file in a per-test temporary directory. `synchronous`
 * is lowered to `OFF` so the full-queue allocation scenario (65535 individual transactions) stays
 * fast and deterministic under the PHPUnit time limit; durability and crash recovery with the
 * default `FULL` mode are covered by the dedicated restart and crash tests.
 *
 * @package Tests\Unit\Repositories
 */
class SqliteRepositoryFileContractTest extends RepositoryContractTestCase
{
    private string $directory;

    /** @var string[] */
    private array $databaseFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('The pdo_sqlite extension is required for SQLite repository contract tests.');
        }

        $this->directory = sys_get_temp_dir() . '/php-mqtt-sqlite-contract-' . bin2hex(random_bytes(8));

        if (!mkdir($this->directory, 0777, true) && !is_dir($this->directory)) {
            $this->fail('Could not create the temporary SQLite directory.');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->databaseFiles as $file) {
            foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
                @unlink($file . $suffix);
            }
        }

        @rmdir($this->directory);

        parent::tearDown();
    }

    /**
     * {@inheritDoc}
     */
    protected function createRepository(): Repository
    {
        $path                  = $this->directory . '/contract-' . bin2hex(random_bytes(8)) . '.sqlite';
        $this->databaseFiles[] = $path;

        return SqliteRepository::createForFile(
            $path,
            'contract-session',
            synchronous: SqliteRepository::SYNCHRONOUS_OFF
        );
    }
}
