<?php

declare(strict_types=1);

namespace Tests\Helpers;

/**
 * Redis client subclass that injects a RedisException for a selected repository command.
 *
 * @package Tests\Helpers
 */
class FailingRedis extends \Redis
{
    public ?string $failOn = null;

    public int $failuresRemaining = 0;

    public function exec(): \Redis|array|false
    {
        if ($this->failOn === 'execCommandError' && $this->failuresRemaining > 0) {
            $this->failuresRemaining--;

            $this->discard();

            return [false];
        }

        if ($this->shouldFail('exec')) {
            throw new \RedisException('Injected Redis failure during EXEC.');
        }

        return parent::exec();
    }

    public function hSet(string $key, mixed ...$fields_and_vals): \Redis|int|false
    {
        if ($this->shouldFail('hSet')) {
            throw new \RedisException('Injected Redis failure during HSET.');
        }

        return parent::hSet($key, ...$fields_and_vals);
    }

    public function evalSha(string $sha1, array $args = [], int $num_keys = 0): mixed
    {
        if ($this->shouldFail('evalSha')) {
            throw new \RedisException('Injected Redis failure during EVALSHA.');
        }

        return parent::evalSha($sha1, $args, $num_keys);
    }

    private function shouldFail(string $command): bool
    {
        if ($this->failOn !== $command || $this->failuresRemaining <= 0) {
            return false;
        }

        $this->failuresRemaining--;

        return true;
    }
}
