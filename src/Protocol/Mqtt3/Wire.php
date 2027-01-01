<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt3;

/**
 * Stateless validation helpers for MQTT 3 wire strings and topics.
 *
 * MQTT 3.1 and MQTT 3.1.1 use the UTF-8 encoded string rules of MQTT 3.1.1
 * section 1.5.3: well-formed UTF-8 without U+0000 and at most 65535 bytes.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt3
 */
final class Wire
{
    public const MAX_STRING_LENGTH = 65_535;

    public const MQTT_3_1_MAX_CLIENT_ID_CHARACTERS = 23;

    /**
     * Validates that a value is a valid MQTT UTF-8 encoded string.
     *
     * @throws \InvalidArgumentException If the value is not a valid MQTT UTF-8 string.
     */
    public static function assertUtf8String(string $value, string $field, bool $allowEmpty = true): void
    {
        $length = strlen($value);

        if (!$allowEmpty && $length === 0) {
            throw new \InvalidArgumentException(sprintf('The %s may not be empty.', $field));
        }

        if ($length > self::MAX_STRING_LENGTH) {
            throw new \InvalidArgumentException(sprintf(
                'The %s exceeds the maximum length of 65535 bytes.',
                $field
            ));
        }

        if ($value === '' || preg_match('/[\x00\x80-\xFF]/', $value) !== 1) {
            return;
        }

        if (str_contains(haystack: $value, needle: "\0")) {
            throw new \InvalidArgumentException(sprintf('The %s contains a null character.', $field));
        }

        if (preg_match('//u', $value) !== 1) {
            throw new \InvalidArgumentException(sprintf('The %s is not well-formed UTF-8.', $field));
        }
    }

    /**
     * Validates that a value is a valid MQTT topic name.
     *
     * @throws \InvalidArgumentException If the value is not a valid MQTT topic name.
     */
    public static function assertTopicName(string $topic, string $field = 'topic name'): void
    {
        if ($topic !== ''
            && strlen($topic) <= self::MAX_STRING_LENGTH
            && preg_match('/[\x00+#\x80-\xFF]/', $topic) !== 1
        ) {
            return;
        }

        self::assertUtf8String($topic, $field, false);

        if (str_contains(haystack: $topic, needle: '+') || str_contains(haystack: $topic, needle: '#')) {
            throw new \InvalidArgumentException(sprintf('The %s may not contain wildcard characters.', $field));
        }
    }

    /**
     * Validates that a value is a valid MQTT topic filter.
     *
     * @throws \InvalidArgumentException If the value is not a valid MQTT topic filter.
     */
    public static function assertTopicFilter(string $topicFilter, string $field = 'topic filter'): void
    {
        self::assertUtf8String($topicFilter, $field, false);

        $levels    = explode(separator: '/', string: $topicFilter);
        $lastIndex = array_key_last($levels);

        foreach ($levels as $index => $level) {
            if (str_contains(haystack: $level, needle: '#') && ($level !== '#' || $index !== $lastIndex)) {
                throw new \InvalidArgumentException(sprintf('The %s contains an invalid multi-level wildcard.', $field));
            }

            if (str_contains(haystack: $level, needle: '+') && $level !== '+') {
                throw new \InvalidArgumentException(sprintf('The %s contains an invalid single-level wildcard.', $field));
            }
        }
    }

    /**
     * Validates that a value only contains 7-bit ASCII characters.
     *
     * @throws \InvalidArgumentException If the value contains a byte above 0x7F.
     */
    public static function assertSevenBitAscii(string $value, string $field): void
    {
        if (preg_match('/[^\x00-\x7F]/', $value) === 1) {
            throw new \InvalidArgumentException(sprintf('The %s may only contain 7-bit ASCII characters.', $field));
        }
    }

    /**
     * Validates the maximum length of binary data encoded with a two-byte length prefix.
     *
     * @throws \InvalidArgumentException If the value exceeds 65535 bytes.
     */
    public static function assertLengthPrefixedLength(int $length, string $field): void
    {
        if ($length > self::MAX_STRING_LENGTH) {
            throw new \InvalidArgumentException(sprintf(
                'The %s exceeds the maximum length of 65535 bytes.',
                $field
            ));
        }
    }
}
