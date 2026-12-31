<?php

declare(strict_types=1);

namespace Tests\Unit\Transport;

use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\Transport\WebSocketFrameCodec;
use PhpMqtt\Client\Transport\WebSocketProtocolException;
use PHPUnit\Framework\TestCase;

/**
 * Tests the RFC 6455 WebSocket frame codec without sockets.
 *
 * @package Tests\Unit\Transport
 */
class WebSocketFrameCodecTest extends TestCase
{
    private WebSocketFrameCodec $codec;

    protected function setUp(): void
    {
        parent::setUp();

        $this->codec = new WebSocketFrameCodec();
    }

    public function testEncodesRfcExampleMaskedHelloFrameAsBinary(): void
    {
        $frame = $this->codec->encodeBinaryFrame('Hello', "\x37\xfa\x21\x3d");

        $this->assertSame('828537fa213d7f9f4d5158', bin2hex($frame));
    }

    public function testDecodesUnmaskedServerBinaryFrame(): void
    {
        $consumed = -1;
        $frame    = $this->codec->decode("\x82\x05Hello", $consumed);

        $this->assertSame(['fin' => true, 'opcode' => 0x2, 'payload' => 'Hello'], $frame);
        $this->assertSame(7, $consumed);
    }

    public function testIncompletePrefixesReturnNullWithoutAdvancingConsumedLength(): void
    {
        $frame = "\x82\x05Hello";

        foreach (range(0, strlen($frame) - 1) as $prefixLength) {
            $consumed = -1;
            $result   = $this->codec->decode(substr($frame, 0, $prefixLength), $consumed);

            $this->assertNull($result, sprintf('Prefix length %d must be incomplete.', $prefixLength));
            $this->assertSame(-1, $consumed);
        }
    }

    /**
     * @dataProvider payloadLengthProvider
     */
    public function testEncodesMaskedBinaryFramesForSupportedPayloadLengths(int $length): void
    {
        $payload = str_repeat('x', $length);
        $encoded = $this->codec->encodeBinaryFrame($payload, "\x01\x02\x03\x04");

        $this->assertSame(0x82, ord($encoded[0]));

        $lengthCode = ord($encoded[1]) & 0x7F;
        if ($length < 126) {
            $this->assertSame($length, $lengthCode);
            $offset = 2;
        } elseif ($length <= 65535) {
            $this->assertSame(126, $lengthCode);
            $this->assertSame($length, unpack('n', substr($encoded, 2, 2))[1]);
            $offset = 4;
        } else {
            $this->assertSame(127, $lengthCode);
            $this->assertSame($length, unpack('J', substr($encoded, 2, 8))[1]);
            $offset = 10;
        }

        $this->assertSame("\x01\x02\x03\x04", substr($encoded, $offset, 4));
        $mask     = substr($encoded, $offset, 4);
        $masked   = substr($encoded, $offset + 4);
        $unmasked = $masked ^ substr(str_repeat($mask, intdiv($length, 4) + 1), 0, $length);

        $this->assertSame($payload, $unmasked);
        $this->assertSame($offset + 4 + $length, strlen($encoded));
    }

    /**
     * @dataProvider payloadLengthProvider
     */
    public function testDecodesServerFramesForSupportedPayloadLengths(int $length): void
    {
        $payload = str_repeat('x', $length);

        if ($length < 126) {
            $encoded = "\x82" . chr($length) . $payload;
        } elseif ($length <= 65535) {
            $encoded = "\x82\x7e" . pack('n', $length) . $payload;
        } else {
            $encoded = "\x82\x7f" . pack('J', $length) . $payload;
        }

        $decoded = $this->codec->decode($encoded, $consumed);

        $this->assertSame(['fin' => true, 'opcode' => 0x2, 'payload' => $payload], $decoded);
        $this->assertSame(strlen($encoded), $consumed);
    }

    /**
     * @return array<string, array{int}>
     */
    public function payloadLengthProvider(): array
    {
        return [
            'seven bit' => [125],
            'sixteen bit minimum' => [126],
            'sixteen bit maximum' => [65535],
            'sixty-four bit minimum' => [65536],
        ];
    }

    public function testDecodesConcatenatedFramesWithExactConsumedLengths(): void
    {
        $first  = "\x82\x03abc";
        $second = "\x81\x02de";

        $consumed = -1;
        $frame    = $this->codec->decode($first . $second, $consumed);

        $this->assertSame(['fin' => true, 'opcode' => 0x2, 'payload' => 'abc'], $frame);
        $this->assertSame(strlen($first), $consumed);

        $remaining = substr($first . $second, $consumed);
        $frame     = $this->codec->decode($remaining, $consumed);

        $this->assertSame(['fin' => true, 'opcode' => 0x1, 'payload' => 'de'], $frame);
        $this->assertSame(strlen($second), $consumed);
    }

    /**
     * @dataProvider malformedServerFrameProvider
     */
    public function testRejectsMalformedServerFrames(string $frame): void
    {
        $this->expectException(DataTransferException::class);
        $this->expectExceptionCode(DataTransferException::EXCEPTION_RX_DATA);

        $this->codec->decode($frame, $consumed);
    }

    /**
     * @return array<string, array{string}>
     */
    public function malformedServerFrameProvider(): array
    {
        return [
            'reserved bit' => ["\xc2\x00"],
            'unknown opcode' => ["\x83\x00"],
            'masked server frame' => ["\x82\x81\x00\x00\x00\x00a"],
            'fragmented ping' => ["\x09\x00"],
            'oversized ping' => ["\x89\x7e\x01\x00" . str_repeat('x', 256)],
            'high bit length' => ["\x82\x7f\x80\x00\x00\x00\x00\x00\x00\x00"],
        ];
    }

    public function testRejectsDecodedFrameAboveMaximumPayloadLength(): void
    {
        $this->expectException(DataTransferException::class);
        $this->expectExceptionCode(DataTransferException::EXCEPTION_RX_DATA);

        $this->codec->decode("\x82\x7f\x00\x00\x00\x00\x01\x00\x00\x01");
    }

    /**
     * @dataProvider nonMinimalLengthFrameProvider
     */
    public function testRejectsNonMinimalPayloadLengthEncodings(string $frame): void
    {
        $this->expectException(WebSocketProtocolException::class);
        $this->expectExceptionCode(DataTransferException::EXCEPTION_RX_DATA);
        $this->expectExceptionMessage('Non-minimal');

        $this->codec->decode($frame, $consumed);
    }

    /**
     * @return array<string, array{string}>
     */
    public function nonMinimalLengthFrameProvider(): array
    {
        return [
            'sixteen bit encoding for five bytes' => ["\x82\x7e\x00\x05Hello"],
            'sixty-four bit encoding for one byte' => ["\x82\x7f\x00\x00\x00\x00\x00\x00\x00\x01a"],
        ];
    }

    /**
     * @dataProvider invalidClosePayloadProvider
     */
    public function testRejectsInvalidClosePayloads(string $payload, int $expectedCloseCode): void
    {
        $frame = "\x88" . chr(strlen($payload)) . $payload;

        try {
            $this->codec->decode($frame, $consumed);
            $this->fail('Expected invalid close payload to be rejected.');
        } catch (WebSocketProtocolException $exception) {
            $this->assertSame(DataTransferException::EXCEPTION_RX_DATA, $exception->getCode());
            $this->assertSame($expectedCloseCode, $exception->getWebSocketCloseCode());
        }
    }

    /**
     * @return array<string, array{string, int}>
     */
    public function invalidClosePayloadProvider(): array
    {
        return [
            'one byte status' => ["\x03", 1002],
            'reserved status 1005' => [pack('n', 1005), 1002],
            'reserved status 1004' => [pack('n', 1004), 1002],
            'reserved status 1010' => [pack('n', 1010), 1002],
            'invalid status 999' => [pack('n', 999), 1002],
            'invalid UTF-8 reason' => [pack('n', 1000) . "\xc3\x28", 1007],
        ];
    }

    public function testControlFrameEncodingRejectsInvalidOpcodes(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->codec->encodeControlFrame(0x2);
    }

    public function testControlFrameEncodingRejectsOversizedPayload(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->codec->encodeControlFrame(0x9, str_repeat('x', 126));
    }

    public function testControlFrameEncodingMasksPayload(): void
    {
        $frame = $this->codec->encodeControlFrame(0x9, 'ping', "\x01\x02\x03\x04");

        $this->assertSame(0x89, ord($frame[0]));
        $this->assertSame(0x84, ord($frame[1]));
        $this->assertSame("\x01\x02\x03\x04", substr($frame, 2, 4));
    }
}
