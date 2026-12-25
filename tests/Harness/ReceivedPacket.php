<?php

declare(strict_types=1);

namespace Tests\Harness;

/**
 * A single MQTT 5 packet received by a {@see ScriptedPeer} from the client.
 *
 * @package Tests\Harness
 */
final class ReceivedPacket
{
    /**
     * ReceivedPacket constructor.
     *
     * @param array<string, mixed> $decoded Decoded packet fields as produced by {@see Mqtt5Wire}.
     */
    public function __construct(
        public readonly int $type,
        public readonly int $flags,
        public readonly string $body,
        public readonly string $raw,
        public readonly int $connectionIndex,
        public readonly array $decoded,
    ) {
    }

    /**
     * Determines whether the packet has the given MQTT control packet type.
     */
    public function is(int $type): bool
    {
        return $this->type === $type;
    }
}
