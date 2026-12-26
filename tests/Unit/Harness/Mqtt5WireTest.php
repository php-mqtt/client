<?php

declare(strict_types=1);

namespace Tests\Unit\Harness;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tests\Harness\Mqtt5Wire;

/**
 * Tests the independent MQTT 5 wire helpers used by the test harness.
 *
 * @package Tests\Unit\Harness
 */
class Mqtt5WireTest extends TestCase
{
    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public function variableByteIntegerProvider(): array
    {
        return [
            'zero'          => [0, '00'],
            'one'           => [1, '01'],
            '127'           => [127, '7f'],
            '128'           => [128, '8001'],
            '16383'         => [16383, 'ff7f'],
            '16384'         => [16384, '808001'],
            '2097151'       => [2097151, 'ffff7f'],
            '2097152'       => [2097152, '80808001'],
            '268435455'     => [268435455, 'ffffff7f'],
        ];
    }

    /**
     * @dataProvider variableByteIntegerProvider
     */
    public function testVariableByteIntegerRoundTrips(int $value, string $hex): void
    {
        $encoded = Mqtt5Wire::encodeVariableByteInteger($value);

        $this->assertSame($hex, bin2hex($encoded));

        $offset = 0;
        $this->assertSame($value, Mqtt5Wire::decodeVariableByteInteger($encoded, $offset));
        $this->assertSame($offset, strlen($encoded));
    }

    public function testVariableByteIntegerRejectsOutOfRangeValues(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Mqtt5Wire::encodeVariableByteInteger(268435456);
    }

    public function testVariableByteIntegerRejectsTruncatedInput(): void
    {
        $offset = 0;

        $this->expectException(InvalidArgumentException::class);

        Mqtt5Wire::decodeVariableByteInteger("\x80", $offset);
    }

    public function testVariableByteIntegerRejectsMoreThanFourBytes(): void
    {
        $offset = 0;

        $this->expectException(InvalidArgumentException::class);

        Mqtt5Wire::decodeVariableByteInteger("\x80\x80\x80\x80\x01", $offset);
    }

    public function testConnectGoldenBytes(): void
    {
        $packet = Mqtt5Wire::connect('c', cleanStart: true, keepAlive: 60);

        $this->assertSame('100e00044d5154540502003c00000163', bin2hex($packet));
    }

    public function testConnectWithWillUsernameAndPasswordRoundTrips(): void
    {
        $packet = Mqtt5Wire::connect(
            'client-1',
            cleanStart: false,
            keepAlive: 30,
            properties: ['sessionExpiryInterval' => 120, 'receiveMaximum' => 5],
            will: [
                'topic'      => 'will/topic',
                'payload'    => "bye\x00binary",
                'qos'        => 1,
                'retain'     => true,
                'properties' => ['willDelayInterval' => 10, 'payloadFormatIndicator' => 1],
            ],
            username: 'user',
            password: "secret\x00pass"
        );

        $decoded = Mqtt5Wire::decodeConnect($packet);

        $this->assertSame('MQTT', $decoded['protocolName']);
        $this->assertSame(5, $decoded['protocolLevel']);
        $this->assertFalse($decoded['cleanStart']);
        $this->assertSame(30, $decoded['keepAlive']);
        $this->assertSame(['sessionExpiryInterval' => 120, 'receiveMaximum' => 5], $decoded['properties']);
        $this->assertSame('client-1', $decoded['clientId']);
        $this->assertTrue($decoded['willFlag']);
        $this->assertSame(1, $decoded['willQos']);
        $this->assertTrue($decoded['willRetain']);
        $this->assertSame('will/topic', $decoded['will']['topic']);
        $this->assertSame("bye\x00binary", $decoded['will']['payload']);
        $this->assertSame(['willDelayInterval' => 10, 'payloadFormatIndicator' => 1], $decoded['will']['properties']);
        $this->assertSame('user', $decoded['username']);
        $this->assertSame("secret\x00pass", $decoded['password']);
    }

    public function testConnackGoldenBytesWithCapabilities(): void
    {
        $packet = Mqtt5Wire::connack(true, 0, [
            'receiveMaximum'    => 20,
            'topicAliasMaximum' => 10,
            'maximumPacketSize' => 10485760,
        ]);

        $this->assertSame('200e01000b21001422000a2700a00000', bin2hex($packet));

        $decoded = Mqtt5Wire::decodeConnack($packet);

        $this->assertTrue($decoded['sessionPresent']);
        $this->assertSame(0, $decoded['reasonCode']);
        $this->assertSame([
            'receiveMaximum'    => 20,
            'topicAliasMaximum' => 10,
            'maximumPacketSize' => 10485760,
        ], $decoded['properties']);
    }

    public function testPublishGoldenBytes(): void
    {
        $qos0 = Mqtt5Wire::publish('a/b', 'hi');

        $this->assertSame('30080003612f62006869', bin2hex($qos0));

        $qos1 = Mqtt5Wire::publish('a/b', 'hi', qos: 1, dup: true, packetId: 7, properties: ['messageExpiryInterval' => 60]);

        $this->assertSame('3a0f0003612f62000705020000003c6869', bin2hex($qos1));

        $decoded = Mqtt5Wire::decodePublish($qos1);

        $this->assertTrue($decoded['dup']);
        $this->assertSame(1, $decoded['qos']);
        $this->assertFalse($decoded['retain']);
        $this->assertSame('a/b', $decoded['topic']);
        $this->assertSame(7, $decoded['packetId']);
        $this->assertSame(['messageExpiryInterval' => 60], $decoded['properties']);
        $this->assertSame('hi', $decoded['payload']);
    }

    public function testPublishRequiresPacketIdentifierForQosAboveZero(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Mqtt5Wire::publish('a/b', 'hi', qos: 1);
    }

    public function testAcknowledgementGoldenBytesUseShortenedAndFullForms(): void
    {
        $this->assertSame('40020001', bin2hex(Mqtt5Wire::puback(1)));
        $this->assertSame('4003000110', bin2hex(Mqtt5Wire::puback(1, 0x10)));
        $this->assertSame('4009000110051f00026e6f', bin2hex(Mqtt5Wire::puback(1, 0x10, ['reasonString' => 'no'])));
        $this->assertSame('400400010000', bin2hex(Mqtt5Wire::puback(1, 0, [], true)));
        $this->assertSame('50020001', bin2hex(Mqtt5Wire::pubrec(1)));
        $this->assertSame('62020002', bin2hex(Mqtt5Wire::pubrel(2)));
        $this->assertSame('70020003', bin2hex(Mqtt5Wire::pubcomp(3)));

        $decoded = Mqtt5Wire::decodeAck(Mqtt5Wire::puback(1, 0x10, ['reasonString' => 'no']));

        $this->assertSame(Mqtt5Wire::PUBACK, $decoded['type']);
        $this->assertSame(1, $decoded['packetId']);
        $this->assertSame(0x10, $decoded['reasonCode']);
        $this->assertSame(['reasonString' => 'no'], $decoded['properties']);

        $shortened = Mqtt5Wire::decodeAck(Mqtt5Wire::puback(1));

        $this->assertSame(0, $shortened['reasonCode']);
        $this->assertSame([], $shortened['properties']);
    }

    public function testSubscribeSubackUnsubscribeAndUnsubackGoldenBytes(): void
    {
        $subscribe = Mqtt5Wire::subscribe(3, [['a/#', Mqtt5Wire::subscriptionOptions(1)]]);

        $this->assertSame('82090003000003612f2301', bin2hex($subscribe));

        $decodedSubscribe = Mqtt5Wire::decodeSubscribe($subscribe);

        $this->assertSame(3, $decodedSubscribe['packetId']);
        $this->assertSame('a/#', $decodedSubscribe['subscriptions'][0]['filter']);
        $this->assertSame(1, $decodedSubscribe['subscriptions'][0]['qos']);

        $suback = Mqtt5Wire::suback(3, [0x01, 0x80]);

        $this->assertSame('90050003000180', bin2hex($suback));
        $this->assertSame([0x01, 0x80], Mqtt5Wire::decodeSuback($suback)['reasonCodes']);

        $unsubscribe = Mqtt5Wire::unsubscribe(4, ['a/b']);

        $this->assertSame('a2080004000003612f62', bin2hex($unsubscribe));
        $this->assertSame(['a/b'], Mqtt5Wire::decodeUnsubscribe($unsubscribe)['filters']);

        $unsuback = Mqtt5Wire::unsuback(4, [0x00, 0x11]);

        $this->assertSame('b0050004000011', bin2hex($unsuback));
        $this->assertSame([0x00, 0x11], Mqtt5Wire::decodeUnsuback($unsuback)['reasonCodes']);
    }

    public function testPingDisconnectAndAuthGoldenBytes(): void
    {
        $this->assertSame('c000', bin2hex(Mqtt5Wire::pingreq()));
        $this->assertSame('d000', bin2hex(Mqtt5Wire::pingresp()));
        $this->assertSame('e000', bin2hex(Mqtt5Wire::disconnect()));
        $this->assertSame('e0018e', bin2hex(Mqtt5Wire::disconnect(0x8E)));
        $this->assertSame('e0068e041c000178', bin2hex(Mqtt5Wire::disconnect(0x8E, ['serverReference' => 'x'])));
        $this->assertSame('f000', bin2hex(Mqtt5Wire::auth()));
        $this->assertSame('f006180415000158', bin2hex(Mqtt5Wire::auth(0x18, ['authenticationMethod' => 'X'])));

        $this->assertSame(0x8E, Mqtt5Wire::decodeDisconnect(Mqtt5Wire::disconnect(0x8E))['reasonCode']);
        $this->assertSame(['serverReference' => 'x'], Mqtt5Wire::decodeDisconnect(Mqtt5Wire::disconnect(0x8E, ['serverReference' => 'x']))['properties']);
        $this->assertSame(0x18, Mqtt5Wire::decodeAuth(Mqtt5Wire::auth(0x18, ['authenticationMethod' => 'X']))['reasonCode']);
    }

    public function testPropertiesRoundTripAllSupportedTypes(): void
    {
        $properties = [
            'payloadFormatIndicator'          => 1,
            'messageExpiryInterval'           => 30,
            'contentType'                     => 'text/plain',
            'responseTopic'                   => 'response/topic',
            'correlationData'                 => "\x00\x01\x02",
            'subscriptionIdentifier'          => [1, 200],
            'sessionExpiryInterval'           => 120,
            'assignedClientIdentifier'        => 'assigned',
            'serverKeepAlive'                 => 45,
            'authenticationMethod'            => 'PLAIN',
            'authenticationData'              => 'data',
            'requestProblemInformation'       => 1,
            'willDelayInterval'               => 5,
            'requestResponseInformation'      => 0,
            'responseInformation'             => 'info',
            'serverReference'                 => 'other:1883',
            'reasonString'                    => 'reason',
            'receiveMaximum'                  => 10,
            'topicAliasMaximum'               => 5,
            'topicAlias'                      => 2,
            'maximumQos'                      => 1,
            'retainAvailable'                 => 1,
            'userProperty'                    => [['key', 'value'], ['other', 'pair']],
            'maximumPacketSize'               => 65535,
            'wildcardSubscriptionAvailable'   => 1,
            'subscriptionIdentifierAvailable' => 1,
            'sharedSubscriptionAvailable'     => 0,
        ];

        $encoded = Mqtt5Wire::encodeProperties($properties);
        $offset  = 0;

        $this->assertSame($properties, Mqtt5Wire::decodeProperties($encoded, $offset));
        $this->assertSame($offset, strlen($encoded));
    }

    public function testParsePacketsSplitsCoalescedPacketsAndKeepsRemainder(): void
    {
        $first  = Mqtt5Wire::connack();
        $second = Mqtt5Wire::publish('a/b', 'hi');
        $third  = Mqtt5Wire::pingresp();

        $buffer = $first . $second . substr($third, 0, 1);

        $result = Mqtt5Wire::parsePackets($buffer);

        $this->assertCount(2, $result['packets']);
        $this->assertSame($first, $result['packets'][0]['raw']);
        $this->assertSame($second, $result['packets'][1]['raw']);
        $this->assertSame(substr($third, 0, 1), $result['remainder']);

        $rest = Mqtt5Wire::parsePackets($result['remainder'] . substr($third, 1));

        $this->assertCount(1, $rest['packets']);
        $this->assertSame($third, $rest['packets'][0]['raw']);
        $this->assertSame('', $rest['remainder']);
    }

    public function testParsePacketsReturnsEmptyRemainderForIncompleteHeader(): void
    {
        $result = Mqtt5Wire::parsePackets("\x20");

        $this->assertSame([], $result['packets']);
        $this->assertSame("\x20", $result['remainder']);
    }

    public function testParsePacketsRejectsMalformedRemainingLength(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Mqtt5Wire::parsePackets("\x20\x80\x80\x80\x80\x01");
    }

    public function testParsePacketRejectsTrailingBytes(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Mqtt5Wire::parsePacket(Mqtt5Wire::pingresp() . Mqtt5Wire::pingresp());
    }

    public function testDecodePropertiesRejectsUnknownPropertyIdentifier(): void
    {
        $offset = 0;

        $this->expectException(InvalidArgumentException::class);

        Mqtt5Wire::decodeProperties("\x01\x7f", $offset);
    }
}
