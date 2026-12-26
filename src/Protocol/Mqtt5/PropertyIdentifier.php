<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

/**
 * The MQTT 5 property identifiers, their wire value types and packet contexts.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
enum PropertyIdentifier: int
{
    case PAYLOAD_FORMAT_INDICATOR          = 0x01;
    case MESSAGE_EXPIRY_INTERVAL           = 0x02;
    case CONTENT_TYPE                      = 0x03;
    case RESPONSE_TOPIC                    = 0x08;
    case CORRELATION_DATA                  = 0x09;
    case SUBSCRIPTION_IDENTIFIER           = 0x0B;
    case SESSION_EXPIRY_INTERVAL           = 0x11;
    case ASSIGNED_CLIENT_IDENTIFIER        = 0x12;
    case SERVER_KEEP_ALIVE                 = 0x13;
    case AUTHENTICATION_METHOD             = 0x15;
    case AUTHENTICATION_DATA               = 0x16;
    case REQUEST_PROBLEM_INFORMATION       = 0x17;
    case WILL_DELAY_INTERVAL               = 0x18;
    case REQUEST_RESPONSE_INFORMATION      = 0x19;
    case RESPONSE_INFORMATION              = 0x1A;
    case SERVER_REFERENCE                  = 0x1C;
    case REASON_STRING                     = 0x1F;
    case RECEIVE_MAXIMUM                   = 0x21;
    case TOPIC_ALIAS_MAXIMUM               = 0x22;
    case TOPIC_ALIAS                       = 0x23;
    case MAXIMUM_QOS                       = 0x24;
    case RETAIN_AVAILABLE                  = 0x25;
    case USER_PROPERTY                     = 0x26;
    case MAXIMUM_PACKET_SIZE               = 0x27;
    case WILDCARD_SUBSCRIPTION_AVAILABLE   = 0x28;
    case SUBSCRIPTION_IDENTIFIER_AVAILABLE = 0x29;
    case SHARED_SUBSCRIPTION_AVAILABLE     = 0x2A;

    /**
     * Returns the wire data type of this property's value.
     */
    public function valueType(): PropertyValueType
    {
        return match ($this) {
            self::PAYLOAD_FORMAT_INDICATOR,
            self::REQUEST_PROBLEM_INFORMATION,
            self::REQUEST_RESPONSE_INFORMATION,
            self::MAXIMUM_QOS,
            self::RETAIN_AVAILABLE,
            self::WILDCARD_SUBSCRIPTION_AVAILABLE,
            self::SUBSCRIPTION_IDENTIFIER_AVAILABLE,
            self::SHARED_SUBSCRIPTION_AVAILABLE => PropertyValueType::BYTE,

            self::SERVER_KEEP_ALIVE,
            self::RECEIVE_MAXIMUM,
            self::TOPIC_ALIAS_MAXIMUM,
            self::TOPIC_ALIAS => PropertyValueType::TWO_BYTE_INTEGER,

            self::MESSAGE_EXPIRY_INTERVAL,
            self::SESSION_EXPIRY_INTERVAL,
            self::WILL_DELAY_INTERVAL,
            self::MAXIMUM_PACKET_SIZE => PropertyValueType::FOUR_BYTE_INTEGER,

            self::SUBSCRIPTION_IDENTIFIER => PropertyValueType::VARIABLE_BYTE,

            self::CONTENT_TYPE,
            self::RESPONSE_TOPIC,
            self::ASSIGNED_CLIENT_IDENTIFIER,
            self::AUTHENTICATION_METHOD,
            self::RESPONSE_INFORMATION,
            self::SERVER_REFERENCE,
            self::REASON_STRING => PropertyValueType::UTF8_STRING,

            self::CORRELATION_DATA,
            self::AUTHENTICATION_DATA => PropertyValueType::BINARY_DATA,

            self::USER_PROPERTY => PropertyValueType::UTF8_STRING_PAIR,
        };
    }

    /**
     * Determines whether this property may appear in the given packet context.
     */
    public function isAllowedIn(PropertyContext $context): bool
    {
        return match ($this) {
            self::PAYLOAD_FORMAT_INDICATOR,
            self::MESSAGE_EXPIRY_INTERVAL,
            self::CONTENT_TYPE,
            self::RESPONSE_TOPIC,
            self::CORRELATION_DATA => $context === PropertyContext::PUBLISH || $context === PropertyContext::WILL,

            self::SUBSCRIPTION_IDENTIFIER => $context === PropertyContext::PUBLISH || $context === PropertyContext::SUBSCRIBE,

            self::SESSION_EXPIRY_INTERVAL => $context === PropertyContext::CONNECT
                || $context === PropertyContext::CONNACK
                || $context === PropertyContext::DISCONNECT,

            self::ASSIGNED_CLIENT_IDENTIFIER,
            self::SERVER_KEEP_ALIVE,
            self::RESPONSE_INFORMATION,
            self::MAXIMUM_QOS,
            self::RETAIN_AVAILABLE,
            self::WILDCARD_SUBSCRIPTION_AVAILABLE,
            self::SUBSCRIPTION_IDENTIFIER_AVAILABLE,
            self::SHARED_SUBSCRIPTION_AVAILABLE => $context === PropertyContext::CONNACK,

            self::AUTHENTICATION_METHOD,
            self::AUTHENTICATION_DATA => $context === PropertyContext::CONNECT
                || $context === PropertyContext::CONNACK
                || $context === PropertyContext::AUTH,

            self::REQUEST_PROBLEM_INFORMATION,
            self::REQUEST_RESPONSE_INFORMATION => $context === PropertyContext::CONNECT,

            self::WILL_DELAY_INTERVAL => $context === PropertyContext::WILL,

            self::SERVER_REFERENCE => $context === PropertyContext::CONNACK || $context === PropertyContext::DISCONNECT,

            self::REASON_STRING => $context === PropertyContext::CONNACK
                || $context === PropertyContext::PUBACK
                || $context === PropertyContext::PUBREC
                || $context === PropertyContext::PUBREL
                || $context === PropertyContext::PUBCOMP
                || $context === PropertyContext::SUBACK
                || $context === PropertyContext::UNSUBACK
                || $context === PropertyContext::DISCONNECT
                || $context === PropertyContext::AUTH,

            self::RECEIVE_MAXIMUM,
            self::TOPIC_ALIAS_MAXIMUM,
            self::MAXIMUM_PACKET_SIZE => $context === PropertyContext::CONNECT || $context === PropertyContext::CONNACK,

            self::TOPIC_ALIAS => $context === PropertyContext::PUBLISH,

            self::USER_PROPERTY => true,
        };
    }

    /**
     * Determines whether this property may appear more than once in the given packet context.
     */
    public function allowsMultipleIn(PropertyContext $context): bool
    {
        if ($this === self::USER_PROPERTY) {
            return true;
        }

        return $this === self::SUBSCRIPTION_IDENTIFIER && $context === PropertyContext::PUBLISH;
    }

    /**
     * Returns the human-readable property name used in error messages.
     */
    public function label(): string
    {
        return strtolower(str_replace(search: '_', replace: ' ', subject: $this->name));
    }
}
