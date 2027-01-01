<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Persistence;

/**
 * The durable protocol state of a pending outgoing MQTT operation.
 *
 * @package PhpMqtt\Client\Persistence
 */
enum OutgoingState: string
{
    case QUEUED           = 'queued';
    case AWAITING_ACK     = 'awaiting_ack';
    case AWAITING_PUBREC  = 'awaiting_pubrec';
    case AWAITING_PUBCOMP = 'awaiting_pubcomp';
}
