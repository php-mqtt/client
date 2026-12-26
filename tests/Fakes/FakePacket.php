<?php

declare(strict_types=1);

namespace Tests\Fakes;

use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Protocol\Packet;

/**
 * A minimal packet double exposing only its control packet type.
 *
 * @package Tests\Fakes
 */
final class FakePacket implements Packet
{
    public function __construct(private MessageType $type)
    {
    }

    public function getType(): MessageType
    {
        return $this->type;
    }
}
