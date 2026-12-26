<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

/**
 * The MQTT 5 reason codes used in acknowledgements, acknowledgements of
 * subscriptions, CONNACK, DISCONNECT and AUTH packets.
 *
 * Packet and direction specific validity is enforced by the packet codec and
 * protocol driver. Values of 0x80 and higher indicate an error.
 *
 * @package PhpMqtt\Client
 */
enum ReasonCode: int
{
    case SUCCESS                                = 0x00;
    case GRANTED_QOS_1                          = 0x01;
    case GRANTED_QOS_2                          = 0x02;
    case DISCONNECT_WITH_WILL_MESSAGE           = 0x04;
    case NO_MATCHING_SUBSCRIBERS                = 0x10;
    case NO_SUBSCRIPTION_EXISTED                = 0x11;
    case CONTINUE_AUTHENTICATION                = 0x18;
    case REAUTHENTICATE                         = 0x19;
    case UNSPECIFIED_ERROR                      = 0x80;
    case MALFORMED_PACKET                       = 0x81;
    case PROTOCOL_ERROR                         = 0x82;
    case IMPLEMENTATION_SPECIFIC_ERROR          = 0x83;
    case UNSUPPORTED_PROTOCOL_VERSION           = 0x84;
    case CLIENT_IDENTIFIER_NOT_VALID            = 0x85;
    case BAD_USER_NAME_OR_PASSWORD              = 0x86;
    case NOT_AUTHORIZED                         = 0x87;
    case SERVER_UNAVAILABLE                     = 0x88;
    case SERVER_BUSY                            = 0x89;
    case BANNED                                 = 0x8A;
    case SERVER_SHUTTING_DOWN                   = 0x8B;
    case BAD_AUTHENTICATION_METHOD              = 0x8C;
    case KEEP_ALIVE_TIMEOUT                     = 0x8D;
    case SESSION_TAKEN_OVER                     = 0x8E;
    case TOPIC_FILTER_INVALID                   = 0x8F;
    case TOPIC_NAME_INVALID                     = 0x90;
    case PACKET_IDENTIFIER_IN_COLLISION         = 0x91;
    case PACKET_IDENTIFIER_NOT_FOUND            = 0x92;
    case RECEIVE_MAXIMUM_EXCEEDED               = 0x93;
    case TOPIC_ALIAS_INVALID                    = 0x94;
    case PACKET_TOO_LARGE                       = 0x95;
    case MESSAGE_RATE_TOO_HIGH                  = 0x96;
    case QUOTA_EXCEEDED                         = 0x97;
    case ADMINISTRATIVE_ACTION                  = 0x98;
    case PAYLOAD_FORMAT_INVALID                 = 0x99;
    case RETAIN_NOT_SUPPORTED                   = 0x9A;
    case QOS_NOT_SUPPORTED                      = 0x9B;
    case USE_ANOTHER_SERVER                     = 0x9C;
    case SERVER_MOVED                           = 0x9D;
    case SHARED_SUBSCRIPTIONS_NOT_SUPPORTED     = 0x9E;
    case CONNECTION_RATE_EXCEEDED               = 0x9F;
    case MAXIMUM_CONNECT_TIME                   = 0xA0;
    case SUBSCRIPTION_IDENTIFIERS_NOT_SUPPORTED = 0xA1;
    case WILDCARD_SUBSCRIPTIONS_NOT_SUPPORTED   = 0xA2;

    /**
     * Determines whether the reason code indicates an error (0x80 and above).
     */
    public function isError(): bool
    {
        return $this->value >= 0x80;
    }

    /**
     * Determines whether the reason code indicates success (below 0x80).
     */
    public function isSuccess(): bool
    {
        return !$this->isError();
    }

    /**
     * Determines whether the reason code is valid in a DISCONNECT packet sent by the client.
     *
     * The MQTT 5.0 specification assigns some DISCONNECT reason codes to one direction only.
     * Server-only codes such as USE_ANOTHER_SERVER are not valid in a client DISCONNECT.
     */
    public function isValidForClientDisconnect(): bool
    {
        return match ($this) {
            self::SUCCESS,
            self::DISCONNECT_WITH_WILL_MESSAGE,
            self::UNSPECIFIED_ERROR,
            self::MALFORMED_PACKET,
            self::PROTOCOL_ERROR,
            self::IMPLEMENTATION_SPECIFIC_ERROR,
            self::TOPIC_NAME_INVALID,
            self::RECEIVE_MAXIMUM_EXCEEDED,
            self::TOPIC_ALIAS_INVALID,
            self::PACKET_TOO_LARGE,
            self::MESSAGE_RATE_TOO_HIGH,
            self::QUOTA_EXCEEDED,
            self::ADMINISTRATIVE_ACTION,
            self::PAYLOAD_FORMAT_INVALID => true,
            default => false,
        };
    }

    /**
     * Determines whether the reason code is valid in a DISCONNECT packet sent by the server.
     *
     * DISCONNECT_WITH_WILL_MESSAGE is client-only and is rejected when a broker sends it.
     */
    public function isValidForServerDisconnect(): bool
    {
        return $this->isValidForDisconnect() && $this !== self::DISCONNECT_WITH_WILL_MESSAGE;
    }

    /**
     * Determines whether the reason code is valid in a DISCONNECT packet.
     */
    public function isValidForDisconnect(): bool
    {
        return match ($this) {
            self::SUCCESS,
            self::DISCONNECT_WITH_WILL_MESSAGE,
            self::UNSPECIFIED_ERROR,
            self::MALFORMED_PACKET,
            self::PROTOCOL_ERROR,
            self::IMPLEMENTATION_SPECIFIC_ERROR,
            self::NOT_AUTHORIZED,
            self::BAD_AUTHENTICATION_METHOD,
            self::SERVER_BUSY,
            self::SERVER_SHUTTING_DOWN,
            self::KEEP_ALIVE_TIMEOUT,
            self::SESSION_TAKEN_OVER,
            self::TOPIC_FILTER_INVALID,
            self::TOPIC_NAME_INVALID,
            self::RECEIVE_MAXIMUM_EXCEEDED,
            self::TOPIC_ALIAS_INVALID,
            self::PACKET_TOO_LARGE,
            self::MESSAGE_RATE_TOO_HIGH,
            self::QUOTA_EXCEEDED,
            self::ADMINISTRATIVE_ACTION,
            self::PAYLOAD_FORMAT_INVALID,
            self::RETAIN_NOT_SUPPORTED,
            self::QOS_NOT_SUPPORTED,
            self::USE_ANOTHER_SERVER,
            self::SERVER_MOVED,
            self::SHARED_SUBSCRIPTIONS_NOT_SUPPORTED,
            self::CONNECTION_RATE_EXCEEDED,
            self::MAXIMUM_CONNECT_TIME,
            self::SUBSCRIPTION_IDENTIFIERS_NOT_SUPPORTED,
            self::WILDCARD_SUBSCRIPTIONS_NOT_SUPPORTED => true,
            default => false,
        };
    }
}
