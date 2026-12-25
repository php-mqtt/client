<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\ConnectionInfo;
use PhpMqtt\Client\Protocol\Session;

/**
 * MQTT 5 protocol session and connection state.
 *
 * A fresh session is created for every connection attempt. Negotiated values
 * from the CONNACK packet live in {@see ConnectionInfo} and never mutate the
 * immutable user-provided connection settings.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class Mqtt5Session implements Session
{
    private ?ConnectionInfo $connectionInfo = null;

    private bool $connected = false;

    private int $lastPacketIdentifier = 0;

    /**
     * {@inheritDoc}
     */
    public function getConnectionInfo(): ?ConnectionInfo
    {
        return $this->connectionInfo;
    }

    /**
     * {@inheritDoc}
     */
    public function setConnectionInfo(ConnectionInfo $connectionInfo): void
    {
        $this->connectionInfo = $connectionInfo;
    }

    /**
     * {@inheritDoc}
     */
    public function isConnected(): bool
    {
        return $this->connected;
    }

    /**
     * {@inheritDoc}
     */
    public function markConnected(): void
    {
        $this->connected = true;
    }

    /**
     * {@inheritDoc}
     */
    public function markDisconnected(): void
    {
        $this->connected = false;
    }

    /**
     * {@inheritDoc}
     */
    public function nextPacketIdentifier(): int
    {
        $this->lastPacketIdentifier = $this->lastPacketIdentifier >= 65535
            ? 1
            : $this->lastPacketIdentifier + 1;

        return $this->lastPacketIdentifier;
    }

    /**
     * {@inheritDoc}
     */
    public function reset(): void
    {
        $this->connectionInfo       = null;
        $this->connected            = false;
        $this->lastPacketIdentifier = 0;
    }
}
