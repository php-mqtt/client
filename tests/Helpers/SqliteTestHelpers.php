<?php

declare(strict_types=1);

namespace Tests\Helpers;

/**
 * Temporary directory helpers for SQLite file-backed tests.
 *
 * @package Tests\Helpers
 */
trait SqliteTestHelpers
{
    /** @var string[] */
    private array $sqliteDirectories = [];

    /**
     * Creates a unique temporary directory for SQLite databases and registers it for cleanup.
     */
    protected function createSqliteDirectory(string $prefix = 'php-mqtt-sqlite-'): string
    {
        $directory = sys_get_temp_dir() . '/' . $prefix . bin2hex(random_bytes(8));

        if (!mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new \PHPUnit\Framework\AssertionFailedError(sprintf('Could not create temporary directory [%s].', $directory));
        }

        $this->sqliteDirectories[] = $directory;

        return $directory;
    }

    /**
     * Returns a database path inside the given temporary directory.
     */
    protected function sqlitePath(string $directory, string $name = 'repository.sqlite'): string
    {
        return $directory . '/' . $name;
    }

    /**
     * Removes all registered temporary SQLite directories and their files.
     */
    protected function removeSqliteDirectories(): void
    {
        foreach ($this->sqliteDirectories as $directory) {
            foreach (glob($directory . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }

            @rmdir($directory);
        }

        $this->sqliteDirectories = [];
    }
}
