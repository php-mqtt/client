<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Logger;
use PhpMqtt\Client\MessageProcessors\Mqtt311MessageProcessor;
use PhpMqtt\Client\MessageProcessors\Mqtt31MessageProcessor;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PHPUnit\Framework\TestCase;

/**
 * Tests MQTT 3 malformed inbound packet validation for both protocol versions.
 *
 * @package Tests\Unit
 */
class Mqtt3MalformedPacketTest extends TestCase
{
    /**
     * @return array<string, array{Mqtt3ProtocolVersion, int}>
     */
    public function reservedFixedHeaderFlagsProvider(): array
    {
        return $this->forProtocol(Mqtt3ProtocolVersion::MQTT_3_1_1, [
            'CONNECT' => [0x11],
            'CONNACK' => [0x21],
            'PUBACK' => [0x41],
            'PUBREC' => [0x51],
            'PUBREL reserved bit' => [0x61],
            'PUBREL duplicate flag' => [0x6a],
            'PUBREL invalid flag' => [0x63],
            'PUBCOMP' => [0x71],
            'SUBSCRIBE' => [0x80],
            'SUBACK' => [0x91],
            'UNSUBSCRIBE' => [0xa0],
            'UNSUBACK' => [0xb1],
            'PINGREQ' => [0xc1],
            'PINGRESP' => [0xd1],
            'DISCONNECT' => [0xe1],
        ]);
    }

    /**
     * @dataProvider reservedFixedHeaderFlagsProvider
     */
    public function testRejectsReservedFixedHeaderFlagsInMqtt311(
        Mqtt3ProtocolVersion $protocol,
        int $firstByte
    ): void {
        $processor = $this->processorFor($protocol);

        $this->expectException(ProtocolViolationException::class);

        $processor->parseAndValidateMessage(chr($firstByte) . chr(0x00));
    }

    /**
     * MQTT 3.1 marks these fixed-header flag bits as unused (x), so they are not
     * protocol violations for that version even though MQTT 3.1.1 reserves them to zero.
     *
     * @return array<string, array{string, MessageType, int}>
     */
    public function mqtt31UnusedFixedHeaderFlagsProvider(): array
    {
        return [
            'PUBACK' => ["\x4f\x02\x00\x2a", MessageType::PUBLISH_ACKNOWLEDGEMENT, 42],
            'PUBREC' => ["\x5f\x02\x00\x2a", MessageType::PUBLISH_RECEIPT, 42],
            'PUBREL duplicate and retain bits' => ["\x6b\x02\x00\x2a", MessageType::PUBLISH_RELEASE, 42],
            'PUBCOMP' => ["\x7f\x02\x00\x2a", MessageType::PUBLISH_COMPLETE, 42],
            'SUBACK' => ["\x9f\x03\x00\x2a\x00", MessageType::SUBSCRIBE_ACKNOWLEDGEMENT, 42],
            'UNSUBACK' => ["\xbf\x02\x00\x2a", MessageType::UNSUBSCRIBE_ACKNOWLEDGEMENT, 42],
            'PINGRESP' => ["\xdf\x00", MessageType::PING_RESPONSE, 0],
        ];
    }

    /**
     * @dataProvider mqtt31UnusedFixedHeaderFlagsProvider
     */
    public function testMqtt31AcceptsUnusedFixedHeaderFlags(
        string $packet,
        MessageType $expectedType,
        int $expectedMessageId
    ): void {
        $message = $this->processorFor(Mqtt3ProtocolVersion::MQTT_3_1)
            ->parseAndValidateMessage($packet);

        $this->assertSame($expectedType, $message->getType());

        if ($expectedMessageId > 0) {
            $this->assertSame($expectedMessageId, $message->getMessageId());
        }
    }

    public function testMqtt31AcceptsReservedConnackAcknowledgeFlags(): void
    {
        $processor = $this->processorFor(Mqtt3ProtocolVersion::MQTT_3_1);

        $processor->handleConnectAcknowledgement("\x2f\x02\x02\x00");

        $this->addToAssertionCount(1);
    }

    public function testMqtt311RejectsUnusedFixedHeaderFlags(): void
    {
        $processor = $this->processorFor(Mqtt3ProtocolVersion::MQTT_3_1_1);

        $this->expectException(ProtocolViolationException::class);

        $processor->parseAndValidateMessage("\x4f\x02\x00\x2a");
    }

    /**
     * @return array<string, array{Mqtt3ProtocolVersion}>
     */
    public function protocolProvider(): array
    {
        return $this->withProtocols(['default' => []]);
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testRejectsPublishWithQosThree(Mqtt3ProtocolVersion $protocol): void
    {
        $processor = $this->processorFor($protocol);

        $this->expectException(ProtocolViolationException::class);
        $this->expectExceptionMessage('QoS of 3');

        $processor->parseAndValidateMessage(chr(0x36) . chr(0x02) . "\x00\x01");
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testRejectsPublishWithDuplicateFlagAtQosZero(Mqtt3ProtocolVersion $protocol): void
    {
        $processor = $this->processorFor($protocol);

        $this->expectException(ProtocolViolationException::class);
        $this->expectExceptionMessage('DUP flag must be zero for QoS 0');

        $processor->parseAndValidateMessage(chr(0x38) . chr(0x02) . "\x00\x01");
    }

    /**
     * @return array<string, array{Mqtt3ProtocolVersion, string}>
     */
    public function publishWithoutValidPacketIdentifierProvider(): array
    {
        return $this->withProtocols([
            'QoS 1 missing packet identifier' => [chr(0x32) . chr(3) . "\x00\x01a"],
            'QoS 2 missing packet identifier' => [chr(0x34) . chr(3) . "\x00\x01a"],
            'QoS 1 zero packet identifier' => [chr(0x32) . chr(5) . "\x00\x01a\x00\x00"],
            'QoS 2 zero packet identifier' => [chr(0x34) . chr(5) . "\x00\x01a\x00\x00"],
        ]);
    }

    /**
     * @dataProvider publishWithoutValidPacketIdentifierProvider
     */
    public function testRejectsPublishWithMissingOrZeroPacketIdentifier(
        Mqtt3ProtocolVersion $protocol,
        string $packet
    ): void {
        $processor = $this->processorFor($protocol);

        $this->expectException(ProtocolViolationException::class);

        $processor->parseAndValidateMessage($packet);
    }

    /**
     * @return array<string, array{Mqtt3ProtocolVersion, string}>
     */
    public function zeroPacketIdentifierAcknowledgementProvider(): array
    {
        return $this->withProtocols([
            'PUBACK' => ["\x40\x02\x00\x00"],
            'PUBREC' => ["\x50\x02\x00\x00"],
            'PUBREL' => ["\x62\x02\x00\x00"],
            'PUBCOMP' => ["\x70\x02\x00\x00"],
            'SUBACK' => ["\x90\x03\x00\x00\x00"],
            'UNSUBACK' => ["\xb0\x02\x00\x00"],
        ]);
    }

    /**
     * @dataProvider zeroPacketIdentifierAcknowledgementProvider
     */
    public function testRejectsAcknowledgementWithZeroPacketIdentifier(
        Mqtt3ProtocolVersion $protocol,
        string $packet
    ): void {
        $processor = $this->processorFor($protocol);

        $this->expectException(ProtocolViolationException::class);
        $this->expectExceptionMessage('packet identifier must not be zero');

        $processor->parseAndValidateMessage($packet);
    }

    /**
     * @return array<string, array{Mqtt3ProtocolVersion, string}>
     */
    public function malformedAcknowledgementBodyProvider(): array
    {
        return $this->withProtocols([
            'truncated PUBACK' => ["\x40\x01\x00"],
            'oversized PUBACK' => ["\x40\x03\x00\x01\x00"],
            'truncated PUBREC' => ["\x50\x01\x00"],
            'truncated PUBREL' => ["\x62\x01\x00"],
            'truncated PUBCOMP' => ["\x70\x01\x00"],
            'truncated SUBACK' => ["\x90\x02\x00\x01"],
            'truncated UNSUBACK' => ["\xb0\x01\x00"],
        ]);
    }

    /**
     * @dataProvider malformedAcknowledgementBodyProvider
     */
    public function testRejectsMalformedAcknowledgementBodies(
        Mqtt3ProtocolVersion $protocol,
        string $packet
    ): void {
        $processor = $this->processorFor($protocol);

        $this->expectException(InvalidMessageException::class);

        $processor->parseAndValidateMessage($packet);
    }

    /**
     * @return array<string, array{Mqtt3ProtocolVersion, string, string}>
     */
    public function malformedRemainingLengthProvider(): array
    {
        return $this->withProtocols([
            'truncated length field' => [
                "\x30\x80",
                'The passed message could not be decoded.',
            ],
            'more than four length bytes' => [
                "\x30\x80\x80\x80\x80\x01",
                'The remaining length exceeds the maximum length of four bytes.',
            ],
            'non-minimal length encoding' => [
                "\x30\x80\x00",
                'The remaining length is not encoded using the minimum number of bytes.',
            ],
            'truncated packet body' => [
                "\x30\x05\x00\x01a",
                'The passed message could not be decoded.',
            ],
        ]);
    }

    /**
     * @dataProvider malformedRemainingLengthProvider
     */
    public function testRejectsMalformedRemainingLength(
        Mqtt3ProtocolVersion $protocol,
        string $packet,
        string $expectedMessage
    ): void {
        $processor = $this->processorFor($protocol);

        $this->expectException(InvalidMessageException::class);
        $this->expectExceptionMessage($expectedMessage);

        $processor->parseAndValidateMessage($packet);
    }

    /**
     * @return array<string, array{Mqtt3ProtocolVersion, string}>
     */
    public function malformedRemainingLengthFramingProvider(): array
    {
        return $this->withProtocols([
            'more than four length bytes' => ["\x30\x80\x80\x80\x80\x01"],
            'non-minimal length encoding' => ["\x30\x80\x00"],
        ]);
    }

    /**
     * @dataProvider malformedRemainingLengthFramingProvider
     */
    public function testTryFindMessageInBufferRejectsMalformedRemainingLength(
        Mqtt3ProtocolVersion $protocol,
        string $packet
    ): void {
        $processor     = $this->processorFor($protocol);
        $message       = null;
        $requiredBytes = -1;

        $this->expectException(InvalidMessageException::class);

        $processor->tryFindMessageInBuffer($packet, strlen($packet), $message, $requiredBytes);
    }

    /**
     * @return array<string, array{Mqtt3ProtocolVersion, int}>
     */
    public function unexpectedCommandProvider(): array
    {
        return $this->withProtocols([
            'CONNECT' => [0x10],
            'SUBSCRIBE' => [0x82],
            'UNSUBSCRIBE' => [0xa2],
            'PINGREQ' => [0xc0],
            'DISCONNECT' => [0xe0],
        ]);
    }

    /**
     * @dataProvider unexpectedCommandProvider
     */
    public function testRejectsCommandsThatTheBrokerMustNotSend(
        Mqtt3ProtocolVersion $protocol,
        int $firstByte
    ): void {
        $processor = $this->processorFor($protocol);

        $this->expectException(ProtocolViolationException::class);
        $this->expectExceptionMessage('unexpected control packet');

        $processor->parseAndValidateMessage(chr($firstByte) . chr(0x00));
    }

    public function testPublishReleaseDuplicateFlagIsOnlyAcceptedForMqtt31(): void
    {
        $message = $this->processorFor(Mqtt3ProtocolVersion::MQTT_3_1)
            ->parseAndValidateMessage("\x6a\x02\x00\x2a");

        $this->assertSame(MessageType::PUBLISH_RELEASE, $message->getType());
        $this->assertSame(42, $message->getMessageId());

        $this->expectException(ProtocolViolationException::class);

        $this->processorFor(Mqtt3ProtocolVersion::MQTT_3_1_1)
            ->parseAndValidateMessage("\x6a\x02\x00\x2a");
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testRejectsPingResponseWithPayload(Mqtt3ProtocolVersion $protocol): void
    {
        $processor = $this->processorFor($protocol);

        $this->expectException(ProtocolViolationException::class);
        $this->expectExceptionMessage('PINGRESP packet must not contain a payload');

        $processor->parseAndValidateMessage("\xd0\x01\x00");
    }

    /**
     * @return array<string, array{Mqtt3ProtocolVersion, string}>
     */
    public function malformedConnackBodyProvider(): array
    {
        return $this->withProtocols([
            'wrong remaining length' => ["\x20\x03\x00\x00\x00"],
            'truncated body' => ["\x20\x02\x00"],
            'reserved return code' => ["\x20\x02\x00\x06"],
        ]);
    }

    /**
     * @dataProvider malformedConnackBodyProvider
     */
    public function testRejectsMalformedConnackBody(
        Mqtt3ProtocolVersion $protocol,
        string $packet
    ): void {
        $processor = $this->processorFor($protocol);

        try {
            $processor->handleConnectAcknowledgement($packet);
            $this->fail('Expected the malformed CONNACK to be rejected.');
        } catch (ProtocolViolationException|InvalidMessageException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }
    }

    /**
     * @return array<string, array{Mqtt3ProtocolVersion, string}>
     */
    public function malformedConnackFlagsProvider(): array
    {
        return $this->forProtocol(Mqtt3ProtocolVersion::MQTT_3_1_1, [
            'fixed header flags' => ["\x21\x02\x00\x00"],
            'reserved acknowledge flags' => ["\x20\x02\x02\x00"],
            'session present on failure' => ["\x20\x02\x01\x01"],
        ]);
    }

    /**
     * @dataProvider malformedConnackFlagsProvider
     */
    public function testMqtt311RejectsMalformedConnackFlags(
        Mqtt3ProtocolVersion $protocol,
        string $packet
    ): void {
        $processor = $this->processorFor($protocol);

        $this->expectException(ProtocolViolationException::class);

        $processor->handleConnectAcknowledgement($packet);
    }

    /**
     * @return Mqtt3ProtocolVersion[]
     */
    private function protocols(): array
    {
        return [
            Mqtt3ProtocolVersion::MQTT_3_1,
            Mqtt3ProtocolVersion::MQTT_3_1_1,
        ];
    }

    /**
     * Expands protocol-independent cases into one case per protocol version.
     *
     * @param array<string, array<int, mixed>> $cases
     *
     * @return array<string, array<int, mixed>>
     */
    private function withProtocols(array $cases): array
    {
        $combined = [];

        foreach ($this->protocols() as $protocol) {
            $combined = array_merge($combined, $this->forProtocol($protocol, $cases));
        }

        return $combined;
    }

    /**
     * Expands cases for a single protocol version.
     *
     * @param array<string, array<int, mixed>> $cases
     *
     * @return array<string, array<int, mixed>>
     */
    private function forProtocol(Mqtt3ProtocolVersion $protocol, array $cases): array
    {
        $combined = [];

        foreach ($cases as $label => $arguments) {
            $combined[$protocol->value . ' / ' . $label] = array_merge([$protocol], $arguments);
        }

        return $combined;
    }

    private function processorFor(Mqtt3ProtocolVersion $protocol): Mqtt31MessageProcessor
    {
        $logger = new Logger('test.local', 1883, 'test-client');

        return match ($protocol) {
            Mqtt3ProtocolVersion::MQTT_3_1 => new Mqtt31MessageProcessor('test-client', $logger),
            Mqtt3ProtocolVersion::MQTT_3_1_1 => new Mqtt311MessageProcessor('test-client', $logger),
        };
    }
}
