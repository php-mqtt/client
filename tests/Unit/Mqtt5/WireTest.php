<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Protocol\Mqtt5\Wire;
use PhpMqtt\Client\Protocol\Mqtt5\WireReader;
use PHPUnit\Framework\TestCase;

/**
 * Tests the stateless MQTT 5 wire primitive helpers.
 *
 * @package Tests\Unit\Mqtt5
 */
class WireTest extends TestCase
{
    /**
     * @dataProvider variableByteIntegerProvider
     */
    public function testVariableByteIntegerEncodingAndDecoding(int $value, string $hex): void
    {
        $encoded = Wire::encodeVariableByteInteger($value);

        $this->assertSame($hex, bin2hex($encoded));

        $reader = new WireReader($encoded . "\xFF");

        $this->assertSame($value, $reader->readVariableByteInteger());
        $this->assertSame(1, $reader->remaining());
    }

    /**
     * @return array<string, array{int, string}>
     */
    public function variableByteIntegerProvider(): array
    {
        return [
            'zero'         => [0, '00'],
            'max one byte' => [127, '7f'],
            'min two byte' => [128, '8001'],
            'max two byte' => [16_383, 'ff7f'],
            'min three'    => [16_384, '808001'],
            'max three'    => [2_097_151, 'ffff7f'],
            'min four'     => [2_097_152, '80808001'],
            'max four'     => [268_435_455, 'ffffff7f'],
        ];
    }

    public function testVariableByteIntegerEncodingRejectsOutOfRangeValues(): void
    {
        foreach ([-1, 268_435_456] as $value) {
            try {
                Wire::encodeVariableByteInteger($value);
                $this->fail('Expected an invalid argument exception.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('variable byte integer', $exception->getMessage());
            }
        }
    }

    /**
     * @dataProvider malformedVariableByteIntegerProvider
     */
    public function testVariableByteIntegerDecodingRejectsMalformedInput(string $hex): void
    {
        $this->expectException(InvalidMessageException::class);

        (new WireReader(hex2bin($hex)))->readVariableByteInteger();
    }

    /**
     * @return array<string, array{string}>
     */
    public function malformedVariableByteIntegerProvider(): array
    {
        return [
            'truncated before first byte' => [''], // empty buffer
            'continuation without terminator' => ['80'],
            'four bytes all continuing'       => ['80808080'],
            'five byte encoding'              => ['8080808001'],
            'non-minimal two byte zero'       => ['8000'],
            'non-minimal three byte'          => ['808000'],
        ];
    }

    public function testTwoAndFourByteIntegerEncoding(): void
    {
        $this->assertSame('0000', bin2hex(Wire::encodeTwoByteInteger(0)));
        $this->assertSame('ffff', bin2hex(Wire::encodeTwoByteInteger(65_535)));
        $this->assertSame('00000000', bin2hex(Wire::encodeFourByteInteger(0)));
        $this->assertSame('ffffffff', bin2hex(Wire::encodeFourByteInteger(4_294_967_295)));

        $encoded = Wire::encodeTwoByteInteger(42) . Wire::encodeFourByteInteger(300);
        $reader  = new WireReader($encoded);

        $this->assertSame(42, $reader->readTwoByteInteger());
        $this->assertSame(300, $reader->readFourByteInteger());
        $this->assertTrue($reader->isConsumed());
    }

    public function testIntegerEncodingRejectsOutOfRangeValues(): void
    {
        foreach ([-1, 65_536] as $value) {
            try {
                Wire::encodeTwoByteInteger($value);
                $this->fail('Expected an invalid argument exception.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('two byte integer', $exception->getMessage());
            }
        }

        foreach ([-1, 4_294_967_296] as $value) {
            try {
                Wire::encodeFourByteInteger($value);
                $this->fail('Expected an invalid argument exception.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('four byte integer', $exception->getMessage());
            }
        }
    }

    public function testUtf8StringEncoding(): void
    {
        $this->assertSame('000141', bin2hex(Wire::encodeUtf8String('A')));
        $this->assertSame('0002c3a4', bin2hex(Wire::encodeUtf8String("\xC3\xA4")));
        $this->assertSame('0003e282ac', bin2hex(Wire::encodeUtf8String("\xE2\x82\xAC")));
        $this->assertSame('0004f09f9880', bin2hex(Wire::encodeUtf8String("\xF0\x9F\x98\x80")));
        $this->assertSame("\x00\x03abc", Wire::encodeUtf8String('abc'));
    }

    public function testBinaryDataEncodingIsLengthPrefixedAndBinarySafe(): void
    {
        $this->assertSame('000300ff00', bin2hex(Wire::encodeBinaryData("\x00\xFF\x00")));

        $reader = new WireReader("\x00\x03\x00\xFF\x00");
        $this->assertSame("\x00\xFF\x00", $reader->readBinaryData());
    }

    public function testUtf8StringRejectsLengthOverLimit(): void
    {
        $this->expectException(InvalidMessageException::class);

        Wire::encodeUtf8String(str_repeat('a', 65_536));
    }

    public function testBinaryDataRejectsLengthOverLimit(): void
    {
        $this->expectException(InvalidMessageException::class);

        Wire::encodeBinaryData(str_repeat('a', 65_536));
    }

    /**
     * @dataProvider validUtf8Provider
     */
    public function testUtf8ValidationAcceptsWellFormedStrings(string $value): void
    {
        Wire::validateUtf8String($value);

        $this->assertSame($value, (new WireReader(Wire::encodeUtf8String($value)))->readUtf8String());
    }

    /**
     * @return array<string, array{string}>
     */
    public function validUtf8Provider(): array
    {
        return [
            'ascii'            => ['hello'],
            'two byte'         => ["\xC3\xA4"],
            'three byte'       => ["\xE2\x82\xAC"],
            'four byte'        => ["\xF0\x9F\x98\x80"],
            'control chars'    => ["\x01\x1F\x7F"],
            'empty'            => [''],
            'lowest two byte'  => ["\xC2\x80"],
            'lowest three'     => ["\xE0\xA0\x80"],
            'lowest four'      => ["\xF0\x90\x80\x80"],
        ];
    }

    /**
     * @dataProvider invalidUtf8Provider
     */
    public function testUtf8ValidationRejectsMalformedAndForbiddenStrings(string $value): void
    {
        $this->expectException(InvalidMessageException::class);

        Wire::validateUtf8String($value);
    }

    /**
     * @return array<string, array{string}>
     */
    public function invalidUtf8Provider(): array
    {
        return [
            'invalid lead byte ff'        => ["\xFF"],
            'invalid lead byte fe'        => ["\xFE"],
            'overlong c0'                 => ["\xC0\x80"],
            'overlong c1'                 => ["\xC1\xBF"],
            'overlong three byte'         => ["\xE0\x80\x80"],
            'overlong four byte'          => ["\xF0\x80\x80\x80"],
            'lone continuation'           => ["\x80"],
            'truncated two byte'          => ["\xC3"],
            'truncated three byte'        => ["\xE2\x82"],
            'truncated four byte'         => ["\xF0\x9F\x98"],
            'missing continuation'        => ["\xE2A\xAC"],
            'surrogate high'              => ["\xED\xA0\x80"],
            'surrogate low'               => ["\xED\xBF\xBF"],
            'above max code point'        => ["\xF4\x90\x80\x80"],
            'null character'              => ["\x00"],
            'null inside string'          => ["a\x00b"],
            'noncharacter fffe'           => ["\xEF\xBF\xBE"],
            'noncharacter ffff'           => ["\xEF\xBF\xBF"],
            'noncharacter fdd0'           => ["\xEF\xB7\x90"],
            'noncharacter 10fffe'         => ["\xF4\x8F\xBF\xBE"],
        ];
    }

    public function testTopicNameValidation(): void
    {
        Wire::validateTopicName('a/b');
        Wire::validateTopicName('$SYS/broker');
        Wire::validateTopicName('', 'topic', true);

        foreach (['', 'a/+', 'a/#', '#', 'a/+/b'] as $invalid) {
            try {
                Wire::validateTopicName($invalid);
                $this->fail('Expected topic name to be rejected: ' . $invalid);
            } catch (ProtocolViolationException $exception) {
                $this->assertStringContainsString('topic name', $exception->getMessage());
            }
        }
    }

    public function testTopicFilterValidation(): void
    {
        foreach (['a/b', 'a/+/c', 'a/#', '#', '+', '$share/group/topic', '+/+'] as $valid) {
            Wire::validateTopicFilter($valid);
        }

        foreach (['', 'a/#/b', 'a/b#', 'a/b+c', 'a/#c', 'a/+b', '$share/', '$share//t', '$share/g', '$share/g/', '$share/g+/t', '$share/g#/t'] as $invalid) {
            try {
                Wire::validateTopicFilter($invalid);
                $this->fail('Expected topic filter to be rejected: ' . $invalid);
            } catch (ProtocolViolationException $exception) {
                $this->assertStringContainsString('topic filter', $exception->getMessage());
            }
        }
    }

    public function testWireReaderRejectsTruncatedFields(): void
    {
        $reader = new WireReader("\x00\x05abc");

        $this->expectException(InvalidMessageException::class);
        $reader->readUtf8String();
    }

    public function testWireReaderRejectsUnexpectedTrailingBytes(): void
    {
        $reader = new WireReader("\x01\x02");

        $this->expectException(InvalidMessageException::class);
        $reader->assertConsumed('test packet');
    }

    public function testWireReaderReadRemainingConsumesEverything(): void
    {
        $reader = new WireReader("\x00\x01\x02\x03");

        $this->assertSame("\x00\x01", $reader->readBytes(2));
        $this->assertSame("\x02\x03", $reader->readRemaining());
        $this->assertSame(0, $reader->remaining());
        $this->assertTrue($reader->isConsumed());
    }
}
