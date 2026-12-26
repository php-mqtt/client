<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol;

use PhpMqtt\Client\ConnectionInfo;

/**
 * Internal seam for the state of one MQTT 5 protocol session/connection.
 *
 * Implementations own negotiated CONNACK capabilities, connection-scoped state such as
 * topic alias mappings, packet identifier allocation and in-flight QoS state. A session
 * is rebuilt on every reconnect; implementations must not replay raw bytes from a
 * previous connection.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol
 */
interface Session
{
    /**
     * Returns the negotiated connection information after a successful CONNACK.
     */
    public function getConnectionInfo(): ?ConnectionInfo;

    /**
     * Stores the negotiated connection information after a successful CONNACK.
     */
    public function setConnectionInfo(ConnectionInfo $connectionInfo): void;

    /**
     * Determines whether the session is currently connected to the broker.
     */
    public function isConnected(): bool;

    /**
     * Marks the session as connected.
     */
    public function markConnected(): void;

    /**
     * Marks the session as disconnected and clears connection-scoped state such as topic aliases.
     */
    public function markDisconnected(): void;

    /**
     * Returns the next unused packet identifier in the range of 1 to 65535.
     */
    public function nextPacketIdentifier(): int;

    /**
     * Resets the session state, for example when a clean start is requested.
     */
    public function reset(): void;
}
