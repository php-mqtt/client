<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Protocol\Mqtt5\PropertyContext;
use PhpMqtt\Client\Protocol\Mqtt5\PropertyEncoder;
use PhpMqtt\Client\Protocol\Mqtt5\PropertyIdentifier;
use PHPUnit\Framework\TestCase;

/**
 * Tests property encoder validation errors.
 *
 * @package Tests\Unit\Mqtt5
 */
class PropertyEncoderTest extends TestCase
{
    public function testRejectsPropertyNotAllowedInContext(): void
    {
        $encoder = new PropertyEncoder(PropertyContext::CONNECT);

        $this->expectException(ProtocolViolationException::class);
        $this->expectExceptionMessage('reason string property is not valid in a CONNECT packet');

        $encoder->add(PropertyIdentifier::REASON_STRING, 'not allowed here'); // NOSONAR
    }

    public function testRejectsDuplicateSingleValueProperty(): void
    {
        $encoder = new PropertyEncoder(PropertyContext::PUBLISH);
        $encoder->add(PropertyIdentifier::CONTENT_TYPE, 'text/plain');

        $this->expectException(ProtocolViolationException::class);
        $this->expectExceptionMessage('content type property must not appear more than once in a PUBLISH packet');

        $encoder->add(PropertyIdentifier::CONTENT_TYPE, 'application/json'); // NOSONAR
    }
}
