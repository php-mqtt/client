<?php

declare(strict_types=1);

namespace Tests\Unit\MessageProcessors\Mqtt5;

use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\MessageProcessors\Mqtt5\ReasonCode;
use PHPUnit\Framework\TestCase;

class ReasonCodeTest extends TestCase
{
    /** @dataProvider packetCodes */
    public function testReasonCodesDependOnPacketType(string $packet, int $valid, int $invalid): void
    {
        ReasonCode::validate($packet, $valid);
        $this->expectException(InvalidMessageException::class);
        ReasonCode::validate($packet, $invalid);
    }

    public static function packetCodes(): array
    {
        return [
            ['CONNACK', 0x84, 0x01],
            ['PUBACK', 0x10, 0x92],
            ['PUBREC', 0x99, 0x92],
            ['PUBREL', 0x92, 0x10],
            ['PUBCOMP', 0x00, 0x80],
            ['SUBACK', 0x02, 0x11],
            ['UNSUBACK', 0x11, 0x02],
            ['DISCONNECT', 0x04, 0x84],
            ['AUTH', 0x18, 0x80],
            ['AUTH', 0x19, 0x100]
        ];
    }

    public function testPublishDoesNotCarryAReasonCode(): void
    {
        $this->expectException(InvalidMessageException::class);
        ReasonCode::validate('PUBLISH', 0);
    }
}
