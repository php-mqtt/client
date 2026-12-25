<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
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
use PhpMqtt\Client\Protocol\Mqtt5\PublishPacket;
use PhpMqtt\Client\Protocol\Mqtt5\SubAckPacket;
use PhpMqtt\Client\Protocol\Mqtt5\SubscribePacket;
use PhpMqtt\Client\Protocol\Mqtt5\SubscriptionTopic;
use PhpMqtt\Client\Protocol\Mqtt5\UnsubAckPacket;
use PhpMqtt\Client\Protocol\Mqtt5\UnsubscribePacket;
use PhpMqtt\Client\Protocol\Mqtt5\WillMessage;
use PhpMqtt\Client\Protocol\Mqtt5\WillProperties;
use PhpMqtt\Client\Protocol\Packet;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\UserProperty;
use PHPUnit\Framework\TestCase;

/**
 * Tests packet-specific property, reason code and field validation during encoding.
 *
 * @package Tests\Unit\Mqtt5
 */
class PropertyValidationTest extends TestCase
{
    private Mqtt5PacketCodec $codec;

    protected function setUp(): void
    {
        $this->codec = new Mqtt5PacketCodec();
    }

    public function testConnectPropertyValidationOnEncode(): void
    {
        $invalidProperties = [
            new ConnectProperties(sessionExpiryInterval: -1),
            new ConnectProperties(sessionExpiryInterval: 4_294_967_296),
            new ConnectProperties(receiveMaximum: 0),
            new ConnectProperties(receiveMaximum: 65_536),
            new ConnectProperties(maximumPacketSize: 0),
            new ConnectProperties(maximumPacketSize: 4_294_967_296),
            new ConnectProperties(topicAliasMaximum: -1),
            new ConnectProperties(topicAliasMaximum: 65_536),
            new ConnectProperties(authenticationMethod: ''),
            new ConnectProperties(authenticationData: 'data'),
            new ConnectProperties(userProperties: ['not a user property']),
        ];

        foreach ($invalidProperties as $properties) {
            $this->assertEncodeRejects(
                new ConnectPacket('cid', false, 0, $properties),
                ProtocolViolationException::class
            );
        }

        $this->assertEncodeRejects(
            new ConnectPacket('cid', false, 0, new ConnectProperties(userProperties: [new UserProperty("\xFF", 'v')])),
            InvalidMessageException::class
        );
    }

    public function testConnectFieldValidationOnEncode(): void
    {
        $invalidPackets = [
            new ConnectPacket('cid', false, -1),
            new ConnectPacket('cid', false, 65_536),
            new ConnectPacket('cid', false, 0, new ConnectProperties(), new WillMessage('a/#', 'payload')),
            new ConnectPacket('cid', false, 0, new ConnectProperties(), new WillMessage('', 'payload')),
            new ConnectPacket('cid', false, 0, new ConnectProperties(), new WillMessage('wt', 'payload', 3)),
            new ConnectPacket('cid', false, 0, new ConnectProperties(), new WillMessage('wt', 'payload', -1)),
        ];

        foreach ($invalidPackets as $packet) {
            $this->assertEncodeRejects($packet, ProtocolViolationException::class);
        }

        $malformedPackets = [
            new ConnectPacket("\xFF"),
            new ConnectPacket("a\x00b"),
            new ConnectPacket('cid', false, 0, new ConnectProperties(), null, "\xFF"),
        ];

        foreach ($malformedPackets as $packet) {
            $this->assertEncodeRejects($packet, InvalidMessageException::class);
        }
    }

    public function testWillPropertyValidationOnEncode(): void
    {
        $invalidProperties = [
            new WillProperties(willDelayInterval: -1),
            new WillProperties(willDelayInterval: 4_294_967_296),
            new WillProperties(messageExpiryInterval: -1),
            new WillProperties(messageExpiryInterval: 4_294_967_296),
            new WillProperties(responseTopic: 'a/#'),
            new WillProperties(responseTopic: ''),
            new WillProperties(correlationData: str_repeat('a', 65_536)),
            new WillProperties(userProperties: ['invalid']),
        ];

        foreach ($invalidProperties as $props) {
            $packet = new ConnectPacket(
                'cid',
                false,
                0,
                new ConnectProperties(),
                new WillMessage('wt', 'wp', 0, false, $props)
            );

            $this->assertEncodeRejects($packet, ProtocolViolationException::class);
        }

        $this->assertEncodeRejects(
            new ConnectPacket(
                'cid',
                false,
                0,
                new ConnectProperties(),
                new WillMessage('wt', 'wp', 0, false, new WillProperties(contentType: "\xFF"))
            ),
            InvalidMessageException::class
        );

        $this->assertEncodeRejects(
            new ConnectPacket(
                'cid',
                false,
                0,
                new ConnectProperties(),
                new WillMessage('wt', str_repeat('a', 65_536))
            ),
            InvalidMessageException::class
        );
    }

    public function testConnAckPropertyValidationOnEncode(): void
    {
        $invalidProperties = [
            new ConnAckProperties(maximumQos: 2),
            new ConnAckProperties(maximumQos: -1),
            new ConnAckProperties(receiveMaximum: 0),
            new ConnAckProperties(receiveMaximum: 65_536),
            new ConnAckProperties(maximumPacketSize: 0),
            new ConnAckProperties(maximumPacketSize: 4_294_967_296),
            new ConnAckProperties(topicAliasMaximum: 65_536),
            new ConnAckProperties(serverKeepAlive: 65_536),
            new ConnAckProperties(sessionExpiryInterval: -1),
            new ConnAckProperties(authenticationMethod: ''),
            new ConnAckProperties(authenticationData: 'data'),
            new ConnAckProperties(userProperties: ['invalid']),
        ];

        foreach ($invalidProperties as $properties) {
            $this->assertEncodeRejects(
                new ConnAckPacket(true, ReasonCode::SUCCESS, $properties),
                ProtocolViolationException::class
            );
        }

        $this->assertEncodeRejects(
            new ConnAckPacket(
                false,
                ReasonCode::SUCCESS,
                new ConnAckProperties(assignedClientIdentifier: "\xFF")
            ),
            InvalidMessageException::class
        );
    }

    public function testConnAckRejectsSessionPresentOnFailure(): void
    {
        $this->assertEncodeRejects(
            new ConnAckPacket(true, ReasonCode::NOT_AUTHORIZED),
            ProtocolViolationException::class
        );
    }

    public function testPublishFieldValidationOnEncode(): void
    {
        $invalidPackets = [
            new PublishPacket('t', 'p', 3),
            new PublishPacket('t', 'p', -1),
            new PublishPacket('t', 'p', 0, true),
            new PublishPacket('', 'p'),
            new PublishPacket('a/#', 'p'),
            new PublishPacket('t/$+', 'p'),
            new PublishPacket('t', 'p', 0, false, false, 1),
            new PublishPacket('t', 'p', 1, false, false, null),
            new PublishPacket('t', 'p', 1, false, false, 0),
            new PublishPacket('t', 'p', 1, false, false, 65_536),
        ];

        foreach ($invalidPackets as $packet) {
            $this->assertEncodeRejects($packet, ProtocolViolationException::class);
        }

        $this->assertEncodeRejects(new PublishPacket("\xFF", 'p'), InvalidMessageException::class);
    }

    public function testAcknowledgementValidationOnEncode(): void
    {
        $ackPackets = [
            new PubAckPacket(1),
            new PubRecPacket(1),
            new PubRelPacket(1),
            new PubCompPacket(1),
        ];

        foreach ($ackPackets as $packet) {
            foreach ([0, 65_536] as $packetId) {
                $class = get_class($packet);
                $this->assertEncodeRejects(new $class($packetId), ProtocolViolationException::class);
            }

            $class = get_class($packet);
            $this->assertEncodeRejects(
                new $class(1, ReasonCode::SUCCESS, "\xFF"),
                InvalidMessageException::class
            );
            $this->assertEncodeRejects(
                new $class(1, ReasonCode::SUCCESS, null, ['invalid']),
                ProtocolViolationException::class
            );
        }
    }

    public function testSubscribeValidationOnEncode(): void
    {
        $invalidPackets = [
            new SubscribePacket(0, [new SubscriptionTopic('a')]),
            new SubscribePacket(65_536, [new SubscriptionTopic('a')]),
            new SubscribePacket(1, []),
            new SubscribePacket(1, [new SubscriptionTopic('a/#/b')]),
            new SubscribePacket(1, [new SubscriptionTopic('')]),
            new SubscribePacket(1, [new SubscriptionTopic('a', 3)]),
            new SubscribePacket(1, [new SubscriptionTopic('a', -1)]),
            new SubscribePacket(1, [new SubscriptionTopic('$share/g/a', 0, true)]),
            new SubscribePacket(1, [new SubscriptionTopic('a')], 0),
            new SubscribePacket(1, [new SubscriptionTopic('a')], 268_435_456),
            new SubscribePacket(1, [new SubscriptionTopic('a')], null, ['invalid']),
            new SubscribePacket(1, ['not a subscription topic']),
        ];

        foreach ($invalidPackets as $packet) {
            $this->assertEncodeRejects($packet, ProtocolViolationException::class);
        }

        $this->assertEncodeRejects(
            new SubscribePacket(1, [new SubscriptionTopic("\xFF")]),
            InvalidMessageException::class
        );
    }

    public function testUnsubscribeValidationOnEncode(): void
    {
        $invalidPackets = [
            new UnsubscribePacket(0, ['a']),
            new UnsubscribePacket(65_536, ['a']),
            new UnsubscribePacket(1, []),
            new UnsubscribePacket(1, ['a/#/b']),
            new UnsubscribePacket(1, ['']),
            new UnsubscribePacket(1, ['a'], ['invalid']),
            new UnsubscribePacket(1, ['a'], [new UserProperty("\xFF", 'v')]),
        ];

        foreach ($invalidPackets as $index => $packet) {
            if ($index === 6) {
                $this->assertEncodeRejects($packet, InvalidMessageException::class);
            } else {
                $this->assertEncodeRejects($packet, ProtocolViolationException::class);
            }
        }

        $this->assertEncodeRejects(
            new UnsubscribePacket(1, [42]),
            ProtocolViolationException::class
        );
    }

    public function testSubAckAndUnsubAckValidationOnEncode(): void
    {
        $invalidPackets = [
            new SubAckPacket(0, [ReasonCode::SUCCESS]),
            new SubAckPacket(1, []),
            new SubAckPacket(1, ['not a reason code']),
            new SubAckPacket(1, [ReasonCode::SUCCESS], null, ['invalid']),
            new UnsubAckPacket(0, [ReasonCode::SUCCESS]),
            new UnsubAckPacket(1, []),
            new UnsubAckPacket(1, ['not a reason code']),
            new UnsubAckPacket(1, [ReasonCode::SUCCESS], null, ['invalid']),
        ];

        foreach ($invalidPackets as $packet) {
            $this->assertEncodeRejects($packet, ProtocolViolationException::class);
        }

        $this->assertEncodeRejects(
            new SubAckPacket(1, [ReasonCode::SUCCESS], "\xFF"),
            InvalidMessageException::class
        );
        $this->assertEncodeRejects(
            new UnsubAckPacket(1, [ReasonCode::SUCCESS], "\xFF"),
            InvalidMessageException::class
        );
    }

    public function testDisconnectValidationOnEncode(): void
    {
        $invalidPackets = [
            new DisconnectPacket(ReasonCode::SUCCESS, -1),
            new DisconnectPacket(ReasonCode::SUCCESS, 4_294_967_296),
            new DisconnectPacket(ReasonCode::SUCCESS, null, null, ['invalid']),
        ];

        foreach ($invalidPackets as $packet) {
            $this->assertEncodeRejects($packet, ProtocolViolationException::class);
        }

        $this->assertEncodeRejects(
            new DisconnectPacket(ReasonCode::SUCCESS, null, "\xFF"),
            InvalidMessageException::class
        );
        $this->assertEncodeRejects(
            new DisconnectPacket(ReasonCode::SUCCESS, null, null, [], "\xFF"),
            InvalidMessageException::class
        );
    }

    public function testAuthValidationOnEncode(): void
    {
        $invalidPackets = [
            new AuthPacket(ReasonCode::CONTINUE_AUTHENTICATION),
            new AuthPacket(ReasonCode::REAUTHENTICATE),
            new AuthPacket(ReasonCode::SUCCESS, null, 'data'),
            new AuthPacket(ReasonCode::SUCCESS, ''),
            new AuthPacket(ReasonCode::SUCCESS, 'm', null, null, ['invalid']),
        ];

        foreach ($invalidPackets as $packet) {
            $this->assertEncodeRejects($packet, ProtocolViolationException::class);
        }

        $this->assertEncodeRejects(
            new AuthPacket(ReasonCode::SUCCESS, 'm', null, "\xFF"),
            InvalidMessageException::class
        );
    }

    public function testConnAckAcceptsAllAndRejectsInvalidReasonCodes(): void
    {
        $valid = [
            ReasonCode::SUCCESS,
            ReasonCode::UNSPECIFIED_ERROR,
            ReasonCode::MALFORMED_PACKET,
            ReasonCode::PROTOCOL_ERROR,
            ReasonCode::IMPLEMENTATION_SPECIFIC_ERROR,
            ReasonCode::UNSUPPORTED_PROTOCOL_VERSION,
            ReasonCode::CLIENT_IDENTIFIER_NOT_VALID,
            ReasonCode::BAD_USER_NAME_OR_PASSWORD,
            ReasonCode::NOT_AUTHORIZED,
            ReasonCode::SERVER_UNAVAILABLE,
            ReasonCode::SERVER_BUSY,
            ReasonCode::BANNED,
            ReasonCode::BAD_AUTHENTICATION_METHOD,
            ReasonCode::TOPIC_NAME_INVALID,
            ReasonCode::PACKET_TOO_LARGE,
            ReasonCode::QUOTA_EXCEEDED,
            ReasonCode::PAYLOAD_FORMAT_INVALID,
            ReasonCode::RETAIN_NOT_SUPPORTED,
            ReasonCode::QOS_NOT_SUPPORTED,
            ReasonCode::USE_ANOTHER_SERVER,
            ReasonCode::SERVER_MOVED,
            ReasonCode::CONNECTION_RATE_EXCEEDED,
        ];

        $this->assertReasonCodeSet(
            $valid,
            static fn (ReasonCode $code): Packet => new ConnAckPacket(false, $code)
        );
    }

    public function testAcknowledgementPacketsAcceptAllAndRejectInvalidReasonCodes(): void
    {
        $publishAck = [
            ReasonCode::SUCCESS,
            ReasonCode::NO_MATCHING_SUBSCRIBERS,
            ReasonCode::UNSPECIFIED_ERROR,
            ReasonCode::IMPLEMENTATION_SPECIFIC_ERROR,
            ReasonCode::NOT_AUTHORIZED,
            ReasonCode::TOPIC_NAME_INVALID,
            ReasonCode::PACKET_IDENTIFIER_IN_COLLISION,
            ReasonCode::QUOTA_EXCEEDED,
            ReasonCode::PAYLOAD_FORMAT_INVALID,
        ];

        $this->assertReasonCodeSet(
            $publishAck,
            static fn (ReasonCode $code): Packet => new PubAckPacket(1, $code)
        );
        $this->assertReasonCodeSet(
            $publishAck,
            static fn (ReasonCode $code): Packet => new PubRecPacket(1, $code)
        );

        $release = [ReasonCode::SUCCESS, ReasonCode::PACKET_IDENTIFIER_NOT_FOUND];

        $this->assertReasonCodeSet(
            $release,
            static fn (ReasonCode $code): Packet => new PubRelPacket(1, $code)
        );
        $this->assertReasonCodeSet(
            $release,
            static fn (ReasonCode $code): Packet => new PubCompPacket(1, $code)
        );
    }

    public function testSubAckAcceptsAllAndRejectsInvalidReasonCodes(): void
    {
        $valid = [
            ReasonCode::SUCCESS,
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
        ];

        $this->assertReasonCodeSet(
            $valid,
            static fn (ReasonCode $code): Packet => new SubAckPacket(1, [$code])
        );
    }

    public function testUnsubAckAcceptsAllAndRejectsInvalidReasonCodes(): void
    {
        $valid = [
            ReasonCode::SUCCESS,
            ReasonCode::NO_SUBSCRIPTION_EXISTED,
            ReasonCode::UNSPECIFIED_ERROR,
            ReasonCode::IMPLEMENTATION_SPECIFIC_ERROR,
            ReasonCode::NOT_AUTHORIZED,
            ReasonCode::TOPIC_FILTER_INVALID,
            ReasonCode::PACKET_IDENTIFIER_IN_COLLISION,
        ];

        $this->assertReasonCodeSet(
            $valid,
            static fn (ReasonCode $code): Packet => new UnsubAckPacket(1, [$code])
        );
    }

    public function testDisconnectAcceptsAllValidAndRejectsInvalidReasonCodes(): void
    {
        // Hard-coded MQTT 5.0 DISCONNECT reason codes rather than deriving the
        // expected set from the implementation under test.
        $valid = [
            ReasonCode::SUCCESS,
            ReasonCode::DISCONNECT_WITH_WILL_MESSAGE,
            ReasonCode::UNSPECIFIED_ERROR,
            ReasonCode::MALFORMED_PACKET,
            ReasonCode::PROTOCOL_ERROR,
            ReasonCode::IMPLEMENTATION_SPECIFIC_ERROR,
            ReasonCode::NOT_AUTHORIZED,
            ReasonCode::BAD_AUTHENTICATION_METHOD,
            ReasonCode::SERVER_BUSY,
            ReasonCode::SERVER_SHUTTING_DOWN,
            ReasonCode::KEEP_ALIVE_TIMEOUT,
            ReasonCode::SESSION_TAKEN_OVER,
            ReasonCode::TOPIC_FILTER_INVALID,
            ReasonCode::TOPIC_NAME_INVALID,
            ReasonCode::RECEIVE_MAXIMUM_EXCEEDED,
            ReasonCode::TOPIC_ALIAS_INVALID,
            ReasonCode::PACKET_TOO_LARGE,
            ReasonCode::MESSAGE_RATE_TOO_HIGH,
            ReasonCode::QUOTA_EXCEEDED,
            ReasonCode::ADMINISTRATIVE_ACTION,
            ReasonCode::PAYLOAD_FORMAT_INVALID,
            ReasonCode::RETAIN_NOT_SUPPORTED,
            ReasonCode::QOS_NOT_SUPPORTED,
            ReasonCode::USE_ANOTHER_SERVER,
            ReasonCode::SERVER_MOVED,
            ReasonCode::SHARED_SUBSCRIPTIONS_NOT_SUPPORTED,
            ReasonCode::CONNECTION_RATE_EXCEEDED,
            ReasonCode::MAXIMUM_CONNECT_TIME,
            ReasonCode::SUBSCRIPTION_IDENTIFIERS_NOT_SUPPORTED,
            ReasonCode::WILDCARD_SUBSCRIPTIONS_NOT_SUPPORTED,
        ];

        $this->assertReasonCodeSet(
            $valid,
            static fn (ReasonCode $code): Packet => new DisconnectPacket($code)
        );
    }

    public function testAuthAcceptsAllValidAndRejectsInvalidReasonCodes(): void
    {
        $valid = [
            ReasonCode::SUCCESS,
            ReasonCode::CONTINUE_AUTHENTICATION,
            ReasonCode::REAUTHENTICATE,
        ];

        $this->assertReasonCodeSet(
            $valid,
            static fn (ReasonCode $code): Packet => new AuthPacket($code, 'm')
        );
    }

    public function testAcknowledgementPacketsRejectDisallowedPropertiesOnDecode(): void
    {
        $propertySection = "\x05\x11\x00\x00\x00\x01"; // session expiry, not allowed in any acknowledgement

        foreach ([0x40, 0x50, 0x62, 0x70] as $firstByte) {
            $body = "\x00\x01\x00" . $propertySection;

            try {
                $this->codec->decode(chr($firstByte) . chr(strlen($body)) . $body);
                $this->fail('Expected disallowed acknowledgement property to be rejected.');
            } catch (ProtocolViolationException $exception) {
                $this->assertStringContainsString('session expiry interval', $exception->getMessage());
            }
        }
    }

    public function testDecodeRejectsEmptyAuthenticationMethod(): void
    {
        $connectBody = "\x00\x04MQTT\x05\x00\x00\x00\x03\x15\x00\x00\x00";

        try {
            $this->codec->decode(chr(0x10) . chr(strlen($connectBody)) . $connectBody);
            $this->fail('Expected empty authentication method in CONNECT to be rejected.');
        } catch (ProtocolViolationException $exception) {
            $this->assertStringContainsString('authentication method', strtolower($exception->getMessage()));
        }

        $authBody = "\x00\x03\x15\x00\x00";

        $this->expectException(ProtocolViolationException::class);
        $this->codec->decode(chr(0xF0) . chr(strlen($authBody)) . $authBody);
    }

    /**
     * Asserts that all valid reason codes encode and decode for a packet factory,
     * and that every other ReasonCode case is rejected during encoding.
     *
     * @param ReasonCode[] $validCodes
     */
    private function assertReasonCodeSet(array $validCodes, \Closure $factory): void
    {
        $validValues = array_map(static fn (ReasonCode $code): int => $code->value, $validCodes);

        foreach ($validCodes as $reasonCode) {
            $packet  = $factory($reasonCode);
            $wire    = $this->codec->encode($packet);
            $decoded = $this->codec->decode($wire);

            $this->assertSame($wire, $this->codec->encode($decoded));
        }

        foreach (ReasonCode::cases() as $reasonCode) {
            if (in_array($reasonCode->value, $validValues, true)) {
                continue;
            }

            $this->assertEncodeRejects($factory($reasonCode), ProtocolViolationException::class);
        }
    }

    /**
     * Asserts that encoding the packet throws the expected exception class.
     */
    private function assertEncodeRejects(Packet $packet, string $exceptionClass): void
    {
        try {
            $this->codec->encode($packet);
            $this->fail(sprintf('Expected %s to be thrown.', $exceptionClass));
        } catch (\Throwable $exception) {
            $this->assertInstanceOf($exceptionClass, $exception);
        }
    }
}
