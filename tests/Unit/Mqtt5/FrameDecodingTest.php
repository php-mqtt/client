<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\Protocol\Mqtt5\Mqtt5PacketCodec;
use PhpMqtt\Client\Protocol\Mqtt5\PingReqPacket;
use PhpMqtt\Client\Protocol\Mqtt5\PingRespPacket;
use PhpMqtt\Client\Protocol\Packet;
use PHPUnit\Framework\TestCase;

/**
 * Tests incremental packet framing through PacketCodec::tryDecode().
 *
 * @package Tests\Unit\Mqtt5
 */
class FrameDecodingTest extends TestCase
{
    private Mqtt5PacketCodec $codec;

    protected function setUp(): void
    {
        $this->codec = new Mqtt5PacketCodec();
    }

    public function testTryDecodeReportsWhenNoLengthCanBeDeterminedYet(): void
    {
        $packet        = null;
        $requiredBytes = 123;

        $this->assertFalse($this->codec->tryDecode('', $packet, $requiredBytes));
        $this->assertNull($packet);
        $this->assertSame($requiredBytes, -1);

        $this->assertFalse($this->codec->tryDecode("\x30", $packet, $requiredBytes));
        $this->assertNull($packet);
        $this->assertSame($requiredBytes, -1);

        $this->assertFalse($this->codec->tryDecode("\x30\xCC", $packet, $requiredBytes));
        $this->assertNull($packet);
        $this->assertSame($requiredBytes, -1);
    }

    public function testTryDecodeWaitsForCompleteMultiByteRemainingLengthPacket(): void
    {
        $wire = "\x30\xCC\x01\x00\x01t\x00" . str_repeat('x', 200);
        $this->assertSame(207, strlen($wire));

        $packet        = null;
        $requiredBytes = -1;

        $this->assertFalse($this->codec->tryDecode(substr($wire, 0, 206), $packet, $requiredBytes));
        $this->assertNull($packet);
        $this->assertSame(207, $requiredBytes);

        $original = $wire;
        $this->assertTrue($this->codec->tryDecode($wire, $packet, $requiredBytes));
        $this->assertInstanceOf(\PhpMqtt\Client\Protocol\Mqtt5\PublishPacket::class, $packet);
        $this->assertSame(207, $requiredBytes);
        $this->assertSame($original, $wire);
        $this->assertSame(str_repeat('x', 200), $packet->payload);
    }

    public function testTryDecodeReturnsFalseForPartialSingleByteRemainingLengthPacket(): void
    {
        $packet        = null;
        $requiredBytes = -1;

        $this->assertFalse($this->codec->tryDecode("\xC0", $packet, $requiredBytes));
        $this->assertNull($packet);
        $this->assertSame($requiredBytes, -1);

        $this->assertTrue($this->codec->tryDecode("\xC0\x00", $packet, $requiredBytes));
        $this->assertInstanceOf(PingReqPacket::class, $packet);
        $this->assertSame(2, $requiredBytes);
    }

    public function testTryDecodeCanStartAtBufferOffset(): void
    {
        $buffer        = "prefix\xC0\x00\xD0\x00";
        $packet        = null;
        $requiredBytes = -1;
        $offset        = strlen('prefix');

        $this->assertTrue($this->codec->tryDecode($buffer, $packet, $requiredBytes, bufferOffset: $offset));
        $this->assertInstanceOf(PingReqPacket::class, $packet);
        $this->assertSame(2, $requiredBytes);

        $offset += $requiredBytes;

        $this->assertTrue($this->codec->tryDecode($buffer, $packet, $requiredBytes, bufferOffset: $offset));
        $this->assertInstanceOf(PingRespPacket::class, $packet);
        $this->assertSame(2, $requiredBytes);

        $this->assertFalse($this->codec->tryDecode($buffer, $packet, $requiredBytes, bufferOffset: $offset + 2));
    }

    public function testTryDecodeRejectsNegativeBufferOffset(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $packet        = null;
        $requiredBytes = -1;

        $this->codec->tryDecode("\xC0\x00", $packet, $requiredBytes, bufferOffset: -1);
    }

    public function testTryDecodeAtOffsetHandlesMultiByteRemainingLengthAndTruncatedBody(): void
    {
        $prefix = 'abc';
        $wire   = "\x30\xCC\x01\x00\x01t\x00" . str_repeat('x', 200);
        $buffer = $prefix . $wire;
        $packet = null;
        $required = -1;

        $this->assertFalse($this->codec->tryDecode(
            substr($buffer, 0, strlen($prefix) + 206),
            $packet,
            $required,
            bufferOffset: strlen($prefix)
        ));
        $this->assertNull($packet);
        $this->assertSame(207, $required);

        $this->assertTrue($this->codec->tryDecode($buffer, $packet, $required, bufferOffset: strlen($prefix)));
        $this->assertInstanceOf(\PhpMqtt\Client\Protocol\Mqtt5\PublishPacket::class, $packet);
        $this->assertSame(207, $required);
        $this->assertSame(str_repeat('x', 200), $packet->payload);

        $this->assertFalse($this->codec->tryDecode($buffer, $packet, $required, bufferOffset: strlen($buffer)));
    }

    public function testTryDecodeOnlyConsumesOneCoalescedPacket(): void
    {
        $buffer        = "\xC0\x00\xD0\x00";
        $packet        = null;
        $requiredBytes = -1;

        $this->assertTrue($this->codec->tryDecode($buffer, $packet, $requiredBytes));
        $this->assertInstanceOf(PingReqPacket::class, $packet);
        $this->assertSame(2, $requiredBytes);

        $this->assertTrue($this->codec->tryDecode(substr($buffer, $requiredBytes), $packet, $requiredBytes));
        $this->assertInstanceOf(PingRespPacket::class, $packet);
        $this->assertSame(2, $requiredBytes);
    }

    public function testTryDecodeValidatesFixedHeaderImmediately(): void
    {
        $this->expectException(InvalidMessageException::class);

        $packet        = null;
        $requiredBytes = -1;

        $this->codec->tryDecode("\xC1", $packet, $requiredBytes);
    }

    public function testTryDecodeRejectsMalformedRemainingLengths(): void
    {
        foreach (["\xC0\x80\x00", "\xC0\x80\x80\x80\x80\x01"] as $buffer) {
            try {
                $packet        = null;
                $requiredBytes = -1;

                $this->codec->tryDecode($buffer, $packet, $requiredBytes);
                $this->fail('Expected malformed remaining length to be rejected.');
            } catch (InvalidMessageException $exception) {
                $this->assertStringContainsString('remaining length', $exception->getMessage());
            }
        }
    }

    public function testTryDecodeValidatesCompletedPacketBody(): void
    {
        $this->expectException(InvalidMessageException::class);

        $packet        = null;
        $requiredBytes = -1;

        $this->codec->tryDecode("\xC0\x01\x00", $packet, $requiredBytes);
    }

    public function testDecodeDoesNotAcceptMultiplePacketsInOneCall(): void
    {
        $this->expectException(InvalidMessageException::class);

        $this->codec->decode("\xC0\x00\xD0\x00");
    }

    public function testDecodeDoesNotAllowInterfacePacketWithoutCodecImplementation(): void
    {
        $packet = new class () implements Packet {
            public function getType(): \PhpMqtt\Client\MessageType
            {
                return \PhpMqtt\Client\MessageType::PING_REQUEST;
            }
        };

        $this->expectException(\PhpMqtt\Client\Exceptions\ProtocolViolationException::class);

        $this->codec->encode($packet);
    }
}
