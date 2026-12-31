<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Protocol\Mqtt5\AuthPacket;
use PhpMqtt\Client\Protocol\Mqtt5\ConnAckPacket;
use PhpMqtt\Client\Protocol\Mqtt5\ConnectPacket;
use PhpMqtt\Client\Protocol\Mqtt5\DisconnectPacket;
use PhpMqtt\Client\Protocol\Mqtt5\PingReqPacket;
use PhpMqtt\Client\Protocol\Mqtt5\PingRespPacket;
use PhpMqtt\Client\Protocol\Mqtt5\PubAckPacket;
use PhpMqtt\Client\Protocol\Mqtt5\PubCompPacket;
use PhpMqtt\Client\Protocol\Mqtt5\PubRecPacket;
use PhpMqtt\Client\Protocol\Mqtt5\PubRelPacket;
use PhpMqtt\Client\Protocol\Mqtt5\PublishPacket;
use PhpMqtt\Client\Protocol\Mqtt5\SubAckPacket;
use PhpMqtt\Client\Protocol\Mqtt5\SubscribePacket;
use PhpMqtt\Client\Protocol\Mqtt5\UnsubAckPacket;
use PhpMqtt\Client\Protocol\Mqtt5\UnsubscribePacket;
use PhpMqtt\Client\ReasonCode;
use PHPUnit\Framework\TestCase;

/**
 * Tests that every MQTT 5 packet type reports its message type.
 *
 * @package Tests\Unit\Mqtt5
 */
class PacketTypeTest extends TestCase
{
    /**
     * @return array<string, array{object, MessageType}>
     */
    public function packetTypeProvider(): array
    {
        return [
            'CONNECT' => [new ConnectPacket('client-id'), MessageType::CONNECT],
            'CONNACK' => [new ConnAckPacket(), MessageType::CONNECT_ACKNOWLEDGEMENT],
            'AUTH' => [new AuthPacket(), MessageType::AUTH],
            'PUBLISH' => [new PublishPacket('events/temp', '21.5'), MessageType::PUBLISH],
            'PUBACK' => [new PubAckPacket(1), MessageType::PUBLISH_ACKNOWLEDGEMENT],
            'PUBREC' => [new PubRecPacket(1), MessageType::PUBLISH_RECEIPT],
            'PUBREL' => [new PubRelPacket(1), MessageType::PUBLISH_RELEASE],
            'PUBCOMP' => [new PubCompPacket(1), MessageType::PUBLISH_COMPLETE],
            'SUBSCRIBE' => [new SubscribePacket(1, []), MessageType::SUBSCRIBE],
            'SUBACK' => [new SubAckPacket(1, [ReasonCode::SUCCESS]), MessageType::SUBSCRIBE_ACKNOWLEDGEMENT],
            'UNSUBSCRIBE' => [new UnsubscribePacket(1, ['events/#']), MessageType::UNSUBSCRIBE],
            'UNSUBACK' => [new UnsubAckPacket(1, [ReasonCode::SUCCESS]), MessageType::UNSUBSCRIBE_ACKNOWLEDGEMENT],
            'PINGREQ' => [new PingReqPacket(), MessageType::PING_REQUEST],
            'PINGRESP' => [new PingRespPacket(), MessageType::PING_RESPONSE],
            'DISCONNECT' => [new DisconnectPacket(), MessageType::DISCONNECT],
        ];
    }

    /**
     * @dataProvider packetTypeProvider
     */
    public function testPacketReportsExpectedMessageType(object $packet, MessageType $expectedType): void
    {
        $this->assertSame($expectedType, $packet->getType());
    }
}
