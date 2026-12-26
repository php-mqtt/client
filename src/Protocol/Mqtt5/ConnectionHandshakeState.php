<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

/**
 * States of the MQTT 5 connection handshake.
 *
 * The state machine starts after the CONNECT packet has been sent and only
 * accepts AUTH, CONNACK and DISCONNECT packets until it reaches a terminal
 * state. This keeps the handshake safe when enhanced authentication is added
 * later on.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
enum ConnectionHandshakeState: string
{
    case AWAITING_CONNACK = 'awaiting_connack';
    case AUTHENTICATING   = 'authenticating';
    case COMPLETED        = 'completed';
    case FAILED           = 'failed';
    case DISCONNECTED     = 'disconnected';

    /**
     * Determines whether the handshake reached a terminal state and no more
     * handshake packets may be processed.
     */
    public function isTerminal(): bool
    {
        return $this === self::COMPLETED
            || $this === self::FAILED
            || $this === self::DISCONNECTED;
    }
}
