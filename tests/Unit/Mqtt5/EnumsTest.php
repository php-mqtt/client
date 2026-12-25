<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\Mqtt5ProtocolVersion;
use PhpMqtt\Client\PayloadFormatIndicator;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\RetainHandling;
use PHPUnit\Framework\TestCase;

/**
 * Tests the MQTT 5 enums and the native MessageType enum.
 *
 * @package Tests\Unit\Mqtt5
 */
class EnumsTest extends TestCase
{
    public function testMqtt5ProtocolVersionCoversMqtt50(): void
    {
        $this->assertSame([Mqtt5ProtocolVersion::MQTT_5_0], Mqtt5ProtocolVersion::cases());
        $this->assertSame('5.0', Mqtt5ProtocolVersion::MQTT_5_0->value);
        $this->assertSame(5, Mqtt5ProtocolVersion::MQTT_5_0->protocolLevel());
    }

    public function testProtocolVersionEnumsAreDistinctByProtocolFamily(): void
    {
        $this->assertNotSame(Mqtt3ProtocolVersion::class, Mqtt5ProtocolVersion::class);
        $this->assertContainsOnlyInstancesOf(Mqtt3ProtocolVersion::class, Mqtt3ProtocolVersion::cases());
        $this->assertContainsOnlyInstancesOf(Mqtt5ProtocolVersion::class, Mqtt5ProtocolVersion::cases());
    }

    public function testMessageTypeIsNativeBackedEnumWithAllControlPackets(): void
    {
        $this->assertInstanceOf(\UnitEnum::class, MessageType::PUBLISH);

        $expectedValues = [
            'CONNECT',
            'CONNACK',
            'PUBLISH',
            'PUBACK',
            'PUBREC',
            'PUBREL',
            'PUBCOMP',
            'SUBSCRIBE',
            'SUBACK',
            'UNSUBSCRIBE',
            'UNSUBACK',
            'PINGREQ',
            'PINGRESP',
            'DISCONNECT',
            'AUTH',
        ];

        $this->assertSame($expectedValues, array_map(static fn (MessageType $type): string => $type->value, MessageType::cases()));
        $this->assertSame(MessageType::PUBLISH, MessageType::from('PUBLISH'));
        $this->assertSame(MessageType::PUBLISH_ACKNOWLEDGEMENT, MessageType::from('PUBACK'));
        $this->assertSame(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT, MessageType::from('SUBACK'));
        $this->assertSame(MessageType::AUTH, MessageType::from('AUTH'));
    }

    public function testMessageTypeNoLongerDependsOnMyclabsEnum(): void
    {
        $this->assertFalse(method_exists(MessageType::class, 'equals'));
        $this->assertFalse(is_subclass_of(MessageType::class, 'MyCLabs\\Enum\\Enum'));
    }

    public function testPayloadFormatIndicatorValues(): void
    {
        $this->assertSame(0, PayloadFormatIndicator::UNSPECIFIED->value);
        $this->assertSame(1, PayloadFormatIndicator::UTF8->value);
        $this->assertCount(2, PayloadFormatIndicator::cases());
    }

    public function testRetainHandlingValues(): void
    {
        $this->assertSame(0, RetainHandling::SEND_ALWAYS->value);
        $this->assertSame(1, RetainHandling::SEND_IF_NEW->value);
        $this->assertSame(2, RetainHandling::DO_NOT_SEND->value);
        $this->assertCount(3, RetainHandling::cases());
    }

    public function testReasonCodeValuesAreUniqueAndClassifySuccessAndError(): void
    {
        $values = array_map(static fn (ReasonCode $code): int => $code->value, ReasonCode::cases());

        $this->assertSame($values, array_values(array_unique($values)));
        $this->assertCount(43, ReasonCode::cases());
        $this->assertTrue(ReasonCode::SUCCESS->isSuccess());
        $this->assertFalse(ReasonCode::SUCCESS->isError());
        $this->assertTrue(ReasonCode::GRANTED_QOS_2->isSuccess());
        $this->assertTrue(ReasonCode::NO_SUBSCRIPTION_EXISTED->isSuccess());
        $this->assertFalse(ReasonCode::NO_SUBSCRIPTION_EXISTED->isError());
        $this->assertTrue(ReasonCode::UNSPECIFIED_ERROR->isError());
        $this->assertFalse(ReasonCode::UNSPECIFIED_ERROR->isSuccess());
        $this->assertTrue(ReasonCode::WILDCARD_SUBSCRIPTIONS_NOT_SUPPORTED->isError());
    }

    public function testReasonCodeDisconnectValidity(): void
    {
        $this->assertTrue(ReasonCode::SUCCESS->isValidForDisconnect());
        $this->assertTrue(ReasonCode::DISCONNECT_WITH_WILL_MESSAGE->isValidForDisconnect());
        $this->assertTrue(ReasonCode::TOPIC_NAME_INVALID->isValidForDisconnect());
        $this->assertTrue(ReasonCode::WILDCARD_SUBSCRIPTIONS_NOT_SUPPORTED->isValidForDisconnect());
        $this->assertFalse(ReasonCode::GRANTED_QOS_1->isValidForDisconnect());
        $this->assertFalse(ReasonCode::NO_MATCHING_SUBSCRIBERS->isValidForDisconnect());
        $this->assertFalse(ReasonCode::REAUTHENTICATE->isValidForDisconnect());
    }
}
