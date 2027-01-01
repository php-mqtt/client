<?php

declare(strict_types=1);

namespace Tests\Helpers;

/**
 * Redis client subclass that mutates a watched key just before EXEC to force a WATCH conflict.
 *
 * @package Tests\Helpers
 */
class ConflictingRedis extends \Redis
{
    public ?\Closure $beforeExec = null;

    public function exec(): \Redis|array|false
    {
        if ($this->beforeExec !== null) {
            $callback         = $this->beforeExec;
            $this->beforeExec = null;
            $callback($this);
        }

        return parent::exec();
    }
}