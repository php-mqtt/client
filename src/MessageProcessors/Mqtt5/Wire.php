<?php

declare(strict_types=1);

namespace PhpMqtt\Client\MessageProcessors\Mqtt5;

use PhpMqtt\Client\Concerns\TranscodesData;
use PhpMqtt\Client\Exceptions\InvalidMessageException;

/**
 * Reads fields from a complete packet body and encodes MQTT 5 data types.
 *
 * @internal
 * @package PhpMqtt\Client\MessageProcessors\Mqtt5
 */
final class Wire
{
    use TranscodesData;

    private int $offset = 0;

    public function __construct(private string $data = '')
    {
    }

    public function remaining(): int
    {
        return strlen($this->data) - $this->offset;
    }

    public function read(int $length): string
    {
        if ($length < 0 || $length > $this->remaining()) {
            throw new InvalidMessageException('Field exceeds the MQTT packet or property boundary.');
        }

        $bytes         = substr($this->data, $this->offset, $length);
        $this->offset += $length;

        return $bytes;
    }

    /**
     * On 32-bit PHP the upper half of the unsigned range needs a float.
     * All four-byte integers are represented exactly by a double.
     */
    public function readFourByteInteger(): int|float
    {
        $parts = unpack('nhigh/nlow', $this->read(4));

        return $parts['high'] * 65536 + $parts['low'];
    }

    public function encodeFourByteInteger(int|float $value): string
    {
        if ($value < 0 || $value > 0xffffffff || floor($value) !== (float) $value) {
            throw new InvalidMessageException('MQTT four byte integer out of range.');
        }

        return pack('nn', (int) ($value / 65536), (int) fmod($value, 65536));
    }

    public function readVariableInteger(): int
    {
        $value = 0;
        for ($shift = 0; $shift <= 21; $shift += 7) {
            $byte   = ord($this->read(1));
            $value |= ($byte & 0x7f) << $shift;
            if ($byte < 128) {
                if ($shift > 0 && $byte === 0) {
                    throw new InvalidMessageException('Non-minimal MQTT variable byte integer.');
                }

                return $value;
            }
        }

        throw new InvalidMessageException('MQTT variable byte integer exceeds four bytes.');
    }

    public function encodeVariableInteger(int $value): string
    {
        if ($value < 0 || $value > 268435455) {
            throw new InvalidMessageException('MQTT variable byte integer out of range.');
        }

        return $this->encodeMessageLength($value);
    }

    public function readBinary(): string
    {
        return $this->read(unpack('n', $this->read(2))[1]);
    }

    public function encodeBinary(string $value): string
    {
        if (strlen($value) > 65535) {
            throw new InvalidMessageException('MQTT binary data exceeds 65535 bytes.');
        }

        return $this->buildLengthPrefixedString($value);
    }

    public function readString(): string
    {
        return self::validateString($this->readBinary());
    }

    public function encodeString(string $value): string
    {
        return $this->encodeBinary(self::validateString($value));
    }

    private static function validateString(string $value): string
    {
        if (str_contains($value, "\0") || !preg_match('//u', $value)) {
            throw new InvalidMessageException('Invalid MQTT UTF-8 encoded string.');
        }

        return $value;
    }
}
