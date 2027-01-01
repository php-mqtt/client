<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;

/**
 * Stateless helpers for encoding and validating MQTT 5 wire primitives.
 *
 * All methods are pure functions over strings and integers. They do not keep
 * connection or parsing state and are shared by the packet encoders and the
 * packet decoders.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class Wire
{
    public const MAX_VARIABLE_BYTE_INTEGER = 268_435_455;

    /**
     * Encodes an MQTT 5 Variable Byte Integer using the minimum number of bytes.
     */
    public static function encodeVariableByteInteger(int $value): string
    {
        if ($value < 0 || $value > self::MAX_VARIABLE_BYTE_INTEGER) {
            throw new \InvalidArgumentException(sprintf(
                'A variable byte integer must be in the range of 0 to %d, got %d.',
                self::MAX_VARIABLE_BYTE_INTEGER,
                $value
            ));
        }

        $encoded = '';

        do {
            $byte     = $value % 128;
            $value    = intdiv(num1: $value, num2: 128);
            $encoded .= chr($value > 0 ? $byte | 0x80 : $byte);
        } while ($value > 0);

        return $encoded;
    }

    /**
     * Encodes an MQTT 5 Two Byte Integer.
     */
    public static function encodeTwoByteInteger(int $value): string
    {
        if ($value < 0 || $value > 65_535) {
            throw new \InvalidArgumentException(sprintf(
                'A two byte integer must be in the range of 0 to 65535, got %d.',
                $value
            ));
        }

        return pack('n', $value);
    }

    /**
     * Encodes an MQTT 5 Four Byte Integer.
     */
    public static function encodeFourByteInteger(int $value): string
    {
        if ($value < 0 || $value > 4_294_967_295) {
            throw new \InvalidArgumentException(sprintf(
                'A four byte integer must be in the range of 0 to 4294967295, got %d.',
                $value
            ));
        }

        return pack('N', $value);
    }

    /**
     * Validates and encodes an MQTT 5 UTF-8 Encoded String.
     */
    public static function encodeUtf8String(string $value, string $field = 'UTF-8 string'): string
    {
        self::validateUtf8String($value, $field);

        if (strlen($value) > 65_535) {
            throw new InvalidMessageException(sprintf(
                'The %s exceeds the maximum length of 65535 bytes.',
                $field
            ));
        }

        return pack('n', strlen($value)) . $value;
    }

    /**
     * Encodes an MQTT 5 Binary Data field.
     */
    public static function encodeBinaryData(string $value, string $field = 'binary data'): string
    {
        if (strlen($value) > 65_535) {
            throw new InvalidMessageException(sprintf(
                'The %s exceeds the maximum length of 65535 bytes.',
                $field
            ));
        }

        return pack('n', strlen($value)) . $value;
    }

    /**
     * Validates that a string is a well-formed MQTT 5 UTF-8 Encoded String.
     *
     * MQTT 5 forbids the null character, UTF-16 surrogate code points and
     * Unicode noncharacters in addition to malformed or overlong UTF-8.
     *
     * @throws InvalidMessageException If the string is not valid MQTT UTF-8.
     */
    public static function validateUtf8String(string $value, string $field = 'UTF-8 string', bool $mqttString = true): void
    {
        $length = strlen($value);

        // Fast path for the common case: pure ASCII is valid UTF-8, and the only
        // ASCII code point forbidden in MQTT UTF-8 Encoded Strings is U+0000.
        if ($mqttString) {
            if (preg_match('/[\x00\x80-\xFF]/', $value) === 0) {
                return;
            }
        } elseif (preg_match('/[\x80-\xFF]/', $value) === 0) {
            return;
        }

        $offset = 0;

        while ($offset < $length) {
            [$codePoint, $bytes] = self::decodeCodePoint($value, $offset, $length, $field);

            self::assertValidCodePoint($codePoint, $bytes, $field, $mqttString);

            $offset += $bytes;
        }
    }

    /**
     * Decodes a single UTF-8 code point starting at the given byte offset.
     *
     * @return array{0: int, 1: int} The decoded code point and the number of bytes it occupies.
     *
     * @throws InvalidMessageException If the byte sequence is truncated or not valid UTF-8.
     */
    private static function decodeCodePoint(string $value, int $offset, int $length, string $field): array
    {
        $first = ord($value[$offset]);

        if ($first <= 0x7F) {
            $codePoint = $first;
            $bytes     = 1;
        } elseif ($first >= 0xC2 && $first <= 0xDF) {
            $codePoint = $first & 0x1F;
            $bytes     = 2;
        } elseif ($first >= 0xE0 && $first <= 0xEF) {
            $codePoint = $first & 0x0F;
            $bytes     = 3;
        } elseif ($first >= 0xF0 && $first <= 0xF4) {
            $codePoint = $first & 0x07;
            $bytes     = 4;
        } else {
            throw new InvalidMessageException(sprintf('The %s contains invalid UTF-8.', $field));
        }

        if ($offset + $bytes > $length) {
            throw new InvalidMessageException(sprintf('The %s contains truncated UTF-8.', $field));
        }

        for ($index = 1; $index < $bytes; $index++) {
            $continuation = ord($value[$offset + $index]);

            if (($continuation & 0xC0) !== 0x80) {
                throw new InvalidMessageException(sprintf('The %s contains invalid UTF-8.', $field));
            }

            $codePoint = ($codePoint << 6) | ($continuation & 0x3F);
        }

        return [$codePoint, $bytes];
    }

    /**
     * Validates a decoded code point against the MQTT UTF-8 Encoded String rules.
     *
     * @throws InvalidMessageException If the code point violates the UTF-8 encoding rules.
     */
    private static function assertValidCodePoint(int $codePoint, int $bytes, string $field, bool $mqttString): void
    {
        if (($bytes === 2 && $codePoint < 0x80)
            || ($bytes === 3 && $codePoint < 0x800)
            || ($bytes === 4 && $codePoint < 0x10000)
        ) {
            throw new InvalidMessageException(sprintf('The %s contains overlong UTF-8.', $field));
        }

        if ($codePoint > 0x10FFFF) {
            throw new InvalidMessageException(sprintf('The %s contains an invalid code point.', $field));
        }

        if ($codePoint >= 0xD800 && $codePoint <= 0xDFFF) {
            throw new InvalidMessageException(sprintf('The %s contains a UTF-16 surrogate code point.', $field));
        }

        if ($mqttString && $codePoint === 0) {
            throw new InvalidMessageException(sprintf('The %s contains a null character.', $field));
        }

        if ($mqttString
            && (($codePoint >= 0xFDD0 && $codePoint <= 0xFDEF)
                || ($codePoint & 0xFFFF) === 0xFFFE
                || ($codePoint & 0xFFFF) === 0xFFFF)
        ) {
            throw new InvalidMessageException(sprintf('The %s contains a Unicode noncharacter.', $field));
        }
    }

    /**
     * Validates an MQTT 5 payload declared as well-formed UTF-8.
     *
     * Payload UTF-8 rules are the RFC 3629 encoding rules; unlike an MQTT UTF-8
     * Encoded String, a payload may contain U+0000 and Unicode noncharacters.
     *
     * @throws InvalidMessageException If the payload is not valid UTF-8.
     */
    public static function validateUtf8Payload(string $value, string $field = 'UTF-8 payload'): void
    {
        self::validateUtf8String($value, $field, false);
    }

    /**
     * Validates an MQTT 5 Topic Name.
     *
     * @throws InvalidMessageException If the topic name is not valid MQTT UTF-8.
     * @throws ProtocolViolationException If the topic name violates MQTT topic rules.
     */
    public static function validateTopicName(string $topicName, string $field = 'topic name', bool $allowEmpty = false): void
    {
        if ($topicName === '') {
            if ($allowEmpty) {
                return;
            }

            throw new ProtocolViolationException(sprintf('The %s must not be empty', $field));
        }

        self::validateUtf8String($topicName, $field);

        if (strpbrk($topicName, '+#') !== false) {
            throw new ProtocolViolationException(sprintf('The %s must not contain wildcard characters', $field));
        }
    }

    /**
     * Validates an MQTT 5 Topic Filter.
     *
     * @throws InvalidMessageException If the topic filter is not valid MQTT UTF-8.
     * @throws ProtocolViolationException If the topic filter violates MQTT wildcard rules.
     */
    public static function validateTopicFilter(string $topicFilter, string $field = 'topic filter'): void
    {
        if ($topicFilter === '') {
            throw new ProtocolViolationException(sprintf('The %s must not be empty', $field));
        }

        self::validateUtf8String($topicFilter, $field);

        if (str_starts_with(haystack: $topicFilter, needle: '$share/')) {
            $sharedParts = explode(separator: '/', string: $topicFilter, limit: 3);

            if (count($sharedParts) < 3
                || $sharedParts[1] === ''
                || $sharedParts[2] === ''
                || str_contains(haystack: $sharedParts[1], needle: '+')
                || str_contains(haystack: $sharedParts[1], needle: '#')
            ) {
                throw new ProtocolViolationException(sprintf(
                    'The %s contains an invalid shared subscription',
                    $field
                ));
            }
        }

        $levels    = explode(separator: '/', string: $topicFilter);
        $lastIndex = array_key_last($levels);

        foreach ($levels as $index => $level) {
            if (str_contains(haystack: $level, needle: '#') && ($level !== '#' || $index !== $lastIndex)) {
                throw new ProtocolViolationException(sprintf('The %s contains an invalid multi-level wildcard', $field));
            }

            if (str_contains(haystack: $level, needle: '+') && $level !== '+') {
                throw new ProtocolViolationException(sprintf('The %s contains an invalid single-level wildcard', $field));
            }
        }
    }
}
