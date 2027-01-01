<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Runtime;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Contracts\Clock;

/**
 * Tracks keep-alive ping scheduling and the pending ping response deadline.
 *
 * The timer is protocol-neutral and used by both the MQTT 3 and MQTT 5 clients.
 * The keep-alive interval negotiated for the current connection takes precedence
 * over the configured interval in the connection settings.
 *
 * @internal
 * @package PhpMqtt\Client\Runtime
 */
final class PingTimer
{
    private ?int $connectionKeepAliveInterval = null;
    private ?float $lastPingAt                = null;
    private ?float $pingResponseExpectedUntil = null;

    /**
     * PingTimer constructor.
     */
    public function __construct(
        private Clock $clock,
        private ?ConnectionSettings $settings = null,
    )
    {
    }

    /**
     * Sets the settings used to resolve the configured keep alive interval.
     */
    public function setSettings(ConnectionSettings $settings): void
    {
        $this->settings = $settings;
    }

    /**
     * Sets the keep alive interval negotiated for the current connection, without
     * modifying the immutable connection settings.
     */
    public function setConnectionKeepAliveInterval(?int $keepAliveInterval): void
    {
        $this->connectionKeepAliveInterval = $keepAliveInterval;
    }

    /**
     * Returns the keep alive interval negotiated for the current connection, if any.
     */
    public function getConnectionKeepAliveInterval(): ?int
    {
        return $this->connectionKeepAliveInterval;
    }

    /**
     * Returns the keep alive interval effectively used for the current connection.
     *
     * A value negotiated by the broker takes precedence over the configured value.
     */
    public function getEffectiveKeepAliveInterval(): int
    {
        if ($this->settings === null) {
            throw new \LogicException('Connection settings have not been configured yet.');
        }

        return $this->connectionKeepAliveInterval ?? $this->settings->getKeepAliveInterval();
    }

    /**
     * Resets all connection-scoped ping state.
     */
    public function reset(): void
    {
        $this->connectionKeepAliveInterval = null;
        $this->lastPingAt                  = null;
        $this->pingResponseExpectedUntil   = null;
    }

    /**
     * Returns the next time the broker expects to be pinged.
     */
    public function nextPingAt(): float
    {
        $keepAliveInterval = $this->getEffectiveKeepAliveInterval();

        if ($keepAliveInterval <= 0) {
            return INF;
        }

        return ($this->lastPingAt ?? 0.0) + $keepAliveInterval;
    }

    /**
     * Returns whether it is time to send a keep-alive ping.
     */
    public function shouldSendPing(): bool
    {
        $keepAliveInterval = $this->getEffectiveKeepAliveInterval();

        if ($keepAliveInterval <= 0) {
            return false;
        }

        return $this->nextPingAt() <= $this->clock->now();
    }

    /**
     * Marks the start of the window in which a ping response is expected.
     */
    public function expectPingResponse(): void
    {
        $keepAliveInterval = $this->getEffectiveKeepAliveInterval();

        $this->pingResponseExpectedUntil = $keepAliveInterval > 0
            ? $this->clock->now() + $keepAliveInterval
            : null;
    }

    /**
     * Clears the pending ping response expectation.
     */
    public function clearPingResponseExpectation(): void
    {
        $this->pingResponseExpectedUntil = null;
    }

    /**
     * Resets the ping timer after a successful write, because the broker received a new message.
     */
    public function markPingSent(): void
    {
        $this->lastPingAt = $this->clock->now();
    }

    /**
     * Returns whether the expected ping response did not arrive within the keep alive interval.
     */
    public function isPingResponseOverdue(): bool
    {
        return $this->pingResponseExpectedUntil !== null && $this->clock->now() >= $this->pingResponseExpectedUntil;
    }
}
