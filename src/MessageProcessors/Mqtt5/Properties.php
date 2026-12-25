<?php

declare(strict_types=1);

namespace PhpMqtt\Client\MessageProcessors\Mqtt5;

use PhpMqtt\Client\Exceptions\InvalidMessageException;

/**
 * Encodes and decodes the length-prefixed MQTT 5 property section (section 2.2.2).
 * A list of [identifier, value] pairs preserves order and repeated User Properties.
 *
 * @internal
 * @package PhpMqtt\Client\MessageProcessors\Mqtt5
 */
final class Properties
{
    private const USER_PROPERTY           = 0x26;
    private const SUBSCRIPTION_IDENTIFIER = 0x0b;

    private const ALLOWED = [
        'CONNECT' => [0x11, 0x15, 0x16, 0x17, 0x19, 0x21, 0x22, 0x27],
        'CONNACK' => [
            0x11, 0x12, 0x13, 0x15, 0x16, 0x1a, 0x1c, 0x1f, 0x21, 0x22,
            0x24, 0x25, 0x27, 0x28, 0x29, 0x2a,
        ],
        'WILL' => [0x01, 0x02, 0x03, 0x08, 0x09, 0x18],
        'PUBLISH' => [0x01, 0x02, 0x03, 0x08, 0x09, 0x0b, 0x23],
        'PUBACK' => [0x1f],
        'PUBREC' => [0x1f],
        'PUBREL' => [0x1f],
        'PUBCOMP' => [0x1f],
        'SUBSCRIBE' => [0x0b],
        'SUBACK' => [0x1f],
        'UNSUBSCRIBE' => [],
        'UNSUBACK' => [0x1f],
        'DISCONNECT' => [0x11, 0x1c, 0x1f],
        'AUTH' => [0x15, 0x16, 0x1f]
    ];

    public static function decode(string $packet, Wire $input): array
    {
        $allowed    = self::allowed($packet);
        $length     = $input->readVariableInteger();
        $section    = new Wire($input->read($length));
        $properties = [];
        $seen       = [];

        while ($section->remaining() > 0) {
            $id = $section->readVariableInteger();
            self::checkIdentifier($packet, $allowed, $id, $seen);
            $value = match (self::type($id)) {
                'byte' => ord($section->read(1)),
                'uint16' => unpack('n', $section->read(2))[1],
                'uint32' => $section->readFourByteInteger(),
                'variable' => $section->readVariableInteger(),
                'binary' => $section->readBinary(),
                'pair' => [$section->readString(), $section->readString()],
                default => $section->readString(),
            };
            self::checkValue($id, $value);
            $properties[] = [$id, $value];
        }

        return $properties;
    }

    public static function encode(string $packet, array $properties): string
    {
        $allowed = self::allowed($packet);
        $wire    = new Wire();
        $section = '';
        $seen    = [];

        foreach ($properties as $property) {
            if (!is_array($property) || array_keys($property) !== [0, 1] || !is_int($property[0])) {
                throw new InvalidMessageException('Expected an MQTT property identifier and value.');
            }

            [$id, $value] = $property;
            self::checkIdentifier($packet, $allowed, $id, $seen);
            self::checkValue($id, $value);
            $section .= $wire->encodeVariableInteger($id);
            $section .= match (self::type($id)) {
                'byte' => chr($value),
                'uint16' => pack('n', $value),
                'uint32' => $wire->encodeFourByteInteger($value),
                'variable' => $wire->encodeVariableInteger($value),
                'binary' => $wire->encodeBinary($value),
                'pair' => $wire->encodeString($value[0]) . $wire->encodeString($value[1]),
                default => $wire->encodeString($value),
            };
        }

        return $wire->encodeVariableInteger(strlen($section)) . $section;
    }

    private static function allowed(string $packet): array
    {
        return self::ALLOWED[$packet] ?? throw new InvalidMessageException('Unexpected property section for ' . $packet);
    }

    private static function checkIdentifier(string $packet, array $allowed, int $id, array &$seen): void
    {
        if ($id === self::USER_PROPERTY) {
            return;
        }

        if (!in_array($id, $allowed, true)) {
            throw new InvalidMessageException(sprintf('Invalid property 0x%02X for %s.', $id, $packet));
        }

        if (isset($seen[$id]) && !($packet === 'PUBLISH' && $id === self::SUBSCRIPTION_IDENTIFIER)) {
            throw new InvalidMessageException(sprintf('Duplicate property 0x%02X for %s.', $id, $packet));
        }

        $seen[$id] = true;
    }

    private static function type(int $id): string
    {
        return match ($id) {
            0x01, 0x17, 0x19, 0x24, 0x25, 0x28, 0x29, 0x2a => 'byte',
            0x13, 0x21, 0x22, 0x23 => 'uint16',
            0x02, 0x11, 0x18, 0x27 => 'uint32',
            self::SUBSCRIPTION_IDENTIFIER => 'variable',
            0x09, 0x16 => 'binary',
            self::USER_PROPERTY => 'pair',
            0x08 => 'topic',
            default => 'string',
        };
    }

    private static function checkValue(int $id, mixed $value): void
    {
        $valid = match (self::type($id)) {
            'byte' => $value === 0 || $value === 1,
            'uint16' => is_int($value) && $value >= 0 && $value <= 65535,
            'uint32' => is_int($value) || (PHP_INT_SIZE === 4 && is_float($value) && $value > PHP_INT_MAX),
            'variable' => is_int($value) && $value > 0,
            'topic' => is_string($value) && $value !== '' && strpbrk($value, '#+') === false,
            'pair' => is_array($value) && array_keys($value) === [0, 1] && is_string($value[0]) && is_string($value[1]),
            default => is_string($value),
        };

        if (!$valid || ($value === 0 && in_array($id, [0x21, 0x23, 0x27], true))) {
            throw new InvalidMessageException(sprintf('Invalid value for property 0x%02X.', $id));
        }
    }
}
