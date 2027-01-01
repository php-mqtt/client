<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Exceptions;

/**
 * Exception to be thrown when a repository cannot acquire its write lock before the busy timeout expires.
 *
 * @package PhpMqtt\Client\Exceptions
 */
class RepositoryLockedException extends RepositoryException
{
}
