<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Exceptions;

/**
 * Exception to be thrown when a repository schema is newer or otherwise incompatible with this implementation.
 *
 * @package PhpMqtt\Client\Exceptions
 */
class RepositorySchemaMismatchException extends RepositoryException
{
    /**
     * Creates a new schema mismatch exception.
     */
    public function __construct(int $supportedVersion, int $storedVersion)
    {
        parent::__construct(sprintf(
            'The repository schema version [%d] is not supported by this implementation (supported version: [%d]).',
            $storedVersion,
            $supportedVersion
        ));
    }
}
