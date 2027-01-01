<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Exceptions;

use PhpMqtt\Client\Persistence\SessionDescriptor;

/**
 * Exception to be thrown when a repository already stores a different logical session.
 *
 * @package PhpMqtt\Client\Exceptions
 */
class RepositorySessionMismatchException extends RepositoryException
{
    /**
     * Creates a new session mismatch exception.
     */
    public function __construct(SessionDescriptor $expected, SessionDescriptor $actual)
    {
        parent::__construct(sprintf(
            'The repository belongs to the session [%s %s %s @ %s] and cannot be used for [%s %s %s @ %s].',
            $expected->protocolFamily->value,
            $expected->protocolVersion,
            $expected->clientId,
            $expected->serverIdentity,
            $actual->protocolFamily->value,
            $actual->protocolVersion,
            $actual->clientId,
            $actual->serverIdentity
        ));
    }
}
