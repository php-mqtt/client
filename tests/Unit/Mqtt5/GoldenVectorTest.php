<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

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
use PhpMqtt\Client\PublishProperties;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\RetainHandling;
use PhpMqtt\Client\UserProperty;
use PHPUnit\Framework\TestCase;

/**
 * Deterministic golden-byte vectors for every MQTT 5 packet type.
 *
 * The expected hex strings are constructed independently from the MQTT 5.0
 * field definitions and are not produced by the codec under test.
 *
 * @package Tests\Unit\Mqtt5
 */
class GoldenVectorTest extends TestCase
{
    private Mqtt5PacketCodec $codec;

    protected function setUp(): void
    {
        $this->codec = new Mqtt5PacketCodec();
    }

    public function testPingReqGoldenVector(): void
    {
        $this->assertGolden('c000', new PingReqPacket());
    }

    public function testPingRespGoldenVector(): void
    {
        $this->assertGolden('d000', new PingRespPacket());
    }

    public function testDisconnectGoldenVectors(): void
    {
        $this->assertGolden('e000', new DisconnectPacket());

        $this->assertGolden(
            'e0018e',
            new DisconnectPacket(ReasonCode::SESSION_TAKEN_OVER)
        );

        $this->assertGolden(
            'e0070005110000012c',
            new DisconnectPacket(ReasonCode::SUCCESS, 300)
        );
    }

    public function testAuthGoldenVectors(): void
    {
        $this->assertGolden('f000', new AuthPacket());

        $this->assertGolden(
            'f00d180b1500035352501600020102',
            new AuthPacket(
                ReasonCode::CONTINUE_AUTHENTICATION,
                'SRP',
                "\x01\x02"
            )
        );

        $this->assertGolden(
            'f00619041500016d',
            new AuthPacket(ReasonCode::REAUTHENTICATE, 'm')
        );
    }

    public function testConnectMinimalGoldenVector(): void
    {
        $packet = new ConnectPacket('test', true, 60);

        $this->assertGolden(
            '101100044d5154540502003c00000474657374',
            $packet
        );
        $this->assertEquals($packet, $this->codec->decode($this->hex('101100044d5154540502003c00000474657374')));
    }

    public function testConnectFullGoldenVector(): void
    {
        $codec = $this->codec;

        $packet = new ConnectPacket(
            'cid',
            false,
            30,
            new ConnectProperties(
                10,
                20,
                1024,
                5,
                true,
                false,
                [new UserProperty('a', 'b')],
                'm',
                "\x01"
            ),
            new WillMessage(
                'wt',
                'wp',
                1,
                true,
                new WillProperties(
                    7,
                    PayloadFormatIndicator::UTF8,
                    100,
                    'text/plain',
                    'rt',
                    "\xAA\xBB",
                    [new UserProperty('u', 'v')]
                )
            ),
            'user',
            "\xDE\xAD"
        );

        $hex = '107000044d51545405ec001e23'
            . '110000000a21001427000004002200051901170026000161000162'
            . '1500016d16000101'
            . '0003636964'
            . '2a18000000070101020000006403000a746578742f706c61696e0800027274'
            . '090002aabb26000175000176'
            . '0002777400027770'
            . '000475736572'
            . '0002dead';

        $this->assertGolden($hex, $packet);
        $this->assertEquals($packet, $codec->decode($this->hex($hex)));
    }

    public function testConnAckGoldenVectors(): void
    {
        $this->assertGolden('2003000000', new ConnAckPacket());

        $this->assertGolden(
            '2003008600',
            new ConnAckPacket(false, ReasonCode::BAD_USER_NAME_OR_PASSWORD)
        );

        $packet = new ConnAckPacket(
            true,
            ReasonCode::SUCCESS,
            new ConnAckProperties(
                60,
                100,
                1,
                true,
                4096,
                'assigned',
                10,
                'ok',
                [new UserProperty('k', 'v')],
                false,
                true,
                false,
                45,
                'ri',
                'sr',
                'am',
                'ad'
            )
        );

        $hex = '204b010048'
            . '110000003c21006424012501270000100012000861737369676e6564'
            . '22000a1f00026f6b2600016b000176280029012a00'
            . '13002d1a000272691c00027372150002616d1600026164';

        $this->assertGolden($hex, $packet);
        $this->assertEquals($packet, $this->codec->decode($this->hex($hex)));
    }

    public function testPublishGoldenVectors(): void
    {
        $this->assertGolden(
            '300b0003612f620068656c6c6f',
            new PublishPacket('a/b', 'hello')
        );

        $packet = new PublishPacket(
            't',
            "\x00\xFF",
            1,
            true,
            true,
            42,
            new PublishProperties(
                PayloadFormatIndicator::UTF8,
                120,
                'ct',
                'r',
                "\x01\x02",
                [new UserProperty('p', 'q')],
                3,
                [7, 300]
            )
        );

        $hex = '3b2c000174002a24'
            . '0101'
            . '0200000078'
            . '230003'
            . '08000172'
            . '0900020102'
            . '26000170000171'
            . '0b07'
            . '0bac02'
            . '0300026374'
            . '00ff';

        $this->assertGolden($hex, $packet);
        $this->assertEquals($packet, $this->codec->decode($this->hex($hex)));

        $aliasPacket = new PublishPacket(
            '',
            'x',
            0,
            false,
            false,
            null,
            new PublishProperties(topicAlias: 5)
        );

        $this->assertGolden('300700000323000578', $aliasPacket);
        $this->assertEquals($aliasPacket, $this->codec->decode($this->hex('300700000323000578')));
    }

    public function testPublishWithMultiByteRemainingLengthGoldenVector(): void
    {
        $payload = str_repeat('x', 200);
        $packet  = new PublishPacket('t', $payload);

        $expected = '30cc0100017400' . str_repeat('78', 200);

        $this->assertGolden($expected, $packet);
        $this->assertEquals($packet, $this->codec->decode($this->hex($expected)));
    }

    public function testPublishAcknowledgementGoldenVectors(): void
    {
        $this->assertGolden('40020001', new PubAckPacket(1));
        $this->assertGolden('4003000a10', new PubAckPacket(10, ReasonCode::NO_MATCHING_SUBSCRIBERS));
        $this->assertGolden(
            '4008000100041f000172',
            new PubAckPacket(1, ReasonCode::SUCCESS, 'r')
        );

        $this->assertGolden('50020001', new PubRecPacket(1));
        $this->assertGolden('5003000291', new PubRecPacket(2, ReasonCode::PACKET_IDENTIFIER_IN_COLLISION));

        $this->assertGolden('62020001', new PubRelPacket(1));
        $this->assertGolden('6203000192', new PubRelPacket(1, ReasonCode::PACKET_IDENTIFIER_NOT_FOUND));

        $this->assertGolden('70020001', new PubCompPacket(1));
        $this->assertGolden('7003000192', new PubCompPacket(1, ReasonCode::PACKET_IDENTIFIER_NOT_FOUND));
    }

    public function testSubscribeGoldenVector(): void
    {
        $packet = new SubscribePacket(
            7,
            [
                new SubscriptionTopic('a/#', 1),
                new SubscriptionTopic('b/+', 2, true, true, RetainHandling::SEND_IF_NEW),
            ],
            5,
            [new UserProperty('k', 'v')]
        );

        $hex = '8218000709'
            . '0b05'
            . '2600016b000176'
            . '0003612f2301'
            . '0003622f2b36';

        $this->assertGolden($hex, $packet);
        $this->assertEquals($packet, $this->codec->decode($this->hex($hex)));
    }

    public function testSubAckGoldenVector(): void
    {
        $packet = new SubAckPacket(
            8,
            [
                ReasonCode::SUCCESS,
                ReasonCode::GRANTED_QOS_1,
                ReasonCode::GRANTED_QOS_2,
                ReasonCode::UNSPECIFIED_ERROR,
                ReasonCode::SHARED_SUBSCRIPTIONS_NOT_SUPPORTED,
            ],
            'r'
        );

        $hex = '900c0008041f000172000102809e';

        $this->assertGolden($hex, $packet);
        $this->assertEquals($packet, $this->codec->decode($this->hex($hex)));
    }

    public function testUnsubscribeGoldenVector(): void
    {
        $packet = new UnsubscribePacket(
            9,
            ['a/#', 'c'],
            [new UserProperty('a', 'b')]
        );

        $hex = 'a212000907260001610001620003612f23000163';

        $this->assertGolden($hex, $packet);
        $this->assertEquals($packet, $this->codec->decode($this->hex($hex)));
    }

    public function testUnsubAckGoldenVector(): void
    {
        $packet = new UnsubAckPacket(
            9,
            [ReasonCode::SUCCESS, ReasonCode::NO_SUBSCRIPTION_EXISTED],
            'r'
        );

        $hex = 'b0090009041f0001720011';

        $this->assertGolden($hex, $packet);
        $this->assertEquals($packet, $this->codec->decode($this->hex($hex)));
    }

    /**
     * Asserts that encoding the packet matches the golden bytes and that decoding
     * the golden bytes yields the same packet.
     */
    private function assertGolden(string $expectedHex, \PhpMqtt\Client\Protocol\Packet $packet): void
    {
        $wire = $this->codec->encode($packet);

        $this->assertSame($expectedHex, bin2hex($wire));
        $this->assertEquals($packet, $this->codec->decode($wire));

        $decoded = $this->codec->decode($this->hex($expectedHex));
        $this->assertSame($expectedHex, bin2hex($this->codec->encode($decoded)));
    }

    /**
     * Converts a hex string to bytes.
     */
    private function hex(string $hex): string
    {
        $bytes = hex2bin($hex);

        $this->assertIsString($bytes);

        return $bytes;
    }
}
