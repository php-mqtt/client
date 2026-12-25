<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Protocol\Mqtt5\Mqtt5PacketCodec;
use PHPUnit\Framework\TestCase;

/**
 * Tests malformed, truncated and protocol-violating packet rejection.
 *
 * @package Tests\Unit\Mqtt5
 */
class MalformedPacketTest extends TestCase
{
    private Mqtt5PacketCodec $codec;

    protected function setUp(): void
    {
        $this->codec = new Mqtt5PacketCodec();
    }

    public function testDecodeRejectsEmptyPacket(): void
    {
        $this->expectException(InvalidMessageException::class);

        $this->codec->decode('');
    }

    public function testDecodeRejectsTruncatedFixedHeaderAndRemainingLength(): void
    {
        foreach (["\x20", "\x20\x80", "\x20\x80\x80"] as $wire) {
            try {
                $this->codec->decode($wire);
                $this->fail('Expected truncated packet to be rejected.');
            } catch (InvalidMessageException $exception) {
                $this->assertStringContainsString('truncated', strtolower($exception->getMessage()));
            }
        }
    }

    public function testDecodeRejectsReservedPacketType(): void
    {
        $this->expectException(InvalidMessageException::class);

        $this->codec->decode("\x00\x00");
    }

    public function testDecodeRejectsMalformedRemainingLengths(): void
    {
        foreach (["\x30\x80\x00", "\x30\xFF\xFF\xFF\xFF\x01"] as $wire) {
            try {
                $this->codec->decode($wire);
                $this->fail('Expected malformed remaining length to be rejected.');
            } catch (InvalidMessageException $exception) {
                $this->assertStringContainsString('remaining length', strtolower($exception->getMessage()));
            }
        }
    }

    public function testDecodeRejectsTrailingBytesAfterPacketBody(): void
    {
        $this->expectException(InvalidMessageException::class);

        $this->codec->decode("\xC0\x00\x00");
    }

    /**
     * @dataProvider invalidFixedHeaderFlagsProvider
     */
    public function testDecodeRejectsInvalidFixedHeaderFlags(string $firstByteHex): void
    {
        $this->expectException(InvalidMessageException::class);

        $this->codec->decode(hex2bin($firstByteHex));
    }

    /**
     * @return array<string, array{string}>
     */
    public function invalidFixedHeaderFlagsProvider(): array
    {
        return [
            'CONNECT flags'     => ['11'],
            'CONNACK flags'     => ['21'],
            'PUBACK flags'      => ['41'],
            'PUBREC flags'      => ['51'],
            'PUBREL flags zero' => ['60'],
            'PUBCOMP flags'     => ['71'],
            'SUBSCRIBE flags'   => ['80'],
            'SUBACK flags'      => ['91'],
            'UNSUBSCRIBE flags' => ['A0'],
            'UNSUBACK flags'    => ['B1'],
            'PINGREQ flags'     => ['C1'],
            'PINGRESP flags'    => ['D1'],
            'DISCONNECT flags'  => ['E1'],
            'AUTH flags'        => ['F1'],
            'PUBLISH QoS 3'     => ['36'],
            'PUBLISH DUP QoS 0' => ['38'],
        ];
    }

    public function testEncodeRejectsPasswordWithoutUsername(): void
    {
        $packet = new \PhpMqtt\Client\Protocol\Mqtt5\ConnectPacket(
            'client',
            true,
            60,
            new \PhpMqtt\Client\Protocol\Mqtt5\ConnectProperties(),
            null,
            null,
            'secret'
        );

        $this->expectException(ProtocolViolationException::class);

        $this->codec->encode($packet);
    }

    public function testDecodeRejectsPasswordFlagWithoutUsernameFlag(): void
    {
        $body = $this->connectBody(0x40 | 0x02, 'client', '', $this->bytes('secret'));

        $this->expectException(ProtocolViolationException::class);

        $this->codec->decode($this->raw(0x10, $body));
    }

    public function testPingPacketsRejectNonZeroRemainingLength(): void
    {
        foreach ([0xC0, 0xD0] as $firstByte) {
            try {
                $this->codec->decode(chr($firstByte) . "\x01\x00");
                $this->fail('Expected PING packet with body to be rejected.');
            } catch (InvalidMessageException $exception) {
                $this->assertStringContainsString('remaining length', strtolower($exception->getMessage()));
            }
        }
    }

    public function testConnectRejectsWrongProtocolName(): void
    {
        $body = "\x00\x04MQTX\x05\x00\x00\x00\x00\x00\x00";

        $this->expectException(ProtocolViolationException::class);
        $this->codec->decode($this->raw(0x10, $body));
    }

    public function testConnectRejectsWrongProtocolVersion(): void
    {
        $body = "\x00\x04MQTT\x04\x00\x00\x00\x00\x00\x00";

        $this->expectException(ProtocolViolationException::class);
        $this->codec->decode($this->raw(0x10, $body));
    }

    public function testConnectRejectsReservedConnectFlag(): void
    {
        $this->expectException(InvalidMessageException::class);

        $this->codec->decode($this->raw(0x10, $this->connectBody(0x01)));
    }

    public function testConnectRejectsWillQosAndRetainWithoutWillFlag(): void
    {
        foreach ([0x08, 0x20] as $flags) {
            try {
                $this->codec->decode($this->raw(0x10, $this->connectBody($flags)));
                $this->fail('Expected invalid will flags to be rejected.');
            } catch (ProtocolViolationException $exception) {
                $this->assertStringContainsString('Will', $exception->getMessage());
            }
        }
    }

    public function testConnectRejectsWillQosThree(): void
    {
        $body = $this->connectBody(0x1C, '', '', "\x00" . $this->bytes('') . $this->bytes('t') . $this->bytes('p'));

        $this->expectException(ProtocolViolationException::class);
        $this->codec->decode($this->raw(0x10, $body));
    }

    public function testConnectRejectsMalformedClientIdentifierUtf8(): void
    {
        $body = "\x00\x04MQTT\x05\x00\x00\x00\x00" . $this->bytes("\xC0\xAF");

        $this->expectException(InvalidMessageException::class);
        $this->codec->decode($this->raw(0x10, $body));
    }

    public function testConnectRejectsNullCharacterInClientIdentifier(): void
    {
        $body = "\x00\x04MQTT\x05\x00\x00\x00\x00" . $this->bytes("a\x00b");

        $this->expectException(InvalidMessageException::class);
        $this->codec->decode($this->raw(0x10, $body));
    }

    public function testConnectRejectsDisallowedProperty(): void
    {
        $body = $this->connectBody(0, '', "\x23\x00\x01");

        $this->expectException(ProtocolViolationException::class);
        $this->codec->decode($this->raw(0x10, $body));
    }

    public function testConnectRejectsDuplicateProperty(): void
    {
        $body = $this->connectBody(0, '', "\x11\x00\x00\x00\x01\x11\x00\x00\x00\x02");

        $this->expectException(ProtocolViolationException::class);
        $this->codec->decode($this->raw(0x10, $body));
    }

    public function testConnectRejectsAuthenticationDataWithoutMethod(): void
    {
        $body = $this->connectBody(0, '', "\x16\x00\x01\x01");

        $this->expectException(ProtocolViolationException::class);
        $this->codec->decode($this->raw(0x10, $body));
    }

    public function testConnectRejectsUnknownPropertyIdentifier(): void
    {
        $body = $this->connectBody(0, '', "\x3F\x00");

        $this->expectException(InvalidMessageException::class);
        $this->codec->decode($this->raw(0x10, $body));
    }

    public function testConnectRejectsInvalidPropertyValue(): void
    {
        $body = $this->connectBody(0, '', "\x21\x00\x00");

        $this->expectException(ProtocolViolationException::class);
        $this->codec->decode($this->raw(0x10, $body));
    }

    public function testConnectRejectsMalformedPropertyLength(): void
    {
        $body = "\x00\x04MQTT\x05\x00\x00\x00\x05\x11\x00\x00\x00\x01";

        $this->expectException(InvalidMessageException::class);
        $this->codec->decode($this->raw(0x10, $body));
    }

    public function testConnectRejectsWildcardWillTopic(): void
    {
        $body = $this->willConnectBody('', 'a/#', 'p');

        $this->expectException(ProtocolViolationException::class);
        $this->codec->decode($this->raw(0x10, $body));
    }

    public function testConnectRejectsDisallowedWillProperty(): void
    {
        $body = $this->willConnectBody("\x11\x00\x00\x00\x01", 't', 'p');

        $this->expectException(ProtocolViolationException::class);
        $this->codec->decode($this->raw(0x10, $body));
    }

    public function testConnectRejectsDuplicateWillProperty(): void
    {
        $body = $this->willConnectBody("\x01\x01\x01\x01", 't', 'p');

        $this->expectException(ProtocolViolationException::class);
        $this->codec->decode($this->raw(0x10, $body));
    }

    public function testConnectRejectsTrailingBytes(): void
    {
        $body = $this->connectBody(0, 'cid', '', "\x00");

        $this->expectException(InvalidMessageException::class);
        $this->codec->decode($this->raw(0x10, $body));
    }

    public function testConnAckRejectsTruncatedBody(): void
    {
        foreach (["\x00", "\x00\x00"] as $body) {
            try {
                $this->codec->decode($this->raw(0x20, $body));
                $this->fail('Expected truncated CONNACK to be rejected.');
            } catch (InvalidMessageException $exception) {
                $this->assertStringContainsString('truncated', strtolower($exception->getMessage()));
            }
        }
    }

    public function testConnAckRejectsReservedAcknowledgeFlags(): void
    {
        $this->expectException(InvalidMessageException::class);

        $this->codec->decode($this->raw(0x20, "\x02\x00\x00"));
    }

    public function testConnAckRejectsUnknownReasonCode(): void
    {
        $this->expectException(ProtocolViolationException::class);

        $this->codec->decode($this->raw(0x20, "\x00\x7F\x00"));
    }

    public function testConnAckRejectsReasonCodeInvalidForPacket(): void
    {
        $this->expectException(ProtocolViolationException::class);

        $this->codec->decode($this->raw(0x20, "\x00\x01\x00"));
    }

    public function testConnAckRejectsSessionPresentWithFailedReasonCode(): void
    {
        $this->expectException(ProtocolViolationException::class);

        $this->codec->decode($this->raw(0x20, "\x01\x86\x00"));
    }

    public function testConnAckRejectsInvalidPropertyValues(): void
    {
        $cases = [
            "\x02\x24\x02",             // maximum QoS 2
            "\x03\x23\x00\x01",         // topic alias is not valid in CONNACK
            "\x04\x24\x01\x24\x01",     // duplicate maximum QoS
            "\x03\x21\x00\x00",         // receive maximum 0
            "\x04\x16\x00\x01\x01",     // authentication data without method
        ];

        foreach ($cases as $properties) {
            $body = "\x00\x00" . $properties;
            try {
                $this->codec->decode($this->raw(0x20, $body));
                $this->fail('Expected invalid CONNACK properties to be rejected.');
            } catch (ProtocolViolationException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testConnAckRejectsMalformedAssignedClientIdentifierUtf8(): void
    {
        $body = "\x00\x00\x05\x12\x00\x02\xC0\xAF";

        $this->expectException(InvalidMessageException::class);
        $this->codec->decode($this->raw(0x20, $body));
    }

    public function testConnAckRejectsUnknownPropertyIdentifier(): void
    {
        $body = "\x00\x00\x02\x3F\x00";

        $this->expectException(InvalidMessageException::class);
        $this->codec->decode($this->raw(0x20, $body));
    }

    public function testPublishRejectsTopicViolations(): void
    {
        $cases = [
            "\x00\x00\x00",                     // empty topic without alias
            $this->bytes('a/#') . "\x00",        // wildcard topic
            $this->bytes('a/+') . "\x00",        // wildcard topic
        ];

        foreach ($cases as $body) {
            try {
                $this->codec->decode($this->raw(0x30, $body));
                $this->fail('Expected invalid PUBLISH topic to be rejected.');
            } catch (ProtocolViolationException $exception) {
                $this->assertStringContainsString('topic name', strtolower($exception->getMessage()));
            }
        }
    }

    public function testPublishRejectsMalformedTopicUtf8(): void
    {
        foreach ([$this->bytes("\xC0\xAF"), $this->bytes("\xED\xA0\x80"), $this->bytes("a\x00b")] as $topic) {
            try {
                $this->codec->decode($this->raw(0x30, $topic . "\x00"));
                $this->fail('Expected malformed PUBLISH topic UTF-8 to be rejected.');
            } catch (InvalidMessageException $exception) {
                $this->assertStringContainsString('topic name', strtolower($exception->getMessage()));
            }
        }
    }

    public function testPublishRejectsTruncatedTopicAndPropertyFields(): void
    {
        $cases = [
            "\x00\x05ab\x00",                 // topic length beyond body
            $this->bytes('t') . "\x05\x01\x01", // property section length beyond body
            $this->bytes('t') . "\x02\x01",   // property value truncated
            $this->bytes('t') . "\x02\x01",   // duplicate of above for clarity
        ];

        foreach ($cases as $body) {
            try {
                $this->codec->decode($this->raw(0x30, $body));
                $this->fail('Expected truncated PUBLISH to be rejected.');
            } catch (InvalidMessageException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testPublishRejectsPacketIdentifierViolations(): void
    {
        try {
            $this->codec->decode($this->raw(0x32, $this->bytes('t') . "\x00\x00\x00"));
            $this->fail('Expected packet identifier 0 to be rejected.');
        } catch (ProtocolViolationException $exception) {
            $this->assertStringContainsString('identifier', strtolower($exception->getMessage()));
        }

        $this->expectException(InvalidMessageException::class);
        $this->codec->decode($this->raw(0x32, $this->bytes('t') . "\x00"));
    }

    public function testPublishRejectsPropertyViolations(): void
    {
        $cases = [
            "\x02\x3F\x00",                             // unknown property id
            "\x05\x11\x00\x00\x00\x01",                 // session expiry not allowed
            "\x04\x01\x01\x01\x01",                     // duplicate payload format
            "\x02\x01\x02",                             // payload format 2
            "\x03\x23\x00\x00",                         // topic alias 0
            "\x06\x08\x00\x03a/#",                      // wildcard response topic
            "\x02\x0B\x00",                             // subscription identifier 0
            "\x05\x03\x00\x02\xC0\xAF",                 // malformed content type UTF-8
            "\x05\x26\x00\x01k\x00\x01",                // truncated user property value
        ];

        foreach ($cases as $properties) {
            $body = $this->bytes('t') . $properties;
            try {
                $this->codec->decode($this->raw(0x30, $body));
                $this->fail('Expected invalid PUBLISH property to be rejected.');
            } catch (InvalidMessageException | ProtocolViolationException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testAcknowledgementPacketsRejectTruncatedBodiesAndZeroIdentifiers(): void
    {
        foreach ([0x40, 0x50, 0x62, 0x70] as $firstByte) {
            foreach (['', "\x00"] as $body) {
                try {
                    $this->codec->decode($this->raw($firstByte, $body));
                    $this->fail('Expected truncated acknowledgement to be rejected.');
                } catch (InvalidMessageException $exception) {
                    $this->assertNotSame('', $exception->getMessage());
                }
            }

            try {
                $this->codec->decode($this->raw($firstByte, "\x00\x00"));
                $this->fail('Expected acknowledgement packet identifier 0 to be rejected.');
            } catch (ProtocolViolationException $exception) {
                $this->assertStringContainsString('identifier', strtolower($exception->getMessage()));
            }
        }
    }

    public function testAcknowledgementPacketsRejectInvalidReasonCodes(): void
    {
        $cases = [
            [0x40, "\x00\x01\x7F"],    // unknown reason code
            [0x40, "\x00\x01\x92"],    // packet identifier not found invalid in PUBACK
            [0x50, "\x00\x01\x92"],    // invalid in PUBREC
            [0x50, "\x00\x01\x84"],    // unsupported protocol version invalid in PUBREC
            [0x62, "\x00\x01\x10"],    // no matching subscribers invalid in PUBREL
            [0x70, "\x00\x01\x10"],    // no matching subscribers invalid in PUBCOMP
        ];

        foreach ($cases as [$firstByte, $body]) {
            try {
                $this->codec->decode($this->raw($firstByte, $body));
                $this->fail('Expected invalid acknowledgement reason code to be rejected.');
            } catch (ProtocolViolationException $exception) {
                $this->assertStringContainsString('reason code', strtolower($exception->getMessage()));
            }
        }
    }

    public function testAcknowledgementAcceptsExplicitZeroLengthPropertySection(): void
    {
        $packet = $this->codec->decode($this->raw(0x62, "\x00\x01\x92\x00"));

        $this->assertInstanceOf(\PhpMqtt\Client\Protocol\Mqtt5\PubRelPacket::class, $packet);
        $this->assertSame('6203000192', bin2hex($this->codec->encode($packet)));
    }

    public function testAcknowledgementPropertySectionMalformed(): void
    {
        $cases = [
            InvalidMessageException::class => [
                "\x00\x01\x00\x05",                                         // property section truncated
                "\x00\x01\x00\x02\x3F\x00",                                 // unknown property identifier
                "\x00\x01\x00\x00\x00",                                     // trailing byte after property section
            ],
            ProtocolViolationException::class => [
                "\x00\x01\x00\x05\x11\x00\x00\x00\x01",                    // session expiry not allowed
                "\x00\x01\x00\x08\x1F\x00\x01r\x1F\x00\x01r",              // duplicate reason string
            ],
        ];

        foreach ($cases as $exceptionClass => $bodies) {
            foreach ($bodies as $body) {
                try {
                    $this->codec->decode($this->raw(0x40, $body));
                    $this->fail('Expected malformed acknowledgement property section to be rejected.');
                } catch (\Throwable $exception) {
                    $this->assertInstanceOf($exceptionClass, $exception);
                }
            }
        }
    }

    public function testSubscribeRejectsMalformedPackets(): void
    {
        // Packet identifier zero is a protocol violation.
        try {
            $this->codec->decode($this->raw(0x82, "\x00\x00\x00" . $this->bytes('a') . "\x00"));
            $this->fail('Expected SUBSCRIBE packet identifier 0 to be rejected.');
        } catch (ProtocolViolationException $exception) {
            $this->assertStringContainsString('identifier', strtolower($exception->getMessage()));
        }

        $protocolViolations = [
            "\x00\x07\x00",                                                    // empty payload
            "\x00\x07\x00" . $this->bytes('a/#/b') . "\x00",                    // invalid filter
            "\x00\x07\x00" . $this->bytes('a') . "\x03",                        // QoS 3
            "\x00\x07\x00" . $this->bytes('a') . "\x30",                        // retain handling 3
            "\x00\x07\x00" . $this->bytes('$share/g/t') . "\x04",               // no local on shared
            "\x00\x07\x02\x0B\x00" . $this->bytes('a') . "\x00",                // subscription id 0
            "\x00\x07\x04\x0B\x01\x0B\x01" . $this->bytes('a') . "\x00",        // duplicate subscription id
            "\x00\x07\x05\x11\x00\x00\x00\x01" . $this->bytes('a') . "\x00",    // session expiry not allowed
        ];

        foreach ($protocolViolations as $body) {
            try {
                $this->codec->decode($this->raw(0x82, $body));
                $this->fail('Expected invalid SUBSCRIBE packet to be rejected.');
            } catch (ProtocolViolationException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }

        $malformed = [
            "\x00\x07\x00" . $this->bytes('a') . "\x40",                       // reserved option bit
            "\x00\x07\x00" . $this->bytes('a') . "\x80",                       // reserved option bit
            "\x00\x07\x00" . $this->bytes("\xC0\xAF") . "\x00",                // malformed UTF-8 filter
            "\x00\x07\x00" . $this->bytes('a'),                                 // missing options byte
            "\x00\x07",                                                         // missing property length
            "\x00\x07\x05\x01",                                                 // truncated properties
        ];

        foreach ($malformed as $body) {
            try {
                $this->codec->decode($this->raw(0x82, $body));
                $this->fail('Expected malformed SUBSCRIBE packet to be rejected.');
            } catch (InvalidMessageException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testSubscribeRejectsUnknownPropertyIdentifier(): void
    {
        $body = "\x00\x07\x02\x3F\x00" . $this->bytes('a') . "\x00";

        $this->expectException(InvalidMessageException::class);
        $this->codec->decode($this->raw(0x82, $body));
    }

    public function testSubAckRejectsMalformedPackets(): void
    {
        try {
            $this->codec->decode($this->raw(0x90, "\x00\x00\x00\x00"));
            $this->fail('Expected SUBACK packet identifier 0 to be rejected.');
        } catch (ProtocolViolationException $exception) {
            $this->assertStringContainsString('identifier', strtolower($exception->getMessage()));
        }

        $protocolViolations = [
            "\x00\x08\x00\x7F",                   // unknown reason code
            "\x00\x08\x00\x10",                   // no matching subscribers invalid for SUBACK
            "\x00\x08\x03\x23\x00\x01\x00",        // topic alias not allowed
            "\x00\x08\x08\x1F\x00\x01r\x1F\x00\x01r\x00", // duplicate reason string
        ];

        foreach ($protocolViolations as $body) {
            try {
                $this->codec->decode($this->raw(0x90, $body));
                $this->fail('Expected invalid SUBACK packet to be rejected.');
            } catch (ProtocolViolationException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }

        $malformed = [
            "\x00\x08\x00",       // no reason codes
            "\x00\x08",           // missing property length
            "\x00\x08\x05\x1F",   // truncated properties
        ];

        foreach ($malformed as $body) {
            try {
                $this->codec->decode($this->raw(0x90, $body));
                $this->fail('Expected malformed SUBACK packet to be rejected.');
            } catch (InvalidMessageException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testUnsubscribeRejectsMalformedPackets(): void
    {
        try {
            $this->codec->decode($this->raw(0xA2, "\x00\x00\x00" . $this->bytes('a')));
            $this->fail('Expected UNSUBSCRIBE packet identifier 0 to be rejected.');
        } catch (ProtocolViolationException $exception) {
            $this->assertStringContainsString('identifier', strtolower($exception->getMessage()));
        }

        $protocolViolations = [
            "\x00\x09\x00",                                             // empty payload
            "\x00\x09\x00" . $this->bytes('a/#/b'),                     // invalid filter
            "\x00\x09\x02\x0B\x01" . $this->bytes('a'),                 // subscription id not allowed
            "\x00\x09\x02\x3F\x00" . $this->bytes('a'),                 // unknown property id is malformed, handled below
        ];

        foreach ($protocolViolations as $index => $body) {
            try {
                $this->codec->decode($this->raw(0xA2, $body));
                $this->fail('Expected invalid UNSUBSCRIBE packet to be rejected.');
            } catch (\Throwable $exception) {
                if ($index === 3) {
                    $this->assertInstanceOf(InvalidMessageException::class, $exception);
                } else {
                    $this->assertInstanceOf(ProtocolViolationException::class, $exception);
                }
            }
        }

        $malformed = [
            "\x00\x09\x00" . $this->bytes("\xC0\xAF"),                  // malformed UTF-8 filter
            "\x00\x09\x00\x00\x05a",                                    // truncated filter
            "\x00\x09",                                                 // missing property length
        ];

        foreach ($malformed as $body) {
            try {
                $this->codec->decode($this->raw(0xA2, $body));
                $this->fail('Expected malformed UNSUBSCRIBE packet to be rejected.');
            } catch (InvalidMessageException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testUnsubAckRejectsMalformedPackets(): void
    {
        try {
            $this->codec->decode($this->raw(0xB0, "\x00\x00\x00\x00"));
            $this->fail('Expected UNSUBACK packet identifier 0 to be rejected.');
        } catch (ProtocolViolationException $exception) {
            $this->assertStringContainsString('identifier', strtolower($exception->getMessage()));
        }

        $protocolViolations = [
            "\x00\x09\x00\x7F",             // unknown reason code
            "\x00\x09\x00\x10",             // no matching subscribers invalid for UNSUBACK
            "\x00\x09\x05\x11\x00\x00\x00\x01\x00", // session expiry not allowed
            "\x00\x09\x08\x1F\x00\x01r\x1F\x00\x01r\x00", // duplicate reason string
        ];

        foreach ($protocolViolations as $body) {
            try {
                $this->codec->decode($this->raw(0xB0, $body));
                $this->fail('Expected invalid UNSUBACK packet to be rejected.');
            } catch (ProtocolViolationException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }

        $malformed = [
            "\x00\x09\x00",
            "\x00\x09",
            "\x00\x09\x05\x1F",
        ];

        foreach ($malformed as $body) {
            try {
                $this->codec->decode($this->raw(0xB0, $body));
                $this->fail('Expected malformed UNSUBACK packet to be rejected.');
            } catch (InvalidMessageException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testDisconnectRejectsMalformedPackets(): void
    {
        foreach (["\x7F", "\x10"] as $body) {
            try {
                $this->codec->decode($this->raw(0xE0, $body));
                $this->fail('Expected invalid DISCONNECT reason code to be rejected.');
            } catch (ProtocolViolationException $exception) {
                $this->assertStringContainsString('reason code', strtolower($exception->getMessage()));
            }
        }

        $protocolViolations = [
            "\x00\x03\x23\x00\x01",                             // topic alias not allowed
            "\x00\x08\x1F\x00\x01r\x1F\x00\x01r",               // duplicate reason string
        ];

        foreach ($protocolViolations as $body) {
            try {
                $this->codec->decode($this->raw(0xE0, $body));
                $this->fail('Expected invalid DISCONNECT properties to be rejected.');
            } catch (ProtocolViolationException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }

        $malformed = [
            "\x00\x05\x1F",                 // truncated property section
            "\x00\x02\x3F\x00",             // unknown property identifier
        ];

        foreach ($malformed as $body) {
            try {
                $this->codec->decode($this->raw(0xE0, $body));
                $this->fail('Expected malformed DISCONNECT packet to be rejected.');
            } catch (InvalidMessageException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testDisconnectRejectsMalformedReasonCode(): void
    {
        $this->expectException(ProtocolViolationException::class);

        $this->codec->decode($this->raw(0xE0, "\x7F"));
    }

    public function testAuthRejectsMalformedPackets(): void
    {
        foreach (["\x7F", "\x10"] as $body) {
            try {
                $this->codec->decode($this->raw(0xF0, $body));
                $this->fail('Expected invalid AUTH reason code to be rejected.');
            } catch (ProtocolViolationException $exception) {
                $this->assertStringContainsString('reason code', strtolower($exception->getMessage()));
            }
        }

        $protocolViolations = [
            "\x00\x04\x16\x00\x01\x01",             // auth data without method
            "\x18",                                 // continue authentication without method
            "\x18\x00",                             // continue authentication without method and empty properties
            "\x00\x05\x11\x00\x00\x00\x01",         // session expiry not allowed
            "\x00\x08\x15\x00\x01m\x15\x00\x01m",   // duplicate auth method
        ];

        foreach ($protocolViolations as $body) {
            try {
                $this->codec->decode($this->raw(0xF0, $body));
                $this->fail('Expected invalid AUTH packet to be rejected.');
            } catch (ProtocolViolationException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }

        $malformed = [
            "\x00\x02\x3F\x00",             // unknown property identifier
            "\x00\x05\x15\x00\x02\xC0\xAF", // malformed UTF-8 auth method
            "\x18\x05\x15",                 // truncated property section
        ];

        foreach ($malformed as $body) {
            try {
                $this->codec->decode($this->raw(0xF0, $body));
                $this->fail('Expected malformed AUTH packet to be rejected.');
            } catch (InvalidMessageException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    /**
     * Builds a CONNECT body with the given flags, client identifier and properties.
     */
    private function connectBody(int $flags, string $clientId = '', string $properties = '', string $suffix = ''): string
    {
        return "\x00\x04MQTT\x05"
            . chr($flags)
            . "\x00\x00"
            . chr(strlen($properties))
            . $properties
            . $this->bytes($clientId)
            . $suffix;
    }

    /**
     * Builds a CONNECT body carrying a will message with the given will properties.
     */
    private function willConnectBody(string $willProperties, string $willTopic, string $willPayload): string
    {
        return "\x00\x04MQTT\x05"
            . "\x04"
            . "\x00\x00"
            . "\x00"
            . $this->bytes('')
            . chr(strlen($willProperties))
            . $willProperties
            . $this->bytes($willTopic)
            . $this->bytes($willPayload);
    }

    /**
     * Frames a packet body with a one-byte remaining length and the given first byte.
     */
    private function raw(int $firstByte, string $body): string
    {
        $this->assertLessThan(128, strlen($body));

        return chr($firstByte) . chr(strlen($body)) . $body;
    }

    /**
     * Prefixes a string with its two-byte length.
     */
    private function bytes(string $value): string
    {
        $this->assertLessThan(65_536, strlen($value));

        return pack('n', strlen($value)) . $value;
    }
}
