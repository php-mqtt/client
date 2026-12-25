<?php

declare(strict_types=1);

namespace Tests\Unit\MessageProcessors\Mqtt5;

use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\MessageProcessors\Mqtt5\Properties;
use PhpMqtt\Client\MessageProcessors\Mqtt5\Wire;
use PHPUnit\Framework\TestCase;

class PropertiesTest extends TestCase
{
    /** @dataProvider examples */
    public function testPropertySection(string $packet, string $hex, array $properties): void
    {
        $wire = new Wire(hex2bin($hex) . 'body');
        $this->assertSame($properties, Properties::decode($packet, $wire));
        $this->assertSame('body', $wire->read(4));
        $this->assertSame($hex, bin2hex(Properties::encode($packet, $properties)));
    }

    public static function examples(): array
    {
        return [
            ['DISCONNECT', '00', []],
            ['CONNECT', '0511ffffffff', [[0x11, 4294967295]]],
            ['CONNECT', '052780000000', [[0x27, 2147483648]]],
            ['CONNECT', '0a110001000021ffff1701', [[0x11, 65536], [0x21, 65535], [0x17, 1]]],
            ['CONNACK', '051300002400', [[0x13, 0], [0x24, 0]]],
            ['WILL', '09180000000a03000161', [[0x18, 10], [3, 'a']]],
            ['AUTH', '091500016116000200ff', [[0x15, 'a'], [0x16, "\0\xff"]]],
            ['PUBLISH', '050b80010b01', [[11, 128], [11, 1]]],
            ['PUBLISH', '080800016109000100', [[8, 'a'], [9, "\0"]]],
            ['SUBSCRIBE', '020b01', [[11, 1]]],
            ['PUBACK', '112600016b0001611f00002600016b000162', [[38, ['k', 'a']], [31, ''], [38, ['k', 'b']]]]
        ];
    }

    public function testMultiBytePropertyLength(): void
    {
        $bytes = "\x80\x01\x09\0\x7d" . str_repeat('x', 125);
        $properties = [[9, str_repeat('x', 125)]];
        $this->assertSame($properties, Properties::decode('PUBLISH', new Wire($bytes)));
        $this->assertSame($bytes, Properties::encode('PUBLISH', $properties));
    }

    public function testTruncatedPropertyCannotConsumePayload(): void
    {
        $wire = new Wire("\3\3\0\1x");
        try {
            Properties::decode('PUBLISH', $wire);
            $this->fail('Expected a truncated string.');
        } catch (InvalidMessageException $e) {
            $this->assertSame('x', $wire->read(1));
        }
    }

    /** @dataProvider invalidSections */
    public function testRejectsInvalidPropertySections(string $packet, string $hex): void
    {
        $this->expectException(InvalidMessageException::class);
        Properties::decode($packet, new Wire(hex2bin($hex)));
    }

    public static function invalidSections(): array
    {
        return [
            ['PINGREQ', '00'], ['CONNECT', '01ff'], ['CONNECT', '017f'], ['CONNECT', '03210000'],
            ['CONNECT', '052700000000'], ['CONNECT', '051800000000'], ['CONNECT', '040101'],
            ['PUBLISH', '0401010101'], ['PUBLISH', '020b00'], ['PUBLISH', '03230000'],
            ['PUBLISH', '0403000100'], ['PUBLISH', '04030001ff'], ['PUBLISH', '040800012b'],
            ['SUBSCRIBE', '040b010b02'], ['CONNACK', '022402'], ['CONNACK', '0300']
        ];
    }

    /** @dataProvider invalidProperties */
    public function testRejectsInvalidOutboundProperties(string $packet, array $properties): void
    {
        $this->expectException(InvalidMessageException::class);
        Properties::encode($packet, $properties);
    }

    public static function invalidProperties(): array
    {
        return [
            ['CONNECT', [[0x21, 65536]]], ['CONNECT', [[0x11, -1]]], ['CONNECT', [[0x11, 4294967296]]],
            ['CONNECT', [[0x26, ['key']]]], ['CONNECT', [[0x26, ['key', "\0"]]]],
            ['PUBLISH', [[8, '']]], ['PUBLISH', [[8, 'a/#']]], ['SUBSCRIBE', [[11, 1], [11, 2]]],
            ['PUBLISH', [[1, true]]], ['PUBREL', [[1, 0]]], ['PUBLISH', [[9]]]
        ];
    }
}
