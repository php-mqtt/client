<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\UserProperty;

/**
 * Validates property values against the MQTT 5.0 property definitions.
 *
 * The same validation rules are applied to outbound packets before encoding and
 * to inbound packets after decoding.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class PropertyValueValidator
{
    /**
     * Validates the value of the given property.
     */
    public static function validate(PropertyIdentifier $identifier, int|string|UserProperty $value): void
    {
        $label = $identifier->label();

        if ($identifier->valueType() === PropertyValueType::UTF8_STRING_PAIR) {
            if (!$value instanceof UserProperty) {
                throw new ProtocolViolationException(sprintf('The %s property value must be a user property', $label));
            }

            Wire::validateUtf8String($value->name, $label . ' name');
            Wire::validateUtf8String($value->value, $label . ' value');

            return;
        }

        if ($identifier->valueType() === PropertyValueType::UTF8_STRING || $identifier->valueType() === PropertyValueType::BINARY_DATA) {
            if (!is_string($value)) {
                throw new ProtocolViolationException(sprintf('The %s property value must be a string', $label));
            }

            if ($identifier->valueType() === PropertyValueType::BINARY_DATA) {
                if (strlen($value) > 65_535) {
                    throw new ProtocolViolationException(sprintf('The %s property exceeds 65535 bytes', $label));
                }

                return;
            }

            Wire::validateUtf8String($value, $label);

            if ($identifier === PropertyIdentifier::RESPONSE_TOPIC) {
                Wire::validateTopicName(topicName: $value, field: 'response topic');
            }

            if ($identifier === PropertyIdentifier::AUTHENTICATION_METHOD && $value === '') {
                throw new ProtocolViolationException('The authentication method must not be empty');
            }

            return;
        }

        if (!is_int($value)) {
            throw new ProtocolViolationException(sprintf('The %s property value must be an integer', $label));
        }

        match ($identifier) {
            PropertyIdentifier::PAYLOAD_FORMAT_INDICATOR,
            PropertyIdentifier::REQUEST_PROBLEM_INFORMATION,
            PropertyIdentifier::REQUEST_RESPONSE_INFORMATION,
            PropertyIdentifier::MAXIMUM_QOS,
            PropertyIdentifier::RETAIN_AVAILABLE,
            PropertyIdentifier::WILDCARD_SUBSCRIPTION_AVAILABLE,
            PropertyIdentifier::SUBSCRIPTION_IDENTIFIER_AVAILABLE,
            PropertyIdentifier::SHARED_SUBSCRIPTION_AVAILABLE => self::assertRange(identifier: $identifier, value: $value, minimum: 0, maximum: 1),

            PropertyIdentifier::SERVER_KEEP_ALIVE,
            PropertyIdentifier::TOPIC_ALIAS_MAXIMUM => self::assertRange(identifier: $identifier, value: $value, minimum: 0, maximum: 65_535),

            PropertyIdentifier::RECEIVE_MAXIMUM,
            PropertyIdentifier::TOPIC_ALIAS => self::assertRange(identifier: $identifier, value: $value, minimum: 1, maximum: 65_535),

            PropertyIdentifier::MESSAGE_EXPIRY_INTERVAL,
            PropertyIdentifier::SESSION_EXPIRY_INTERVAL,
            PropertyIdentifier::WILL_DELAY_INTERVAL => self::assertRange(identifier: $identifier, value: $value, minimum: 0, maximum: 4_294_967_295),

            PropertyIdentifier::MAXIMUM_PACKET_SIZE => self::assertRange(identifier: $identifier, value: $value, minimum: 1, maximum: 4_294_967_295),

            PropertyIdentifier::SUBSCRIPTION_IDENTIFIER => self::assertRange(
                identifier: $identifier,
                value: $value,
                minimum: 1,
                maximum: Wire::MAX_VARIABLE_BYTE_INTEGER
            ),

            default => throw new ProtocolViolationException(sprintf(
                'The %s property does not accept a numeric value',
                $label
            )),
        };
    }

    /**
     * Ensures an integer property value is within the given inclusive range.
     */
    private static function assertRange(PropertyIdentifier $identifier, int $value, int $minimum, int $maximum): void
    {
        if ($value < $minimum || $value > $maximum) {
            throw new ProtocolViolationException(sprintf(
                'The %s property must be in the range of %d to %d, got %d',
                $identifier->label(),
                $minimum,
                $maximum,
                $value
            ));
        }
    }
}
