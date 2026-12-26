<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\Exceptions\InvalidMessageException;

/**
 * Sequential reader over an MQTT 5 wire buffer.
 *
 * The reader never reads beyond the length of its buffer and reports truncated
 * or non-minimal fields as malformed messages.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class WireReader
{
    /**
     * The number of bytes consumed from the buffer.
     */
    private int $offset = 0;

    /**
     * Creates a new reader for the given buffer.
     */
    public function __construct(
        private readonly string $data,
    )
    {
    }

    /**
     * Returns the number of unread bytes.
     */
    public function remaining(): int
    {
        return strlen($this->data) - $this->offset;
    }

    /**
     * Returns whether all bytes have been consumed.
     */
    public function isConsumed(): bool
    {
        return $this->offset >= strlen($this->data);
    }

    /**
     * Reads one byte.
     */
    public function readByte(string $field = 'byte'): int
    {
        return ord($this->readBytes(length: 1, field: $field));
    }

    /**
     * Reads a Two Byte Integer.
     */
    public function readTwoByteInteger(string $field = 'two byte integer'): int
    {
        $bytes = $this->readBytes(length: 2, field: $field);

        return (ord($bytes[0]) << 8) | ord($bytes[1]);
    }

    /**
     * Reads a Four Byte Integer.
     */
    public function readFourByteInteger(string $field = 'four byte integer'): int
    {
        $bytes = $this->readBytes(length: 4, field: $field);

        return (ord($bytes[0]) << 24)
            | (ord($bytes[1]) << 16)
            | (ord($bytes[2]) << 8)
            | ord($bytes[3]);
    }

    /**
     * Reads a Variable Byte Integer.
     *
     * The encoded value must use the minimum number of bytes and may not exceed
     * four bytes, as required by MQTT 5.
     */
    public function readVariableByteInteger(string $field = 'variable byte integer'): int
    {
        $value      = 0;
        $multiplier = 1;
        $bytesRead  = 0;
        $lastByte   = 0;

        while (true) {
            if ($this->remaining() < 1) {
                throw new InvalidMessageException(sprintf('The %s is truncated.', $field));
            }

            $lastByte = $this->readByte($field);
            $bytesRead++;

            $value += ($lastByte & 0x7F) * $multiplier;

            if (($lastByte & 0x80) === 0) {
                break;
            }

            if ($bytesRead >= 4) {
                throw new InvalidMessageException(sprintf('The %s exceeds the maximum length of four bytes.', $field));
            }

            $multiplier *= 128;
        }

        if ($bytesRead > 1 && $lastByte === 0) {
            throw new InvalidMessageException(sprintf('The %s is not encoded using the minimum number of bytes.', $field));
        }

        return $value;
    }

    /**
     * Reads an MQTT 5 UTF-8 Encoded String.
     */
    public function readUtf8String(string $field = 'UTF-8 string'): string
    {
        $length = $this->readTwoByteInteger($field . ' length');
        $value  = $this->readBytes($length, $field);

        Wire::validateUtf8String($value, $field);

        return $value;
    }

    /**
     * Reads an MQTT 5 Binary Data field.
     */
    public function readBinaryData(string $field = 'binary data'): string
    {
        $length = $this->readTwoByteInteger($field . ' length');

        return $this->readBytes($length, $field);
    }

    /**
     * Reads the given number of bytes.
     */
    public function readBytes(int $length, string $field = 'data'): string
    {
        if ($length < 0 || $this->remaining() < $length) {
            throw new InvalidMessageException(sprintf('The %s is truncated.', $field));
        }

        $bytes         = substr($this->data, $this->offset, $length);
        $this->offset += $length;

        return $bytes;
    }

    /**
     * Reads all remaining bytes.
     */
    public function readRemaining(): string
    {
        return $this->readBytes($this->remaining());
    }

    /**
     * Ensures no unread bytes remain in the buffer.
     */
    public function assertConsumed(string $context): void
    {
        if (!$this->isConsumed()) {
            throw new InvalidMessageException(sprintf(
                'The %s contains %d unexpected trailing byte(s).',
                $context,
                $this->remaining()
            ));
        }
    }
}
