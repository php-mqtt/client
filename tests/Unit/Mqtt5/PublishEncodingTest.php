<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\PayloadFormatIndicator;
use PhpMqtt\Client\Protocol\Mqtt5\Mqtt5PacketCodec;
use PhpMqtt\Client\Protocol\Mqtt5\PublishPacket;
use PhpMqtt\Client\Protocol\Mqtt5\Wire;
use PhpMqtt\Client\PublishProperties;
use PhpMqtt\Client\QualityOfService;
use PHPUnit\Framework\TestCase;

/**
 * Tests MQTT 5 PUBLISH encoding fast paths and validation boundaries.
 *
 * @package Tests\Unit\Mqtt5
 */
class PublishEncodingTest extends TestCase
{
    private Mqtt5PacketCodec $codec;

    protected function setUp(): void
    {
        parent::setUp();

        $this->codec = new Mqtt5PacketCodec();
    }

    public function testDefaultPublishEncodingHasEmptyPropertySectionAndExactWireBytes(): void
    {
        $packet = new PublishPacket(
            topic: 'a',
            payload: 'b',
            qualityOfService: QualityOfService::AT_MOST_ONCE,
            properties: new PublishProperties()
        );

        $encoded = $this->codec->encode($packet);

        $this->assertSame('30050001610062', bin2hex($encoded));

        $decoded = $this->codec->decode($encoded);
        $this->assertInstanceOf(PublishPacket::class, $decoded);
        $this->assertSame('a', $decoded->topic);
        $this->assertSame('b', $decoded->payload);
    }

    public function testPublishWithPropertiesStillRoundTripsThroughPropertyEncoder(): void
    {
        $packet = new PublishPacket(
            topic: 'sensors/reading',
            payload: '21.5',
            qualityOfService: QualityOfService::AT_LEAST_ONCE,
            packetId: 7,
            properties: new PublishProperties(
                payloadFormatIndicator: PayloadFormatIndicator::UTF8,
                contentType: 'text/plain',
                responseTopic: 'responses/reading'
            )
        );

        $decoded = $this->codec->decode($this->codec->encode($packet));

        $this->assertInstanceOf(PublishPacket::class, $decoded);
        $this->assertSame(7, $decoded->packetId);
        $this->assertSame(PayloadFormatIndicator::UTF8, $decoded->properties->payloadFormatIndicator);
        $this->assertSame('text/plain', $decoded->properties->contentType);
        $this->assertSame('responses/reading', $decoded->properties->responseTopic);
    }

    public function testUtf8TopicIsEncodedAndDecodedWithoutDoubleValidationDrift(): void
    {
        $packet = new PublishPacket(topic: "sensors/\xC3\xBC", payload: 'ok');

        $decoded = $this->codec->decode($this->codec->encode($packet));

        $this->assertInstanceOf(PublishPacket::class, $decoded);
        $this->assertSame("sensors/\xC3\xBC", $decoded->topic);
        $this->assertSame('ok', $decoded->payload);
    }

    public function testTopicNameOverMaximumLengthIsRejected(): void
    {
        $this->expectException(InvalidMessageException::class);
        $this->expectExceptionMessage('PUBLISH topic name exceeds the maximum length');

        $this->codec->encode(new PublishPacket(topic: str_repeat('a', 65_536), payload: ''));
    }

    public function testInvalidUtf8TopicIsStillRejected(): void
    {
        $this->expectException(InvalidMessageException::class);

        $this->codec->encode(new PublishPacket(topic: "\xFF", payload: ''));
    }

    public function testUtf8ValidationFastPathKeepsMqttStringAndPayloadRulesSeparate(): void
    {
        Wire::validateUtf8String("ascii\x01\x7F");
        Wire::validateUtf8Payload("ascii\x00\x7F");

        $this->expectException(InvalidMessageException::class);
        Wire::validateUtf8String("ascii\x00");
    }
}
