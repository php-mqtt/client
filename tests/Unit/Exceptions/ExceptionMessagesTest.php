<?php

declare(strict_types=1);

namespace Tests\Unit\Exceptions;

use PhpMqtt\Client\Exceptions\MqttClientException;
use PhpMqtt\Client\Exceptions\ProtocolNotSupportedException;
use PhpMqtt\Client\Exceptions\RepositoryException;
use PhpMqtt\Client\Exceptions\RepositorySessionMismatchException;
use PhpMqtt\Client\Persistence\ProtocolFamily;
use PhpMqtt\Client\Persistence\SessionDescriptor;
use PHPUnit\Framework\TestCase;

/**
 * Tests exception message construction and inheritance.
 *
 * @package Tests\Unit\Exceptions
 */
class ExceptionMessagesTest extends TestCase
{
    public function testMqttClientExceptionUsesDefaultMessageWhenMessageIsEmpty(): void
    {
        $previous  = new \RuntimeException('previous');
        $exception = new MqttClientException(code: 42, parentException: $previous);

        $this->assertSame('[42] The MQTT client encountered an error.', $exception->getMessage());
        $this->assertSame(42, $exception->getCode());
        $this->assertSame($previous, $exception->getPrevious());
    }

    public function testMqttClientExceptionPreservesExplicitMessage(): void
    {
        $exception = new MqttClientException('custom message', 7);

        $this->assertSame('custom message', $exception->getMessage());
        $this->assertSame(7, $exception->getCode());
    }

    public function testRepositorySessionMismatchExceptionMessage(): void
    {
        $expected  = new SessionDescriptor(ProtocolFamily::MQTT5, '5.0', 'client-a', 'tcp://localhost:1883');
        $actual    = new SessionDescriptor(ProtocolFamily::MQTT3, '3.1.1', 'client-b', 'tcp://other:1883');
        $exception = new RepositorySessionMismatchException($expected, $actual);

        $this->assertSame(
            'The repository belongs to the session [mqtt5 5.0 client-a @ tcp://localhost:1883] and cannot be used for [mqtt3 3.1.1 client-b @ tcp://other:1883].',
            $exception->getMessage()
        );
        $this->assertInstanceOf(RepositoryException::class, $exception);
    }

    public function testProtocolNotSupportedExceptionMessage(): void
    {
        $exception = new ProtocolNotSupportedException('3.0');

        $this->assertSame('The given protocol version [3.0] is not supported.', $exception->getMessage());
        $this->assertInstanceOf(MqttClientException::class, $exception);
    }
}
