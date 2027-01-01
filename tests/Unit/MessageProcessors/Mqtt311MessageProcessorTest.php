<?php

declare(strict_types=1);

namespace Tests\Unit\MessageProcessors;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\Logger;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Persistence\SubscriptionRecord;
use PhpMqtt\Client\MessageProcessors\Mqtt311MessageProcessor;
use PHPUnit\Framework\TestCase;

class Mqtt311MessageProcessorTest extends TestCase
{
    public const CLIENT_ID = 'test-client';

    /** @var Mqtt311MessageProcessor */
    protected $messageProcessor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->messageProcessor = new Mqtt311MessageProcessor('test-client', new Logger('test.local', 1883, self::CLIENT_ID));
    }

    public function tryFindMessageInBuffer_testDataProvider(): array
    {
        return [
            // No message and/or no knowledge about the remaining length of the message.
            [hex2bin(''), false, null, null],
            [hex2bin('20'), false, null, null],

            // Incomplete message with knowledge about the remaining length of the message.
            [hex2bin('2002'), false, null, 4],
            [hex2bin('200200'), false, null, 4],

            // Buffer contains only one complete message.
            [hex2bin('20020000'), true, hex2bin('20020000'), null],
            [hex2bin('800a0a03612f6201632f6402'), true, hex2bin('800a0a03612f6201632f6402'), null],

            // Buffer contains more than one complete message.
            [hex2bin('2002000044'), true, hex2bin('20020000'), null],
            [hex2bin('4002000044'), true, hex2bin('40020000'), null],
            [hex2bin('400200004412345678'), true, hex2bin('40020000'), null],
        ];
    }

    /**
     * @dataProvider tryFindMessageInBuffer_testDataProvider
     *
     * @param string|null $expectedMessage
     * @param int|null    $expectedRequiredBytes
     */
    public function test_tryFindMessageInBuffer_finds_messages_correctly(
        string $buffer,
        bool $expectedResult,
        ?string $expectedMessage,
        ?int $expectedRequiredBytes
    ): void
    {
        $message       = null;
        $requiredBytes = -1;

        $result = $this->messageProcessor->tryFindMessageInBuffer($buffer, strlen($buffer), $message, $requiredBytes);

        $this->assertEquals($expectedResult, $result);
        $this->assertEquals($expectedMessage, $message);
        if ($expectedRequiredBytes !== null) {
            $this->assertEquals($expectedRequiredBytes, $requiredBytes);
        } else {
            $this->assertEquals(-1, $requiredBytes);
        }
    }

    public function test_tryFindMessageInBuffer_reads_from_consumed_offset_without_copying_prefix(): void
    {
        $prefix  = hex2bin('deadbeef');
        $message = hex2bin('20020000');

        $found         = null;
        $requiredBytes = -1;
        $result        = $this->messageProcessor->tryFindMessageInBufferAtOffset(
            $prefix . $message . hex2bin('44'),
            strlen($message) + 1,
            $found,
            $requiredBytes,
            strlen($prefix)
        );

        $this->assertTrue($result);
        $this->assertSame($message, $found);
        $this->assertSame(-1, $requiredBytes);

        $found         = null;
        $requiredBytes = -1;
        $result        = $this->messageProcessor->tryFindMessageInBufferAtOffset(
            $prefix . hex2bin('2002'),
            2,
            $found,
            $requiredBytes,
            strlen($prefix)
        );

        $this->assertFalse($result);
        $this->assertNull($found);
        $this->assertSame(4, $requiredBytes);

        // Sequential messages at non-zero offsets are located independently.
        $second        = hex2bin('40020001');
        $buffer        = $prefix . $message . $second;
        $offset        = strlen($prefix);
        $found         = null;
        $requiredBytes = -1;
        $this->assertTrue($this->messageProcessor->tryFindMessageInBufferAtOffset($buffer, strlen($buffer) - $offset, $found, $requiredBytes, $offset));
        $this->assertSame($message, $found);
        $offset       += strlen($message);
        $found         = null;
        $requiredBytes = -1;
        $this->assertTrue($this->messageProcessor->tryFindMessageInBufferAtOffset($buffer, strlen($buffer) - $offset, $found, $requiredBytes, $offset));
        $this->assertSame($second, $found);
    }

    public function test_tryFindMessageInBufferAtOffset_handles_multibyte_lengths_and_rejects_invalid_bounds(): void
    {
        $prefix  = 'prefix';
        $payload = str_repeat('x', 123);
        $body    = pack('n', 3) . 'a/b' . $payload; // 128 bytes -> remaining length 80 01
        $packet  = "\x30\x80\x01" . $body;

        $found         = null;
        $requiredBytes = -1;
        $this->assertTrue($this->messageProcessor->tryFindMessageInBufferAtOffset(
            $prefix . $packet . 'tail',
            strlen($packet) + 1,
            $found,
            $requiredBytes,
            strlen($prefix)
        ));
        $this->assertSame($packet, $found);

        $found         = null;
        $requiredBytes = -1;
        $this->assertFalse($this->messageProcessor->tryFindMessageInBufferAtOffset(
            $prefix . "\x30\x80\x01" . str_repeat('x', 20),
            20,
            $found,
            $requiredBytes,
            strlen($prefix)
        ));
        $this->assertNull($found);
        $this->assertSame(131, $requiredBytes);

        foreach ([-1, strlen($prefix) + 1] as $offset) {
            $found         = null;
            $requiredBytes = -1;
            $this->assertFalse($this->messageProcessor->tryFindMessageInBufferAtOffset(
                $prefix . "\x20\x02\x00\x00",
                4,
                $found,
                $requiredBytes,
                $offset
            ));
            $this->assertNull($found);
            $this->assertSame(-1, $requiredBytes);
        }

        $found         = null;
        $requiredBytes = -1;
        $this->assertFalse($this->messageProcessor->tryFindMessageInBufferAtOffset(
            $prefix . "\x20\x02\x00\x00",
            18,
            $found,
            $requiredBytes,
            strlen($prefix)
        ));
        $this->assertNull($found);
        $this->assertSame(-1, $requiredBytes);

        $found         = null;
        $requiredBytes = -1;
        $this->assertFalse($this->messageProcessor->tryFindMessageInBufferAtOffset(
            $prefix . "\x20\x02\x00\x00",
            -1,
            $found,
            $requiredBytes,
            strlen($prefix)
        ));
        $this->assertNull($found);
        $this->assertSame(-1, $requiredBytes);

        try {
            $this->messageProcessor->tryFindMessageInBufferAtOffset(
                $prefix . "\x30\x81\x00",
                3,
                $found,
                $requiredBytes,
                strlen($prefix)
            );
            $this->fail('Expected a non-minimal remaining length to be rejected.');
        } catch (InvalidMessageException) {
            // Expected.
        }

        try {
            $this->messageProcessor->tryFindMessageInBufferAtOffset(
                $prefix . "\x30\x80\x80\x80\x80\x00",
                5,
                $found,
                $requiredBytes,
                strlen($prefix)
            );
            $this->fail('Expected an overlong remaining length to be rejected.');
        } catch (InvalidMessageException) {
            // Expected.
        }
    }

    public function test_legacy_tryFindMessageInBuffer_override_signature_remains_compatible(): void
    {
        $processor = new class('test-client', new Logger('test.local', 1883, self::CLIENT_ID)) extends Mqtt311MessageProcessor {
            public function tryFindMessageInBuffer(string $buffer, int $bufferLength, ?string &$message = null, int &$requiredBytes = -1): bool
            {
                return parent::tryFindMessageInBuffer($buffer, $bufferLength, $message, $requiredBytes);
            }
        };

        $found         = null;
        $requiredBytes = -1;

        $this->assertTrue($processor->tryFindMessageInBuffer(hex2bin('20020000'), 4, $found, $requiredBytes));
        $this->assertSame(hex2bin('20020000'), $found);
    }

    /**
     * Message format:
     *
     *   <fixed header><protocol name><protocol version><flags><keep alive><client id><will topic><will message><username><password>
     *
     * @return array[]
     * @throws \Exception
     */
    public function buildConnectMessage_testDataProvider(): array
    {
        return [
            // Default parameters
            [new ConnectionSettings(), false, hex2bin('101700044d5154540400000a000b') . self::CLIENT_ID],

            // Clean Session
            [new ConnectionSettings(), true, hex2bin('101700044d5154540402000a000b') . self::CLIENT_ID],

            // Username, Password and Clean Session
            [
                (new ConnectionSettings())
                    ->setUsername('foo')
                    ->setPassword('bar'),
                true,
                hex2bin('102100044d51545404c2000a000b') . self::CLIENT_ID . hex2bin('0003') . 'foo' . hex2bin('0003') . 'bar',
            ],

            // Last Will Topic, Last Will Message and Clean Session
            [
                (new ConnectionSettings())
                    ->setLastWillTopic('test/foo')
                    ->setLastWillMessage('bar')
                    ->setLastWillQualityOfService(1),
                true,
                hex2bin('102600044d515454040e000a000b') . self::CLIENT_ID . hex2bin('0008') . 'test/foo' . hex2bin('0003') . 'bar',
            ],

            // Last Will Topic, Last Will Message, Retain Last Will, Username, Password and Clean Session
            [
                (new ConnectionSettings())
                    ->setLastWillTopic('test/foo')
                    ->setLastWillMessage('bar')
                    ->setLastWillQualityOfService(2)
                    ->setRetainLastWill(true)
                    ->setUsername('blub')
                    ->setPassword('blubber'),
                true,
                hex2bin('103500044d51545404f6000a000b') . self::CLIENT_ID . hex2bin('0008') . 'test/foo' . hex2bin('0003') . 'bar'
                    . hex2bin('0004') . 'blub' . hex2bin('0007') . 'blubber',
            ],
        ];
    }

    /**
     * @dataProvider buildConnectMessage_testDataProvider
     */
    public function test_buildConnectMessage_builds_correct_message(
        ConnectionSettings $connectionSettings,
        bool $useCleanSession,
        string $expectedResult
    ): void
    {
        $result = $this->messageProcessor->buildConnectMessage($connectionSettings, $useCleanSession);

        $this->assertEquals($expectedResult, $result);
    }

    /**
     * Message format:
     *
     *   <fixed header><message id><topic><QoS>
     *
     * @return array[]
     * @throws \Exception
     */
    public function buildSubscribeMessage_testDataProvider(): array
    {
        $longTopic = str_repeat('a', 130);

        return [
            // Simple QoS 0 subscription
            [42, [new SubscriptionRecord('test/foo', 0)], hex2bin('82'.'0d00'.'2a00'.'08') . 'test/foo' . hex2bin('00')],

            // Wildcard QoS 2 subscription with high message id
            [43764, [new SubscriptionRecord('test/foo/bar/baz/#', 2)], hex2bin('82'.'17aa'.'f400'.'12') . 'test/foo/bar/baz/#' . hex2bin('02')],

            // Long QoS 1 subscription with high message id
            [62304, [new SubscriptionRecord($longTopic, 1)], hex2bin('82'.'8701'.'f360'.'0082') . $longTopic . hex2bin('01')],
        ];
    }

    /**
     * @dataProvider buildSubscribeMessage_testDataProvider
     *
     * @param Subscription[] $subscriptions
     */
    public function test_buildSubscribeMessage_builds_correct_message(
        int $messageId,
        array $subscriptions,
        string $expectedResult
    ): void
    {
        $result = $this->messageProcessor->buildSubscribeMessage($messageId, $subscriptions);

        $this->assertEquals($expectedResult, $result);
    }

    /**
     * Message format:
     *
     *   <fixed header><message id><topic>
     *
     * @return array[]
     * @throws \Exception
     */
    public function buildUnsubscribeMessage_testDataProvider(): array
    {
        $longTopic = str_repeat('a', 130);

        return [
            // Simple unsubscribe without duplicate
            [42, ['test/foo'], false, hex2bin('a2'.'0c00'.'2a00'.'08') . 'test/foo'],

            // Wildcard unsubscribe with high message id as duplicate
            [43764, ['test/foo/bar/baz/#'], true, hex2bin('a2'.'16aa'.'f400'.'12') . 'test/foo/bar/baz/#'],

            // Long unsubscribe with high message id as duplicate
            [62304, [$longTopic], true, hex2bin('a2'.'8601'.'f360'.'0082') . $longTopic],
        ];
    }

    /**
     * @dataProvider buildUnsubscribeMessage_testDataProvider
     *
     * @param string[] $topics
     */
    public function test_buildUnsubscribeMessage_builds_correct_message(
        int $messageId,
        array $topics,
        bool $isDuplicate,
        string $expectedResult
    ): void
    {
        $result = $this->messageProcessor->buildUnsubscribeMessage($messageId, $topics, $isDuplicate);

        $this->assertEquals($expectedResult, $result);
    }

    /**
     * Message format:
     *
     *   <fixed header><topic><message id><payload>
     *
     * @return array[]
     * @throws \Exception
     */
    public function buildPublishMessage_testDataProvider(): array
    {
        $longMessage = random_bytes(424242);

        return [
            // Simple QoS 0 publish (a supplied packet identifier must be omitted)
            ['test/foo', 'hello world', 0, false, 42, false, hex2bin('30'.'15'.'0008') . 'test/foo' . 'hello world'],

            // Retained duplicate QoS 2 publish with long data and high message id
            ['test/foo', $longMessage, 2, true, 4242, true, hex2bin('3d'.'bef219'.'0008') . 'test/foo' . hex2bin('1092') . $longMessage],
        ];
    }

    /**
     * @dataProvider buildPublishMessage_testDataProvider
     */
    public function test_buildPublishMessage_builds_correct_message(
        string $topic,
        string $message,
        int $qualityOfService,
        bool $retain,
        int $messageId,
        bool $isDuplicate,
        string $expectedResult
    ): void
    {
        $result = $this->messageProcessor->buildPublishMessage(
            $topic,
            $message,
            $qualityOfService,
            $retain,
            $messageId,
            $isDuplicate
        );

        $this->assertEquals($expectedResult, $result);
    }

    /**
     * Message format:
     *
     *   <fixed header><message id>
     *
     * @return array[]
     * @throws \Exception
     */
    public function buildPublishAcknowledgementMessage_testDataProvider(): array
    {
        return [
            // Simple acknowledgement using small message id
            [42, hex2bin('40'.'02'.'002a')],

            // Simple acknowledgement using large message id
            [4242, hex2bin('40'.'02'.'1092')],
        ];
    }

    /**
     * @dataProvider buildPublishAcknowledgementMessage_testDataProvider
     */
    public function test_buildPublishAcknowledgementMessage_builds_correct_message(int $messageId, string $expectedResult): void
    {
        $result = $this->messageProcessor->buildPublishAcknowledgementMessage($messageId);

        $this->assertEquals($expectedResult, $result);
    }

    /**
     * Message format:
     *
     *   <fixed header><message id>
     *
     * @return array[]
     * @throws \Exception
     */
    public function buildPublishReceivedMessage_testDataProvider(): array
    {
        return [
            // Simple acknowledgement using small message id
            [42, hex2bin('50'.'02'.'002a')],

            // Simple acknowledgement using large message id
            [4242, hex2bin('50'.'02'.'1092')],
        ];
    }

    /**
     * @dataProvider buildPublishReceivedMessage_testDataProvider
     */
    public function test_buildPublishReceivedMessage_builds_correct_message(int $messageId, string $expectedResult): void
    {
        $result = $this->messageProcessor->buildPublishReceivedMessage($messageId);

        $this->assertEquals($expectedResult, $result);
    }

    /**
     * Message format:
     *
     *   <fixed header><message id>
     *
     * @return array[]
     * @throws \Exception
     */
    public function buildPublishCompleteMessage_testDataProvider(): array
    {
        return [
            // Simple acknowledgement using small message id
            [42, hex2bin('70'.'02'.'002a')],

            // Simple acknowledgement using large message id
            [4242, hex2bin('70'.'02'.'1092')],
        ];
    }

    /**
     * @dataProvider buildPublishCompleteMessage_testDataProvider
     */
    public function test_buildPublishCompleteMessage_builds_correct_message(int $messageId, string $expectedResult): void
    {
        $result = $this->messageProcessor->buildPublishCompleteMessage($messageId);

        $this->assertEquals($expectedResult, $result);
    }

    public function test_buildPingMessage_builds_correct_message(): void
    {
        $this->assertEquals(hex2bin('c000'), $this->messageProcessor->buildPingRequestMessage());
    }

    public function test_buildDisconnectMessage_builds_correct_message(): void
    {
        $this->assertEquals(hex2bin('e000'), $this->messageProcessor->buildDisconnectMessage());
    }

    public function testSessionPresentFlag(): void
    {
        $this->assertFalse($this->messageProcessor->getSessionPresentFlag(hex2bin('20020000')));
        $this->assertTrue($this->messageProcessor->getSessionPresentFlag(hex2bin('20020100')));
    }

    public function test_parseAndValidateMessage_acceptsMqtt311SubscribeAcknowledgementQosValues(): void
    {
        $message = $this->messageProcessor->parseAndValidateMessage(
            chr(0x90) . chr(6) . chr(0x00) . chr(0x2a) . chr(0x00) . chr(0x01) . chr(0x02) . chr(0x80)
        );

        $this->assertSame(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT, $message->getType());
        $this->assertSame(42, $message->getMessageId());
        $this->assertSame([0, 1, 2, 128], $message->getAcknowledgedQualityOfServices());
    }

    public function test_parseAndValidateMessage_rejectsTruncatedMqtt311SubscribeAcknowledgement(): void
    {
        $this->expectException(InvalidMessageException::class);
        $this->expectExceptionMessage('Received invalid subscribe acknowledgement from the broker.');

        $this->messageProcessor->parseAndValidateMessage(chr(0x90) . chr(2) . chr(0x00) . chr(0x2a));
    }

    public function test_parseAndValidateMessage_rejectsInvalidMqtt311SubscribeAcknowledgementQosValue(): void
    {
        $this->expectException(InvalidMessageException::class);
        $this->expectExceptionMessage('Received subscribe acknowledgement with invalid QoS values from the broker.');

        $this->messageProcessor->parseAndValidateMessage(chr(0x90) . chr(3) . chr(0x00) . chr(0x2a) . chr(0x03));
    }

    public function test_buildSubscribeMessage_reservesFlagsOnRetransmission(): void
    {
        $subscriptions = [new SubscriptionRecord('test/foo', 1)];

        $retry = $this->messageProcessor->buildSubscribeMessage(42, $subscriptions, true);

        $this->assertSame(0x82, ord($retry[0]));
    }

    public function test_buildUnsubscribeMessage_reservesFlagsOnRetransmission(): void
    {
        $retry = $this->messageProcessor->buildUnsubscribeMessage(42, ['test/foo'], true);

        $this->assertSame(0xa2, ord($retry[0]));
    }

    public function test_buildPublishReleaseMessage_reservesFlagsOnRetransmission(): void
    {
        $retry = $this->messageProcessor->buildPublishReleaseMessage(42, true);

        $this->assertSame('6202002a', bin2hex($retry));
    }
}
