<?php

declare(strict_types=1);

namespace Tests\Fakes;

/**
 * Dedicated exception used to verify that throwing event handlers do not break client processing.
 *
 * @package Tests\Fakes
 */
class HandlerException extends \RuntimeException
{
}
