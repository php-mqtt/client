<?php

declare(strict_types=1);

namespace Tests\Fakes;

use PhpMqtt\Client\ConnectionInfo;
use PhpMqtt\Client\Protocol\Session;

/**
 * A deterministic MQTT 5 protocol session double for unit tests.
 *
 * @package Tests\Fakes
 */
final class FakeSession implements Session
{
    private ?ConnectionInfo $connectionInfo = null;

    private bool $connected = false;

    private int $packetIdentifier = 0;

    public int $resets = 0;

    public function __construct(?ConnectionInfo $connectionInfo = null)
    {
        $this->connectionInfo = $connectionInfo;
    }

    public function getConnectionInfo(): ?ConnectionInfo
    {
        return $this->connectionInfo;
    }

    public function setConnectionInfo(ConnectionInfo $connectionInfo): void
    {
        $this->connectionInfo = $connectionInfo;
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function markConnected(): void
    {
        $this->connected = true;
    }

    public function markDisconnected(): void
    {
        $this->connected = false;
    }

    public function nextPacketIdentifier(): int
    {
        $this->packetIdentifier = $this->packetIdentifier >= 65535 ? 1 : $this->packetIdentifier + 1;

        return $this->packetIdentifier;
    }

    public function reset(): void
    {
        $this->resets++;
        $this->connectionInfo = null;
        $this->packetIdentifier = 0;
        $this->connected = false;
    }
}
