<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Persistence;

/**
 * The MQTT protocol family a durable session belongs to.
 *
 * @package PhpMqtt\Client\Persistence
 */
enum ProtocolFamily: string
{
    case MQTT3 = 'mqtt3';
    case MQTT5 = 'mqtt5';
}
