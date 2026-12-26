<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\MessageType;

/**
 * The packet or section context in which an MQTT 5 property may appear.
 *
 * Will properties share the CONNECT packet but have a separate property table,
 * therefore the WILL context exists in addition to the control packet contexts.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
enum PropertyContext: string
{
    case CONNECT     = 'CONNECT';
    case WILL        = 'WILL';
    case CONNACK     = 'CONNACK';
    case PUBLISH     = 'PUBLISH';
    case PUBACK      = 'PUBACK';
    case PUBREC      = 'PUBREC';
    case PUBREL      = 'PUBREL';
    case PUBCOMP     = 'PUBCOMP';
    case SUBSCRIBE   = 'SUBSCRIBE';
    case SUBACK      = 'SUBACK';
    case UNSUBSCRIBE = 'UNSUBSCRIBE';
    case UNSUBACK    = 'UNSUBACK';
    case DISCONNECT  = 'DISCONNECT';
    case AUTH        = 'AUTH';

    /**
     * Returns the property context belonging to the given control packet type.
     */
    public static function forMessageType(MessageType $messageType): self
    {
        return self::from($messageType->value);
    }
}
