<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Transport;

use InvalidArgumentException;
use PhpMqtt\Client\Exceptions\DataTransferException;

/**
 * Encodes and decodes RFC 6455 WebSocket frames for MQTT binary streams.
 *
 * @package PhpMqtt\Client\Transport
 */
final class WebSocketFrameCodec
{
    public const OPCODE_CONTINUATION = 0x0;
    public const OPCODE_TEXT         = 0x1;
    public const OPCODE_BINARY       = 0x2;
    public const OPCODE_CLOSE        = 0x8;
    public const OPCODE_PING         = 0x9;
    public const OPCODE_PONG         = 0xA;

    public const MAX_PAYLOAD_BYTES = 16 * 1024 * 1024;

    /**
     * Encodes a masked final binary data frame.
     */
    public function encodeBinaryFrame(string $payload, ?string $mask = null): string
    {
        $length = strlen($payload);

        if ($length > self::MAX_PAYLOAD_BYTES) {
            throw new DataTransferException(
                code: DataTransferException::EXCEPTION_TX_DATA,
                error: 'The WebSocket frame payload exceeds the maximum supported size.'
            );
        }

        return $this->encodeFrame(
            final: true,
            opcode: self::OPCODE_BINARY,
            payload: $payload,
            mask: $mask
        );
    }

    /**
     * Encodes a masked final control frame.
     */
    public function encodeControlFrame(int $opcode, string $payload = '', ?string $mask = null): string
    {
        if (!in_array($opcode, [self::OPCODE_CLOSE, self::OPCODE_PING, self::OPCODE_PONG], true)) {
            throw new InvalidArgumentException(message: 'Only close, ping and pong frames can be encoded as control frames.');
        }

        if (strlen($payload) > 125) {
            throw new InvalidArgumentException(message: 'Control frame payloads cannot exceed 125 bytes.');
        }

        return $this->encodeFrame(
            final: true,
            opcode: $opcode,
            payload: $payload,
            mask: $mask
        );
    }

    /**
     * Attempts to decode one unmasked server frame from the given buffer.
     *
     * Returns null when the buffer does not yet contain a complete frame. The
     * consumed length is only updated when a complete frame is returned.
     *
     * @return array{fin: bool, opcode: int, payload: string}|null
     *
     * @throws DataTransferException
     */
    public function decode(string $buffer, ?int &$consumed = null): ?array
    {
        $bufferLength = strlen($buffer);

        if ($bufferLength < 2) {
            return null;
        }

        $firstByte  = ord($buffer[0]);
        $secondByte = ord($buffer[1]);

        $final  = ($firstByte & 0x80) !== 0;
        $opcode = $firstByte & 0x0F;

        if (($firstByte & 0x70) !== 0) {
            throw $this->protocolError('Reserved WebSocket frame bits are set.');
        }

        if (!in_array($opcode, [
            self::OPCODE_CONTINUATION,
            self::OPCODE_TEXT,
            self::OPCODE_BINARY,
            self::OPCODE_CLOSE,
            self::OPCODE_PING,
            self::OPCODE_PONG,
        ], true)) {
            throw $this->protocolError('Unknown WebSocket frame opcode received.');
        }

        if (($secondByte & 0x80) !== 0) {
            throw $this->protocolError('Masked WebSocket frames from the server are not allowed.');
        }

        $length = $secondByte & 0x7F;
        $offset = 2;

        if ($length === 126) {
            if ($bufferLength < 4) {
                return null;
            }

            $length = unpack('n', substr($buffer, 2, 2))[1];
            $offset = 4;

            if ($length < 126) {
                throw $this->protocolError('Non-minimal WebSocket frame payload length encoding.');
            }
        } elseif ($length === 127) {
            if ($bufferLength < 10) {
                return null;
            }

            $length = unpack('J', substr($buffer, 2, 8))[1];

            if (!is_int($length) || $length < 0) {
                throw $this->protocolError('Invalid 64-bit WebSocket frame payload length.');
            }

            $offset = 10;

            if ($length <= 65535) {
                throw $this->protocolError('Non-minimal WebSocket frame payload length encoding.');
            }
        }

        if (in_array($opcode, [self::OPCODE_CLOSE, self::OPCODE_PING, self::OPCODE_PONG], true) && (!$final || $length > 125)) {
            throw $this->protocolError('Invalid WebSocket control frame.');
        }

        if ($length > self::MAX_PAYLOAD_BYTES) {
            throw $this->protocolError('The WebSocket frame payload exceeds the maximum supported size.', 1009);
        }

        if ($bufferLength < $offset + $length) {
            return null;
        }

        $payload = substr($buffer, $offset, $length);

        if ($opcode === self::OPCODE_CLOSE) {
            $this->validateClosePayload($payload);
        }

        $consumed = $offset + $length;

        return [
            'fin' => $final,
            'opcode' => $opcode,
            'payload' => $payload,
        ];
    }

    /**
     * Encodes one masked client frame.
     */
    private function encodeFrame(bool $final, int $opcode, string $payload, ?string $mask): string
    {
        $length = strlen($payload);

        if ($mask === null) {
            $mask = random_bytes(4);
        } elseif (strlen($mask) !== 4) {
            throw new InvalidArgumentException(message: 'A WebSocket masking key must contain exactly four bytes.');
        }

        $firstByte = ($final ? 0x80 : 0x00) | $opcode;

        if ($length < 126) {
            $header = chr($firstByte) . chr(0x80 | $length);
        } elseif ($length <= 65535) {
            $header = chr($firstByte) . chr(0x80 | 126) . pack('n', $length);
        } else {
            $header = chr($firstByte) . chr(0x80 | 127) . pack('J', $length);
        }

        $maskStream = substr(str_repeat($mask, intdiv($length, 4) + 1), 0, $length);
        $masked     = $payload ^ $maskStream;

        return $header . $mask . $masked;
    }

    /**
     * Validates a received close frame payload according to RFC 6455.
     */
    private function validateClosePayload(string $payload): void
    {
        $length = strlen($payload);

        if ($length === 0) {
            return;
        }

        if ($length === 1) {
            throw $this->protocolError('A WebSocket close frame cannot contain a one-byte status code.');
        }

        $statusCode = unpack('n', substr($payload, 0, 2))[1];
        $validCodes = [1000, 1001, 1002, 1003, 1007, 1008, 1009, 1010, 1011, 1012, 1013, 1014];

        if ((!in_array($statusCode, $validCodes, true) && ($statusCode < 3000 || $statusCode > 4999))) {
            throw $this->protocolError('The WebSocket close frame contains an invalid status code.');
        }

        $reason = substr($payload, 2);
        if ($reason !== '' && preg_match('//u', $reason) !== 1) {
            throw $this->protocolError('The WebSocket close frame reason is not valid UTF-8.', 1007);
        }
    }

    /**
     * Creates a protocol-level receive error with its WebSocket close code.
     */
    private function protocolError(string $message, int $closeCode = 1002): WebSocketProtocolException
    {
        return new WebSocketProtocolException(
            webSocketCloseCode: $closeCode,
            error: $message
        );
    }
}
