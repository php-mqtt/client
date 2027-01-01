<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Persistence;

/**
 * The kind of a pending outgoing MQTT operation.
 *
 * @package PhpMqtt\Client\Persistence
 */
enum OutgoingKind: string
{
    case PUBLISH     = 'publish';
    case SUBSCRIBE   = 'subscribe';
    case UNSUBSCRIBE = 'unsubscribe';
}
