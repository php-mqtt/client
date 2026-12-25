<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

/**
 * Native enumeration describing MQTT control packet types.
 *
 * The backing values match the MQTT control packet names from the specification.
 *
 * @package PhpMqtt\Client
 */
enum MessageType: string
{
    case CONNECT                     = 'CONNECT';
    case CONNECT_ACKNOWLEDGEMENT     = 'CONNACK';
    case PUBLISH                     = 'PUBLISH';
    case PUBLISH_ACKNOWLEDGEMENT     = 'PUBACK';
    case PUBLISH_RECEIPT             = 'PUBREC';
    case PUBLISH_RELEASE             = 'PUBREL';
    case PUBLISH_COMPLETE            = 'PUBCOMP';
    case SUBSCRIBE                   = 'SUBSCRIBE';
    case SUBSCRIBE_ACKNOWLEDGEMENT   = 'SUBACK';
    case UNSUBSCRIBE                 = 'UNSUBSCRIBE';
    case UNSUBSCRIBE_ACKNOWLEDGEMENT = 'UNSUBACK';
    case PING_REQUEST                = 'PINGREQ';
    case PING_RESPONSE               = 'PINGRESP';
    case DISCONNECT                  = 'DISCONNECT';
    case AUTH                        = 'AUTH';
}
