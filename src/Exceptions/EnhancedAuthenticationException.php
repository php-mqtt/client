<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Exceptions;

/**
 * Thrown when enhanced MQTT 5 authentication cannot be completed.
 *
 * This covers missing authentication handlers, failing handlers, mismatched
 * authentication methods and exchanges which exceed the bounded number of
 * authentication rounds.
 *
 * @package PhpMqtt\Client\Exceptions
 */
class EnhancedAuthenticationException extends MqttClientException
{
    /**
     * EnhancedAuthenticationException constructor.
     */
    public function __construct(string $message, ?\Throwable $previous = null)
    {
        parent::__construct(message: $message, code: 0, parentException: $previous);
    }
}
