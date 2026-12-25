<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\PayloadFormatIndicator;
use PhpMqtt\Client\Protocol\Mqtt5\AuthPacket;
use PhpMqtt\Client\Protocol\Mqtt5\ConnAckPacket;
use PhpMqtt\Client\Protocol\Mqtt5\ConnAckProperties;
use PhpMqtt\Client\Protocol\Mqtt5\ConnectPacket;
use PhpMqtt\Client\Protocol\Mqtt5\ConnectProperties;
use PhpMqtt\Client\Protocol\Mqtt5\DisconnectPacket;
use PhpMqtt\Client\Protocol\Mqtt5\Mqtt5PacketCodec;
use PhpMqtt\Client\Protocol\Mqtt5\PubAckPacket;
use PhpMqtt\Client\Protocol\Mqtt5\PubCompPacket;
use PhpMqtt\Client\Protocol\Mqtt5\PubRecPacket;
use PhpMqtt\Client\Protocol\Mqtt5\PubRelPacket;
use PhpMqtt\Client\Protocol\Mqtt5\PingReqPacket;
use PhpMqtt\Client\Protocol\Mqtt5\PingRespPacket;
use PhpMqtt\Client\Protocol\Mqtt5\PublishPacket;
use PhpMqtt\Client\Protocol\Mqtt5\SubAckPacket;
use PhpMqtt\Client\Protocol\Mqtt5\SubscribePacket;
use PhpMqtt\Client\Protocol\Mqtt5\SubscriptionTopic;
use PhpMqtt\Client\Protocol\Mqtt5\UnsubAckPacket;
use PhpMqtt\Client\Protocol\Mqtt5\UnsubscribePacket;
use PhpMqtt\Client\Protocol\Mqtt5\WillMessage;
use PhpMqtt\Client\Protocol\Mqtt5\WillProperties;
use PhpMqtt\Client\Protocol\Packet;
use PhpMqtt\Client\PublishProperties;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\RetainHandling;
use PhpMqtt\Client\UserProperty;
use PHPUnit\Framework\TestCase;

/**
 * Round-trip tests covering all packet types, properties and reason codes.
 *
 * @package Tests\Unit\Mqtt5
 */
class RoundTripTest extends TestCase
{
    private Mqtt5PacketCodec $codec;

    protected function setUp(): void
    {
        $this->codec = new Mqtt5PacketCodec();
    }

    public function testConnectRoundTrips(): void
    {
        $this->assertRoundTrip(new ConnectPacket(''));
        $this->assertRoundTrip(new ConnectPacket('client', true, 60));

        $this->assertRoundTrip(new ConnectPacket(
            'client-id',
            true,
            3600,
            new ConnectProperties(
                3600,
                10,
                1_048_576,
                10,
                true,
                false,
                [
                    new UserProperty('first', 'value'),
                    new UserProperty('first', 'second-value'),
                    new UserProperty('unicode-ключ', 'значение'),
                ],
                'HMAC-SHA256',
                "\x00\x01\xFF"
            ),
            new WillMessage(
                'will/topic',
                'binary-utf8',
                2,
                true,
                new WillProperties(
                    5,
                    PayloadFormatIndicator::UTF8,
                    120,
                    'application/json',
                    'response/topic',
                    "\x01\x02\x03",
                    [new UserProperty('will', 'property')]
                )
            ),
            'username',
            "\x00\xFFpassword"
        ));

        $this->assertRoundTrip(new ConnectPacket(
            'client',
            false,
            0,
            new ConnectProperties(requestProblemInformation: true),
            new WillMessage('will', '')
        ));
    }

    public function testConnectPasswordWithoutUserNameRoundTrips(): void
    {
        $packet = new ConnectPacket('client', false, 0, new ConnectProperties(), null, null, "\x00secret");

        $wire    = $this->codec->encode($packet);
        $decoded = $this->codec->decode($wire);

        $this->assertEquals($packet, $decoded);
        $this->assertNull($decoded->username);
        $this->assertSame("\x00secret", $decoded->password);
        $this->assertSame(0x40, ord($wire[9]) & 0x40);
        $this->assertSame(0, ord($wire[9]) & 0x80);
    }

    public function testConnAckRoundTrips(): void
    {
        $this->assertRoundTrip(new ConnAckPacket());
        $this->assertRoundTrip(new ConnAckPacket(false, ReasonCode::BAD_USER_NAME_OR_PASSWORD));
        $this->assertRoundTrip(new ConnAckPacket(
            false,
            ReasonCode::SERVER_UNAVAILABLE,
            new ConnAckProperties(reasonString: 'try later', userProperties: [new UserProperty('retry', '5')])
        ));

        $this->assertRoundTrip(new ConnAckPacket(
            true,
            ReasonCode::SUCCESS,
            new ConnAckProperties(
                3600,
                10,
                1,
                true,
                1_048_576,
                'assigned-client',
                16,
                'connected',
                [
                    new UserProperty('a', '1'),
                    new UserProperty('a', '2'),
                ],
                true,
                true,
                true,
                45,
                'response-info',
                'server-reference',
                'auth-method',
                "\x01\x02"
            )
        ));

        $this->assertRoundTrip(new ConnAckPacket(
            false,
            ReasonCode::SUCCESS,
            new ConnAckProperties(maximumQos: 0, retainAvailable: false)
        ));
    }

    public function testPublishRoundTrips(): void
    {
        $this->assertRoundTrip(new PublishPacket('a/b', 'hello'));
        $this->assertRoundTrip(new PublishPacket('a/b', '', 0, false, true));
        $this->assertRoundTrip(new PublishPacket('a/b', "\x00\xFF", 2, true, true, 65_535));
        $this->assertRoundTrip(new PublishPacket(
            '',
            'payload',
            0,
            false,
            false,
            null,
            new PublishProperties(topicAlias: 65_535)
        ));

        $this->assertRoundTrip(new PublishPacket(
            'topic',
            'payload-utf8',
            1,
            false,
            true,
            1,
            new PublishProperties(
                PayloadFormatIndicator::UTF8,
                4_294_967_295,
                'application/octet-stream',
                'response/topic',
                "\x00\x01\x02",
                [
                    new UserProperty('name', 'value'),
                    new UserProperty('name', 'other'),
                ],
                1,
                [1, 2, 127, 128, 16_383, 16_384, 268_435_455]
            )
        ));

        $this->assertRoundTrip(new PublishPacket(
            'topic',
            'payload',
            0,
            false,
            false,
            null,
            new PublishProperties(payloadFormatIndicator: PayloadFormatIndicator::UNSPECIFIED)
        ));
    }

    public function testAcknowledgementPacketsRoundTrip(): void
    {
        $this->assertRoundTrip(new PubAckPacket(1));
        $this->assertRoundTrip(new PubAckPacket(65_535));
        $this->assertRoundTrip(new PubAckPacket(2, ReasonCode::NO_MATCHING_SUBSCRIBERS));
        $this->assertRoundTrip(new PubAckPacket(
            3,
            ReasonCode::SUCCESS,
            'ack reason',
            [new UserProperty('a', 'b'), new UserProperty('a', 'c')]
        ));
        $this->assertRoundTrip(new PubAckPacket(4, ReasonCode::QUOTA_EXCEEDED, 'quota'));

        $this->assertRoundTrip(new PubRecPacket(1));
        $this->assertRoundTrip(new PubRecPacket(2, ReasonCode::PACKET_IDENTIFIER_IN_COLLISION));
        $this->assertRoundTrip(new PubRecPacket(
            3,
            ReasonCode::SUCCESS,
            'received',
            [new UserProperty('k', 'v')]
        ));

        $this->assertRoundTrip(new PubRelPacket(1));
        $this->assertRoundTrip(new PubRelPacket(2, ReasonCode::PACKET_IDENTIFIER_NOT_FOUND));
        $this->assertRoundTrip(new PubRelPacket(
            3,
            ReasonCode::SUCCESS,
            'released',
            [new UserProperty('k', 'v')]
        ));

        $this->assertRoundTrip(new PubCompPacket(1));
        $this->assertRoundTrip(new PubCompPacket(2, ReasonCode::PACKET_IDENTIFIER_NOT_FOUND));
        $this->assertRoundTrip(new PubCompPacket(
            3,
            ReasonCode::SUCCESS,
            'complete',
            [new UserProperty('k', 'v')]
        ));
    }

    public function testSubscribeRoundTrips(): void
    {
        $this->assertRoundTrip(new SubscribePacket(1, [new SubscriptionTopic('a/#')]));

        $this->assertRoundTrip(new SubscribePacket(
            65_535,
            [
                new SubscriptionTopic('a/+/b', 2, false, true, RetainHandling::SEND_ALWAYS),
                new SubscriptionTopic('c/#', 1, true, false, RetainHandling::SEND_IF_NEW),
                new SubscriptionTopic('d', 0, false, true, RetainHandling::DO_NOT_SEND),
                new SubscriptionTopic('$share/group/e', 2, false, true, RetainHandling::SEND_ALWAYS),
            ],
            268_435_455,
            [
                new UserProperty('name', 'value'),
                new UserProperty('name', 'other'),
            ]
        ));
    }

    public function testSubAckRoundTrips(): void
    {
        $this->assertRoundTrip(new SubAckPacket(1, [ReasonCode::SUCCESS]));
        $this->assertRoundTrip(new SubAckPacket(
            2,
            [
                ReasonCode::GRANTED_QOS_1,
                ReasonCode::GRANTED_QOS_2,
                ReasonCode::UNSPECIFIED_ERROR,
                ReasonCode::IMPLEMENTATION_SPECIFIC_ERROR,
                ReasonCode::NOT_AUTHORIZED,
                ReasonCode::TOPIC_FILTER_INVALID,
                ReasonCode::PACKET_IDENTIFIER_IN_COLLISION,
                ReasonCode::QUOTA_EXCEEDED,
                ReasonCode::SHARED_SUBSCRIPTIONS_NOT_SUPPORTED,
                ReasonCode::SUBSCRIPTION_IDENTIFIERS_NOT_SUPPORTED,
                ReasonCode::WILDCARD_SUBSCRIPTIONS_NOT_SUPPORTED,
            ],
            'suback reason',
            [new UserProperty('k', 'v')]
        ));
    }

    public function testUnsubscribeRoundTrips(): void
    {
        $this->assertRoundTrip(new UnsubscribePacket(1, ['a/#']));
        $this->assertRoundTrip(new UnsubscribePacket(
            65_535,
            ['a/#', 'b/+/c', '$share/group/d'],
            [new UserProperty('a', 'b'), new UserProperty('a', 'c')]
        ));
    }

    public function testUnsubAckRoundTrips(): void
    {
        $this->assertRoundTrip(new UnsubAckPacket(1, [ReasonCode::SUCCESS]));
        $this->assertRoundTrip(new UnsubAckPacket(
            2,
            [
                ReasonCode::SUCCESS,
                ReasonCode::NO_SUBSCRIPTION_EXISTED,
                ReasonCode::UNSPECIFIED_ERROR,
                ReasonCode::IMPLEMENTATION_SPECIFIC_ERROR,
                ReasonCode::NOT_AUTHORIZED,
                ReasonCode::TOPIC_FILTER_INVALID,
                ReasonCode::PACKET_IDENTIFIER_IN_COLLISION,
            ],
            'unsuback reason',
            [new UserProperty('k', 'v')]
        ));
    }

    public function testPingRoundTrips(): void
    {
        $this->assertRoundTrip(new PingReqPacket());
        $this->assertRoundTrip(new PingRespPacket());
    }

    public function testDisconnectRoundTrips(): void
    {
        $this->assertRoundTrip(new DisconnectPacket());
        $this->assertRoundTrip(new DisconnectPacket(ReasonCode::DISCONNECT_WITH_WILL_MESSAGE));
        $this->assertRoundTrip(new DisconnectPacket(
            ReasonCode::SUCCESS,
            3600,
            'normal',
            [
                new UserProperty('a', 'b'),
                new UserProperty('a', 'c'),
            ],
            'other-server'
        ));
        $this->assertRoundTrip(new DisconnectPacket(
            ReasonCode::SERVER_MOVED,
            null,
            'moved',
            [new UserProperty('server', '2')],
            'mqtt.example.com'
        ));
    }

    public function testAuthRoundTrips(): void
    {
        $this->assertRoundTrip(new AuthPacket());
        $this->assertRoundTrip(new AuthPacket(ReasonCode::SUCCESS));
        $this->assertRoundTrip(new AuthPacket(
            ReasonCode::CONTINUE_AUTHENTICATION,
            'SCRAM-SHA-256',
            "\x00challenge\xFF",
            'continue',
            [new UserProperty('step', '2')]
        ));
        $this->assertRoundTrip(new AuthPacket(
            ReasonCode::REAUTHENTICATE,
            'SCRAM-SHA-256',
            null,
            null,
            [new UserProperty('k', 'v')]
        ));
    }

    public function testShortenedAndFullAcknowledgementEncodingsDecodeEquivalently(): void
    {
        $short = $this->codec->decode(hex2bin('40020001'));
        $this->assertEquals(new PubAckPacket(1), $short);
        $this->assertSame('40020001', bin2hex($this->codec->encode($short)));

        $reasonOnly = $this->codec->decode(hex2bin('4003000110'));
        $this->assertEquals(new PubAckPacket(1, ReasonCode::NO_MATCHING_SUBSCRIBERS), $reasonOnly);
        $this->assertSame('4003000110', bin2hex($this->codec->encode($reasonOnly)));

        $full = $this->codec->decode(hex2bin('4008000100041f000172'));
        $this->assertEquals(new PubAckPacket(1, ReasonCode::SUCCESS, 'r'), $full);
        $this->assertSame('4008000100041f000172', bin2hex($this->codec->encode($full)));
    }

    /**
     * Asserts that encoding and decoding the packet preserves all fields.
     */
    private function assertRoundTrip(Packet $packet): void
    {
        $wire    = $this->codec->encode($packet);
        $decoded = $this->codec->decode($wire);

        $this->assertEquals($packet, $decoded);
        $this->assertSame($wire, $this->codec->encode($decoded));
    }
}
