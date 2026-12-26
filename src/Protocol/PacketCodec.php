<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol;

use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;

/**
 * Internal seam for a stateless MQTT 5 packet codec.
 *
 * A codec translates between typed {@see Packet} objects and their complete wire
 * representation, including the fixed header. It is responsible for variable-byte
 * integers, typed properties, reason codes and packet/direction specific validation.
 * Implementations must not keep connection state (topic aliases, packet identifiers
 * or session state belong to the {@see Session} or {@see ProtocolDriver}).
 *
 * @internal
 * @package PhpMqtt\Client\Protocol
 */
interface PacketCodec
{
    /**
     * Encodes the given packet into its complete wire representation.
     *
     * @throws ProtocolViolationException If the packet contains invalid or prohibited properties.
     */
    public function encode(Packet $packet): string;

    /**
     * Attempts to decode one complete packet from the given buffer, starting at the given byte offset.
     *
     * Returns true and sets {@see $packet} when a complete packet is available. Returns
     * false and sets {@see $requiredBytes} to the total number of bytes needed for the
     * complete packet when the buffer does not contain a complete packet yet. If the
     * required length cannot be determined from the available bytes, {@see $requiredBytes}
     * is set to -1. The required byte count is relative to the given offset.
     *
     * The given buffer is not modified by this method.
     *
     * @throws \InvalidArgumentException If the buffer offset is negative.
     * @throws InvalidMessageException If the fixed header or remaining length is malformed.
     * @throws ProtocolViolationException If the packet violates MQTT 5 protocol rules.
     */
    public function tryDecode(string $buffer, ?Packet &$packet = null, int &$requiredBytes = -1, int $bufferOffset = 0): bool;

    /**
     * Decodes exactly one complete packet from the given wire data.
     *
     * @throws InvalidMessageException If the packet is incomplete or malformed.
     * @throws ProtocolViolationException If the packet violates MQTT 5 protocol rules.
     */
    public function decode(string $packet): Packet;
}
