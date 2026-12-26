<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\ReasonCode;

/**
 * Validates MQTT 5 reason codes against the packet type they appear in.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class ReasonCodeValidator
{
    /**
     * Ensures the given reason code is valid for the given packet type.
     *
     * @throws ProtocolViolationException If the reason code is not allowed in the packet.
     */
    public static function assertValid(MessageType $packetType, ReasonCode $reasonCode): void
    {
        if (!self::isValid($packetType, $reasonCode)) {
            throw new ProtocolViolationException(sprintf(
                'The reason code [%s] is not valid in a %s packet',
                $reasonCode->name,
                $packetType->value
            ));
        }
    }

    /**
     * Determines whether the given reason code is valid for the given packet type.
     */
    public static function isValid(MessageType $packetType, ReasonCode $reasonCode): bool
    {
        return match ($packetType) {
            MessageType::CONNECT_ACKNOWLEDGEMENT => in_array(needle: $reasonCode, haystack: [
                ReasonCode::SUCCESS,
                ReasonCode::UNSPECIFIED_ERROR,
                ReasonCode::MALFORMED_PACKET,
                ReasonCode::PROTOCOL_ERROR,
                ReasonCode::IMPLEMENTATION_SPECIFIC_ERROR,
                ReasonCode::UNSUPPORTED_PROTOCOL_VERSION,
                ReasonCode::CLIENT_IDENTIFIER_NOT_VALID,
                ReasonCode::BAD_USER_NAME_OR_PASSWORD,
                ReasonCode::NOT_AUTHORIZED,
                ReasonCode::SERVER_UNAVAILABLE,
                ReasonCode::SERVER_BUSY,
                ReasonCode::BANNED,
                ReasonCode::BAD_AUTHENTICATION_METHOD,
                ReasonCode::TOPIC_NAME_INVALID,
                ReasonCode::PACKET_TOO_LARGE,
                ReasonCode::QUOTA_EXCEEDED,
                ReasonCode::PAYLOAD_FORMAT_INVALID,
                ReasonCode::RETAIN_NOT_SUPPORTED,
                ReasonCode::QOS_NOT_SUPPORTED,
                ReasonCode::USE_ANOTHER_SERVER,
                ReasonCode::SERVER_MOVED,
                ReasonCode::CONNECTION_RATE_EXCEEDED,
            ], strict: true),

            MessageType::PUBLISH_ACKNOWLEDGEMENT,
            MessageType::PUBLISH_RECEIPT => in_array(needle: $reasonCode, haystack: [
                ReasonCode::SUCCESS,
                ReasonCode::NO_MATCHING_SUBSCRIBERS,
                ReasonCode::UNSPECIFIED_ERROR,
                ReasonCode::IMPLEMENTATION_SPECIFIC_ERROR,
                ReasonCode::NOT_AUTHORIZED,
                ReasonCode::TOPIC_NAME_INVALID,
                ReasonCode::PACKET_IDENTIFIER_IN_COLLISION,
                ReasonCode::QUOTA_EXCEEDED,
                ReasonCode::PAYLOAD_FORMAT_INVALID,
            ], strict: true),

            MessageType::PUBLISH_RELEASE,
            MessageType::PUBLISH_COMPLETE => in_array(needle: $reasonCode, haystack: [
                ReasonCode::SUCCESS,
                ReasonCode::PACKET_IDENTIFIER_NOT_FOUND,
            ], strict: true),

            MessageType::SUBSCRIBE_ACKNOWLEDGEMENT => in_array(needle: $reasonCode, haystack: [
                ReasonCode::SUCCESS,
                ReasonCode::GRANTED_QOS_1,
                ReasonCode::GRANTED_QOS_2,
                ReasonCode::UNSPECIFIED_ERROR,
                ReasonCode::IMPLEMENTATION_SPECIFIC_ERROR,
                ReasonCode::NOT_AUTHORIZED,
                ReasonCode::TOPIC_FILTER_INVALID,
                ReasonCode::PACKET_IDENTIFIER_IN_COLLISION,
                ReasonCode::QUOTA_EXCEEDED,
                ReasonCode::SHARED_SUBSCRIPTIONS_NOT_SUPPORTED,
                ReasonCode::SUBSCRIPTION_IDENTIFIERS_NOT_SUPPORTED,
                ReasonCode::WILDCARD_SUBSCRIPTIONS_NOT_SUPPORTED,
            ], strict: true),

            MessageType::UNSUBSCRIBE_ACKNOWLEDGEMENT => in_array(needle: $reasonCode, haystack: [
                ReasonCode::SUCCESS,
                ReasonCode::NO_SUBSCRIPTION_EXISTED,
                ReasonCode::UNSPECIFIED_ERROR,
                ReasonCode::IMPLEMENTATION_SPECIFIC_ERROR,
                ReasonCode::NOT_AUTHORIZED,
                ReasonCode::TOPIC_FILTER_INVALID,
                ReasonCode::PACKET_IDENTIFIER_IN_COLLISION,
            ], strict: true),

            MessageType::DISCONNECT => $reasonCode->isValidForDisconnect(),

            MessageType::AUTH => in_array(needle: $reasonCode, haystack: [
                ReasonCode::SUCCESS,
                ReasonCode::CONTINUE_AUTHENTICATION,
                ReasonCode::REAUTHENTICATE,
            ], strict: true),

            default => false,
        };
    }
}
