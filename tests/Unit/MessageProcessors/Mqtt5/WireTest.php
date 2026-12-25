<?php

declare(strict_types=1);

namespace Tests\Unit\MessageProcessors\Mqtt5;

use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\MessageProcessors\Mqtt5\Wire;
use PHPUnit\Framework\TestCase;

class WireTest extends TestCase
{
    /** @dataProvider integerExamples */
    public function testVariableInteger(int $value, string $hex): void
    {
        $wire = new Wire(hex2bin($hex));
        $this->assertSame($value, $wire->readVariableInteger());
        $this->assertSame(0, $wire->remaining());
        $this->assertSame($hex, bin2hex($wire->encodeVariableInteger($value)));
    }

    public static function integerExamples(): array
    {
        return [
            [0, '00'], [127, '7f'], [128, '8001'], [16383, 'ff7f'],
            [16384, '808001'], [2097151, 'ffff7f'], [2097152, '80808001'], [268435455, 'ffffff7f']
        ];
    }

    /** @dataProvider invalidIntegers */
    public function testRejectsMalformedIntegers(string $hex): void
    {
        $this->expectException(InvalidMessageException::class);
        (new Wire(hex2bin($hex)))->readVariableInteger();
    }

    public static function invalidIntegers(): array
    {
        return [[''], ['80'], ['8000'], ['8100'], ['ffff8000'], ['8080808001']];
    }

    public function testStringLengthsCountBytesAndPreserveByteOrderMarks(): void
    {
        $text = "\xef\xbb\xbfé";
        $wire = new Wire("\0\5" . $text);
        $this->assertSame($text, $wire->readString());
        $this->assertSame("\0\5" . $text, $wire->encodeString($text));
    }

    public function testBinaryLengthLimit(): void
    {
        $data = str_repeat("\xff", 65535);
        $wire = new Wire("\xff\xff" . $data);
        $this->assertSame($data, $wire->readBinary());
        $this->assertSame("\xff\xff" . $data, $wire->encodeBinary($data));

        $this->expectException(InvalidMessageException::class);
        $wire->encodeBinary($data . 'x');
    }

    /** @dataProvider invalidValues */
    public function testRejectsInvalidValues(string $method, mixed $value): void
    {
        $this->expectException(InvalidMessageException::class);
        (new Wire())->$method($value);
    }

    public static function invalidValues(): array
    {
        return [
            ['encodeVariableInteger', -1], ['encodeVariableInteger', 268435456],
            ['encodeString', "\0"], ['encodeString', "\xc0\x80"], ['encodeString', "\xed\xa0\x80"]
        ];
    }
}
