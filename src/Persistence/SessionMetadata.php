<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Persistence;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Durable metadata for one logical MQTT session.
 *
 * @package PhpMqtt\Client\Persistence
 */
final readonly class SessionMetadata
{
    public readonly ?DateTimeImmutable $sessionExpiresAt;

    public readonly ?DateTimeImmutable $lastConnectedAt;

    /**
     * Creates new session metadata.
     */
    public function __construct(
        public SessionDescriptor $descriptor,
        public ?int $sessionExpiryInterval = null,
        ?DateTimeImmutable $sessionExpiresAt = null,
        ?DateTimeImmutable $lastConnectedAt = null,
    )
    {
        $this->sessionExpiresAt = $sessionExpiresAt === null || $sessionExpiresAt->getTimezone()->getName() === 'UTC'
            ? $sessionExpiresAt
            : $sessionExpiresAt->setTimezone(new DateTimeZone('UTC'));
        $this->lastConnectedAt  = $lastConnectedAt === null || $lastConnectedAt->getTimezone()->getName() === 'UTC'
            ? $lastConnectedAt
            : $lastConnectedAt->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * Returns a copy with the given session expiry fields.
     */
    public function withSessionExpiry(?int $sessionExpiryInterval, ?DateTimeImmutable $sessionExpiresAt): self
    {
        return new self(
            descriptor: $this->descriptor,
            sessionExpiryInterval: $sessionExpiryInterval,
            sessionExpiresAt: $sessionExpiresAt,
            lastConnectedAt: $this->lastConnectedAt
        );
    }

    /**
     * Returns a copy with the given last connected timestamp.
     */
    public function withLastConnectedAt(?DateTimeImmutable $lastConnectedAt): self
    {
        return new self(
            descriptor: $this->descriptor,
            sessionExpiryInterval: $this->sessionExpiryInterval,
            sessionExpiresAt: $this->sessionExpiresAt,
            lastConnectedAt: $lastConnectedAt
        );
    }
}
