<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Persistence;

/**
 * Identifies one logical MQTT session: protocol family/version, client identifier and broker identity.
 *
 * @package PhpMqtt\Client\Persistence
 */
final readonly class SessionDescriptor
{
    /**
     * Creates a new session descriptor.
     */
    public function __construct(
        public ProtocolFamily $protocolFamily,
        public string $protocolVersion,
        public string $clientId,
        public string $serverIdentity,
    )
    {
    }

    /**
     * Determines whether this descriptor describes the same logical session as the other one.
     */
    public function equals(self $other): bool
    {
        return $this->protocolFamily === $other->protocolFamily
            && $this->protocolVersion === $other->protocolVersion
            && $this->clientId === $other->clientId
            && $this->serverIdentity === $other->serverIdentity;
    }
}
