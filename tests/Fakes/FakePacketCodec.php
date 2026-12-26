<?php

declare(strict_types=1);

namespace Tests\Fakes;

use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\Protocol\Packet;
use PhpMqtt\Client\Protocol\PacketCodec;

/**
 * A deterministic packet codec double for unit tests of the protocol seams.
 *
 * @package Tests\Fakes
 */
final class FakePacketCodec implements PacketCodec
{
    /** @var Packet[] */
    public array $encodedPackets = [];

    /** @var Packet[] */
    public array $decodeQueue = [];

    public ?int $pendingRequiredBytes = null;

    public function encode(Packet $packet): string
    {
        $this->encodedPackets[] = $packet;

        return $packet->getType()->value;
    }

    public function tryDecode(string $buffer, ?Packet &$packet = null, int &$requiredBytes = -1, int $bufferOffset = 0): bool
    {
        if ($this->decodeQueue === []) {
            $requiredBytes = $this->pendingRequiredBytes ?? -1;

            return false;
        }

        $packet        = array_shift($this->decodeQueue);
        $requiredBytes = 0;

        return true;
    }

    public function decode(string $packet): Packet
    {
        if ($this->decodeQueue === []) {
            throw new InvalidMessageException('No packet queued for decoding.');
        }

        return array_shift($this->decodeQueue);
    }
}
