<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Exceptions\ClientNotConnectedToBrokerException;
use PhpMqtt\Client\Exceptions\ConfigurationInvalidException;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Logger;
use PhpMqtt\Client\MessageProcessors\Mqtt311MessageProcessor;
use PhpMqtt\Client\MessageProcessors\Mqtt31MessageProcessor;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\Persistence\SubscriptionRecord;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Fakes\FakeTransport;

/**
 * Tests MQTT 3 CONNECT, string, filter, topic and binary payload validation.
 *
 * @package Tests\Unit
 */
class Mqtt3ValidationTest extends TestCase
{
    /**
     * @return array<string, array{Mqtt3ProtocolVersion}>
     */
    public function protocolProvider(): array
    {
        return [
            'MQTT 3.1' => [Mqtt3ProtocolVersion::MQTT_3_1],
            'MQTT 3.1.1' => [Mqtt3ProtocolVersion::MQTT_3_1_1],
        ];
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testConnectRejectsPasswordWithoutUsernameBeforeAnyWireWrite(Mqtt3ProtocolVersion $protocol): void
    {
        $client = $this->createClient($protocol);
        $client->prepareConnack();

        try {
            $client->connect((new ConnectionSettings())->setPassword('secret'), false);
            $this->fail('Expected a password without a user name to be rejected.');
        } catch (ConfigurationInvalidException $exception) {
            $this->assertStringContainsString('MQTT-3.1.2-22', $exception->getMessage());
        }

        $this->assertFalse($client->isConnected());
        $this->assertSame([], $client->testTransport->written);
        $this->assertSame([], $client->testTransport->connectAttempts);
    }

    /**
     * @return array<string, array{Mqtt3ProtocolVersion, string, bool}>
     */
    public function invalidClientIdProvider(): array
    {
        return [
            'MQTT 3.1 empty' => [Mqtt3ProtocolVersion::MQTT_3_1, '', false],
            'MQTT 3.1 empty clean session' => [Mqtt3ProtocolVersion::MQTT_3_1, '', true],
            'MQTT 3.1 24 characters' => [Mqtt3ProtocolVersion::MQTT_3_1, str_repeat('a', 24), true],
            'MQTT 3.1 24 multibyte characters' => [Mqtt3ProtocolVersion::MQTT_3_1, str_repeat('é', 24), true],
            'MQTT 3.1 NUL' => [Mqtt3ProtocolVersion::MQTT_3_1, "cli\0ent", true],
            'MQTT 3.1 invalid UTF-8' => [Mqtt3ProtocolVersion::MQTT_3_1, "cli\xFFent", true],
            'MQTT 3.1 surrogate' => [Mqtt3ProtocolVersion::MQTT_3_1, "cli\xED\xA0\x80ent", true],
            'MQTT 3.1.1 empty clean session false' => [Mqtt3ProtocolVersion::MQTT_3_1_1, '', false],
            'MQTT 3.1.1 NUL' => [Mqtt3ProtocolVersion::MQTT_3_1_1, "cli\0ent", true],
            'MQTT 3.1.1 invalid UTF-8' => [Mqtt3ProtocolVersion::MQTT_3_1_1, "cli\xFFent", true],
            'MQTT 3.1.1 overlong UTF-8' => [Mqtt3ProtocolVersion::MQTT_3_1_1, "cli\xC0\xAFent", true],
            'MQTT 3.1.1 longer than 65535 bytes' => [Mqtt3ProtocolVersion::MQTT_3_1_1, str_repeat('a', 65_536), true],
        ];
    }

    /**
     * @dataProvider invalidClientIdProvider
     */
    public function testConnectRejectsInvalidClientIdBeforeAnyWireWrite(
        Mqtt3ProtocolVersion $protocol,
        string $clientId,
        bool $useCleanSession
    ): void {
        $client = $this->createClient($protocol, $clientId);
        $client->prepareConnack();

        try {
            $client->connect(null, $useCleanSession);
            $this->fail('Expected the invalid client identifier to be rejected.');
        } catch (ConfigurationInvalidException) {
            // Expected.
        }

        $this->assertFalse($client->isConnected());
        $this->assertSame([], $client->testTransport->written);
        $this->assertSame([], $client->testTransport->connectAttempts);
    }

    public function testMqtt31Accepts23CharacterClientIdBoundary(): void
    {
        $client = $this->createClient(Mqtt3ProtocolVersion::MQTT_3_1, str_repeat('a', 23));
        $client->prepareConnack();

        $client->connect();

        $this->assertTrue($client->isConnected());
        $this->assertCount(1, $client->testTransport->written);
        $this->assertStringContainsString(str_repeat('a', 23), $client->testTransport->written[0]);
    }

    public function testMqtt31Accepts23MultibyteCharacterClientIdBoundary(): void
    {
        $clientId = str_repeat('é', 23);
        $client   = $this->createClient(Mqtt3ProtocolVersion::MQTT_3_1, $clientId);
        $client->prepareConnack();

        $client->connect();

        $this->assertTrue($client->isConnected());
        $this->assertCount(1, $client->testTransport->written);
        $this->assertStringContainsString($clientId, $client->testTransport->written[0]);
    }

    public function testMqtt311AllowsZeroLengthClientIdWithCleanSessionOnly(): void
    {
        $processor = new Mqtt311MessageProcessor('', new Logger('test.local', 1883, 'test-client'));

        $packet = $processor->buildConnectMessage(new ConnectionSettings(), true);

        $this->assertSame('100c00044d5154540402000a0000', bin2hex($packet));

        $this->expectException(ConfigurationInvalidException::class);
        $this->expectExceptionMessage('MQTT-3.1.3-7');

        $processor->buildConnectMessage(new ConnectionSettings(), false);
    }

    public function testMqtt311ClientAcceptsZeroLengthClientIdWithCleanSession(): void
    {
        $client = $this->createClient(Mqtt3ProtocolVersion::MQTT_3_1_1, '');
        $client->prepareConnack();

        $client->connect(null, true);

        $this->assertTrue($client->isConnected());
        $this->assertSame(hex2bin('100c00044d5154540402000a0000'), $client->testTransport->written[0]);
    }

    public function testProcessorBuildConnectMessageEnforcesStringLimitsAndValidatesNonConnectFields(): void
    {
        $processor311 = new Mqtt311MessageProcessor('test-client', new Logger('test.local', 1883, 'test-client'));

        $this->assertStringStartsWith(
            "\x10",
            $processor311->buildConnectMessage(
                (new ConnectionSettings())
                    ->setUsername(str_repeat('u', 65_535))
                    ->setPassword(str_repeat('p', 65_535))
                    ->setLastWillTopic(str_repeat('t', 65_535))
                    ->setLastWillMessage(str_repeat('m', 65_535)),
                true
            )
        );

        $this->expectException(ConfigurationInvalidException::class);

        $processor311->buildConnectMessage(
            (new ConnectionSettings())->setUsername(str_repeat('u', 65_536)),
            true
        );
    }

    public function testMqtt31WillMessageMustBeSevenBitAsciiWhileMqtt311AllowsBinaryWill(): void
    {
        $processor31  = new Mqtt31MessageProcessor('test-client', new Logger('test.local', 1883, 'test-client'));
        $processor311 = new Mqtt311MessageProcessor('test-client', new Logger('test.local', 1883, 'test-client'));

        $asciiSettings = (new ConnectionSettings())
            ->setLastWillTopic('clients/will')
            ->setLastWillMessage('offline');

        $this->assertNotSame('', $processor31->buildConnectMessage($asciiSettings, true));

        foreach (["offline\x80", "offline\xFF", "offline\0", 'offline é'] as $willMessage) {
            try {
                $processor31->buildConnectMessage(
                    (new ConnectionSettings())->setLastWillTopic('clients/will')->setLastWillMessage($willMessage),
                    true
                );
                $this->fail('Expected a non-ASCII MQTT 3.1 will message to be rejected.');
            } catch (ConfigurationInvalidException) {
                // Expected.
            }
        }

        $binaryWill = (new ConnectionSettings())
            ->setLastWillTopic('clients/will')
            ->setLastWillMessage("\0\xFFbinary");

        $packet = $processor311->buildConnectMessage($binaryWill, true);

        $this->assertStringContainsString("\0\xFFbinary", $packet);
    }

    /**
     * @return array<string, array{ConnectionSettings}>
     */
    public function invalidConnectSettingsProvider(): array
    {
        return [
            'user name NUL' => [(new ConnectionSettings())->setUsername("user\0name")],
            'user name invalid UTF-8' => [(new ConnectionSettings())->setUsername("user\xFFname")],
            'user name too long' => [(new ConnectionSettings())->setUsername(str_repeat('u', 65_536))],
            'password too long' => [(new ConnectionSettings())->setUsername('user')->setPassword(str_repeat('p', 65_536))],
            'will topic NUL' => [
                (new ConnectionSettings())->setLastWillTopic("will\0topic")->setLastWillMessage('payload'),
            ],
            'will topic invalid UTF-8' => [
                (new ConnectionSettings())->setLastWillTopic("will\xFFtopic")->setLastWillMessage('payload'),
            ],
            'will topic wildcard' => [
                (new ConnectionSettings())->setLastWillTopic('will/+')->setLastWillMessage('payload'),
            ],
            'will topic too long' => [
                (new ConnectionSettings())->setLastWillTopic(str_repeat('t', 65_536))->setLastWillMessage('payload'),
            ],
            'will message too long' => [
                (new ConnectionSettings())->setLastWillTopic('will/topic')->setLastWillMessage(str_repeat('m', 65_536)),
            ],
        ];
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testConnectRejectsInvalidStringsBeforeAnyWireWrite(Mqtt3ProtocolVersion $protocol): void
    {
        foreach ($this->invalidConnectSettingsProvider() as [$settings]) {
            $client = $this->createClient($protocol);
            $client->prepareConnack();

            try {
                $client->connect($settings, true);
                $this->fail('Expected invalid connection settings to be rejected.');
            } catch (ConfigurationInvalidException) {
                // Expected.
            }

            $this->assertFalse($client->isConnected());
            $this->assertSame([], $client->testTransport->written);
            $this->assertSame([], $client->testTransport->connectAttempts);
        }
    }

    public function testMqtt31ClientRejectsNonAsciiWillMessageBeforeAnyWireWrite(): void
    {
        $client = $this->createClient(Mqtt3ProtocolVersion::MQTT_3_1);
        $client->prepareConnack();

        try {
            $client->connect(
                (new ConnectionSettings())->setLastWillTopic('clients/will')->setLastWillMessage("offline\xFF"),
                true
            );
            $this->fail('Expected a non-ASCII MQTT 3.1 will message to be rejected.');
        } catch (ConfigurationInvalidException $exception) {
            $this->assertStringContainsString('7-bit ASCII', $exception->getMessage());
        }

        $this->assertSame([], $client->testTransport->written);
        $this->assertSame([], $client->testTransport->connectAttempts);
    }

    public function testMqtt31ClientRejectsNonUtf8PasswordBeforeAnyWireWrite(): void
    {
        foreach (["pass\0word", "pass\xFFword", "pass\xC0\xAFword", "pass\xED\xA0\x80word"] as $password) {
            $client = $this->createClient(Mqtt3ProtocolVersion::MQTT_3_1);
            $client->prepareConnack();

            try {
                $client->connect(
                    (new ConnectionSettings())->setUsername('user')->setPassword($password),
                    true
                );
                $this->fail('Expected a non-UTF-8 MQTT 3.1 password to be rejected.');
            } catch (ConfigurationInvalidException) {
                // Expected.
            }

            $this->assertFalse($client->isConnected());
            $this->assertSame([], $client->testTransport->written);
            $this->assertSame([], $client->testTransport->connectAttempts);
        }
    }

    public function testMqtt31ClientAcceptsUtf8Password(): void
    {
        $client = $this->createClient(Mqtt3ProtocolVersion::MQTT_3_1);
        $client->prepareConnack();

        $client->connect(
            (new ConnectionSettings())->setUsername("user\xC3\xA9")->setPassword("p\xC3\xA4ss"),
            true
        );

        $this->assertTrue($client->isConnected());
        $this->assertCount(1, $client->testTransport->written);
        $this->assertStringContainsString("p\xC3\xA4ss", $client->testTransport->written[0]);
    }

    public function testMqtt31ProcessorRejectsNonUtf8PasswordWhileMqtt311KeepsBinaryPasswords(): void
    {
        $processor31 = new Mqtt31MessageProcessor('test-client', new Logger('test.local', 1883, 'test-client'));

        try {
            $processor31->buildConnectMessage(
                (new ConnectionSettings())->setUsername('user')->setPassword("pass\xFFword"),
                true
            );
            $this->fail('Expected a non-UTF-8 MQTT 3.1 password to be rejected.');
        } catch (ConfigurationInvalidException) {
            // Expected.
        }

        $processor311 = new Mqtt311MessageProcessor('test-client', new Logger('test.local', 1883, 'test-client'));
        $packet       = $processor311->buildConnectMessage(
            (new ConnectionSettings())->setUsername('user')->setPassword("\0\xFFpassword"),
            true
        );

        $this->assertStringContainsString("\0\xFFpassword", $packet);
    }

    public function testPartialWillConfigurationIsIgnoredByConnectValidation(): void
    {
        $processors = [
            new Mqtt31MessageProcessor('test-client', new Logger('test.local', 1883, 'test-client')),
            new Mqtt311MessageProcessor('test-client', new Logger('test.local', 1883, 'test-client')),
        ];

        $partialSettings = [
            (new ConnectionSettings())->setLastWillTopic("will/+"),
            (new ConnectionSettings())->setLastWillMessage("offline\0\xFF"),
        ];

        foreach ($processors as $processor) {
            foreach ($partialSettings as $settings) {
                $this->assertNotSame('', $processor->buildConnectMessage($settings, true));
            }
        }
    }

    public function testMqtt311ClientAcceptsBinaryWillMessageAndPassword(): void
    {
        $client = $this->createClient(Mqtt3ProtocolVersion::MQTT_3_1_1);
        $client->prepareConnack();

        $client->connect(
            (new ConnectionSettings())
                ->setUsername("user\xC3\xA9")
                ->setPassword("\0\xFFpassword")
                ->setLastWillTopic("clients/will\xC3\xA9")
                ->setLastWillMessage("\0\xFFwill"),
            true
        );

        $this->assertTrue($client->isConnected());
        $this->assertCount(1, $client->testTransport->written);
        $this->assertStringContainsString("\0\xFFpassword", $client->testTransport->written[0]);
        $this->assertStringContainsString("\0\xFFwill", $client->testTransport->written[0]);
    }

    public function testProcessorsRejectPasswordWithoutUsername(): void
    {
        $processors = [
            new Mqtt31MessageProcessor('test-client', new Logger('test.local', 1883, 'test-client')),
            new Mqtt311MessageProcessor('test-client', new Logger('test.local', 1883, 'test-client')),
        ];
        $rejected   = 0;

        foreach ($processors as $processor) {
            try {
                $processor->buildConnectMessage((new ConnectionSettings())->setPassword('secret'), true);
                $this->fail('Expected a password without a user name to be rejected.');
            } catch (ConfigurationInvalidException $exception) {
                $this->assertStringContainsString('MQTT-3.1.2-22', $exception->getMessage());
                $rejected++;
            }
        }

        $this->assertSame(2, $rejected);
    }

    public function testMqtt31And311RejectInvalidWillTopicAndUsernameThroughProcessors(): void
    {
        $processors = [
            new Mqtt31MessageProcessor('test-client', new Logger('test.local', 1883, 'test-client')),
            new Mqtt311MessageProcessor('test-client', new Logger('test.local', 1883, 'test-client')),
        ];

        $invalidSettings = [
            (new ConnectionSettings())->setUsername("bad\0user"),
            (new ConnectionSettings())->setUsername("bad\xC0\xAFuser"),
            (new ConnectionSettings())->setLastWillTopic("bad\0topic")->setLastWillMessage('x'),
            (new ConnectionSettings())->setLastWillTopic("bad\xED\xA0\x80topic")->setLastWillMessage('x'),
        ];
        $rejected        = 0;

        foreach ($processors as $processor) {
            foreach ($invalidSettings as $settings) {
                try {
                    $processor->buildConnectMessage($settings, true);
                    $this->fail('Expected invalid CONNECT string to be rejected.');
                } catch (ConfigurationInvalidException) {
                    $rejected++;
                }
            }
        }

        $this->assertSame(8, $rejected);
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testProcessorsAcceptBinaryPublishPayloadByteForByte(Mqtt3ProtocolVersion $protocol): void
    {
        $processor = $this->processorFor($protocol);
        $payload   = "\0\xFF\xFEinvalid-utf8\x80\x81\0";

        $message = $processor->parseAndValidateMessage(
            $this->publishPacket('events/binary', $payload)
        );

        $this->assertNotNull($message);
        $this->assertSame(MessageType::PUBLISH, $message->getType());
        $this->assertSame($payload, $message->getContent());
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testProcessorsBuildBinaryPublishPayloadByteForByte(Mqtt3ProtocolVersion $protocol): void
    {
        $processor = $this->processorFor($protocol);
        $payload   = "\0\xFFbinary\0payload";

        $packet = $processor->buildPublishMessage('events/binary', $payload, 0, false);

        $this->assertStringEndsWith($payload, $packet);
        $this->assertSame($payload, substr($packet, 2 + 2 + strlen('events/binary')));
    }

    /**
     * @return array<string, array{string}>
     */
    public function invalidTopicNameProvider(): array
    {
        return [
            'empty' => [''],
            'NUL only' => ["\0"],
            'NUL in topic' => ["topic\0name"],
            'invalid UTF-8 byte' => ["topic\xFFname"],
            'UTF-8 continuation byte' => ["topic\x80name"],
            'truncated UTF-8 sequence' => ["topic\xC3"],
            'overlong UTF-8 sequence' => ["topic\xC0\xAFname"],
            'UTF-8 surrogate' => ["topic\xED\xA0\x80name"],
            'UTF-8 beyond Unicode range' => ["topic\xF4\x90\x80\x80name"],
            'single-level wildcard' => ['topic/+'],
            'single-level wildcard only' => ['+'],
            'multi-level wildcard' => ['topic/#'],
            'multi-level wildcard only' => ['#'],
            'mixed wildcards' => ['topic/+/#'],
            'wildcard characters inside levels' => ['topic/level+/level#'],
            'ASCII length 65536' => [str_repeat('t', 65_536)],
            'multibyte length 65536' => [str_repeat('é', 32_768)],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public function validTopicNameProvider(): array
    {
        return [
            'single character' => ['a'],
            'multiple levels' => ['sensors/temperature'],
            'leading separator' => ['/sensors/temperature'],
            'trailing separator' => ['sensors/temperature/'],
            'adjacent separators' => ['sensors//temperature'],
            'separator only' => ['/'],
            'space' => ['Accounts payable'],
            'multibyte UTF-8' => ["sensors/\xC3\xA9"],
            'BOM preserved' => ["\xEF\xBB\xBFsensors/temperature"],
            'dollar prefix' => ['$SYS/broker/load'],
            'ASCII length 65535' => [str_repeat('t', 65_535)],
            'multibyte length 65535' => [str_repeat('é', 32_767) . 'a'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public function invalidTopicFilterProvider(): array
    {
        return [
            'empty' => [''],
            'NUL only' => ["\0"],
            'NUL in filter' => ["filter\0name"],
            'invalid UTF-8 byte' => ["filter\xFFname"],
            'UTF-8 continuation byte' => ["filter\x80name"],
            'truncated UTF-8 sequence' => ["filter\xC3"],
            'overlong UTF-8 sequence' => ["filter\xC0\xAFname"],
            'UTF-8 surrogate' => ["filter\xED\xA0\x80name"],
            'UTF-8 beyond Unicode range' => ["filter\xF4\x90\x80\x80name"],
            'multi-level wildcard not last' => ['invalid/#/filter'],
            'multi-level wildcard at first level' => ['#/filter'],
            'multi-level wildcard trailing separator' => ['#/'],
            'multi-level wildcard with suffix' => ['filter#'],
            'multi-level wildcard partial level' => ['invalid/#filter'],
            'multi-level wildcard in middle level' => ['a/#/b'],
            'multi-level wildcard followed by single-level' => ['a/#/+'],
            'single-level wildcard embedded in text' => ['invalid+filter'],
            'single-level wildcard prefix text' => ['+filter'],
            'single-level wildcard suffix text' => ['filter+'],
            'single-level wildcard partial middle level' => ['a/+filter/b'],
            'single-level wildcard partial last level' => ['a/filter+'],
            'single-level wildcard doubled' => ['a/++/b'],
            'single-level wildcard with space' => ['a/+ /b'],
            'single-level wildcard partial level before multi-level' => ['a/+filter/#'],
            'ASCII length 65536' => [str_repeat('f', 65_536)],
            'multibyte length 65536' => [str_repeat('é', 32_768)],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public function validTopicFilterProvider(): array
    {
        return [
            'single character' => ['a'],
            'multi-level wildcard only' => ['#'],
            'multi-level wildcard after level' => ['a/#'],
            'multi-level wildcard after nested level' => ['sport/tennis/player1/#'],
            'leading separator multi-level wildcard' => ['/#'],
            'single-level wildcard only' => ['+'],
            'single-level wildcard first level' => ['+/a'],
            'single-level wildcard last level' => ['a/+'],
            'single-level wildcard middle level' => ['sport/+/player1'],
            'multiple single-level wildcards' => ['+/+/+'],
            'single-level and multi-level wildcards' => ['a/+/#'],
            'leading separator single-level wildcard' => ['/+'],
            'trailing separator single-level wildcard' => ['+/'],
            'separator only' => ['/'],
            'adjacent separators' => ['a//b'],
            'double separator only' => ['//'],
            'leading separator' => ['/finance'],
            'trailing separator' => ['finance/'],
            'space and wildcard' => ['Accounts payable/+'],
            'multibyte UTF-8' => ["sensors/\xC3\xA9/+"],
            'BOM preserved' => ["\xEF\xBB\xBFsensors/#"],
            'dollar prefix' => ['$SYS/#'],
            'ASCII length 65535' => [str_repeat('f', 65_535)],
            'multibyte length 65535' => [str_repeat('é', 32_767) . 'a'],
        ];
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public function wildcardFilterGoldenProvider(): array
    {
        return [
            '#' => ['#', '8206002a0001', 'a205002a0001'],
            'a/#' => ['a/#', '8208002a0003', 'a207002a0003'],
            '+' => ['+', '8206002a0001', 'a205002a0001'],
            'a/+/b' => ['a/+/b', '820a002a0005', 'a209002a0005'],
            'a/+/#' => ['a/+/#', '820a002a0005', 'a209002a0005'],
            '+/+' => ['+/+', '8208002a0003', 'a207002a0003'],
        ];
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testProcessorsRejectInvalidPublishTopics(Mqtt3ProtocolVersion $protocol): void
    {
        $processor     = $this->processorFor($protocol);
        $invalidTopics = $this->invalidTopicNameProvider();
        $rejected      = 0;

        foreach ($invalidTopics as [$topic]) {
            try {
                $processor->buildPublishMessage($topic, 'payload', 0, false);
                $this->fail('Expected an invalid publish topic to be rejected.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('topic name', $exception->getMessage());
                $rejected++;
            }
        }

        $this->assertSame(17, $rejected);
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testProcessorsAcceptValidPublishTopicNames(Mqtt3ProtocolVersion $protocol): void
    {
        $processor = $this->processorFor($protocol);

        foreach ($this->validTopicNameProvider() as [$topic]) {
            $packet = $processor->buildPublishMessage($topic, 'payload', 0, false);
            $body   = pack('n', strlen($topic)) . $topic . 'payload';

            $this->assertSame(chr(0x30) . $this->encodeRemainingLength(strlen($body)) . $body, $packet);

            $parsed = $processor->parseAndValidateMessage($this->publishPacket($topic, 'payload'));

            $this->assertNotNull($parsed);
            $this->assertSame(MessageType::PUBLISH, $parsed->getType());
            $this->assertSame($topic, $parsed->getTopic());
            $this->assertSame('payload', $parsed->getContent());
        }
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testProcessorsRejectInvalidInboundPublishTopics(Mqtt3ProtocolVersion $protocol): void
    {
        $processor     = $this->processorFor($protocol);
        $invalidTopics = array_filter(
            $this->invalidTopicNameProvider(),
            static fn (array $case): bool => strlen($case[0]) <= 65_535
        );
        $rejected      = 0;

        foreach ($invalidTopics as [$topic]) {
            try {
                $processor->parseAndValidateMessage($this->publishPacket($topic, 'payload'));
                $this->fail('Expected an invalid PUBLISH topic to be rejected.');
            } catch (ProtocolViolationException) {
                $rejected++;
            }
        }

        $this->assertSame(15, $rejected);
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testProcessorsRejectMalformedInboundPublishTopicLengths(Mqtt3ProtocolVersion $protocol): void
    {
        $processor = $this->processorFor($protocol);
        $packets   = [
            'empty body' => chr(0x30) . chr(0x00),
            'one-byte body' => chr(0x30) . chr(0x01) . chr(0x00),
            'zero-length topic without payload' => chr(0x30) . chr(0x02) . chr(0x00) . chr(0x00),
            'declared topic length exceeds packet' => chr(0x30) . chr(0x04) . chr(0x00) . chr(0x05) . 'ab',
            'declared maximum topic length exceeds packet' => chr(0x30) . chr(0x04) . chr(0xFF) . chr(0xFF) . 'ab',
        ];
        $rejected  = 0;

        foreach ($packets as $label => $packet) {
            try {
                $processor->parseAndValidateMessage($packet);
                $this->fail(sprintf('Expected %s to be rejected.', $label));
            } catch (ProtocolViolationException $exception) {
                $this->assertNotSame('', $exception->getMessage());
                $rejected++;
            }
        }

        $this->assertSame(5, $rejected);
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testProcessorsRejectInvalidTopicFilters(Mqtt3ProtocolVersion $protocol): void
    {
        $processor      = $this->processorFor($protocol);
        $invalidFilters = $this->invalidTopicFilterProvider();
        $rejected       = 0;

        foreach ($invalidFilters as [$filter]) {
            try {
                $processor->buildSubscribeMessage(1, [new SubscriptionRecord($filter, 0)]);
                $this->fail('Expected an invalid SUBSCRIBE topic filter to be rejected.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('topic filter', $exception->getMessage());
                $rejected++;
            }

            try {
                $processor->buildUnsubscribeMessage(1, [$filter]);
                $this->fail('Expected an invalid UNSUBSCRIBE topic filter to be rejected.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('topic filter', $exception->getMessage());
                $rejected++;
            }
        }

        $this->assertSame(52, $rejected);
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testProcessorsAcceptValidTopicFilters(Mqtt3ProtocolVersion $protocol): void
    {
        $processor = $this->processorFor($protocol);

        foreach ($this->validTopicFilterProvider() as [$filter]) {
            $subscribeBody = pack('n', 42) . pack('n', strlen($filter)) . $filter . "\x01";
            $this->assertSame(
                chr(0x82) . $this->encodeRemainingLength(strlen($subscribeBody)) . $subscribeBody,
                $processor->buildSubscribeMessage(42, [new SubscriptionRecord($filter, 1)])
            );

            $unsubscribeBody = pack('n', 42) . pack('n', strlen($filter)) . $filter;
            $this->assertSame(
                chr(0xa2) . $this->encodeRemainingLength(strlen($unsubscribeBody)) . $unsubscribeBody,
                $processor->buildUnsubscribeMessage(42, [$filter])
            );
        }
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testProcessorsEncodeWildcardFiltersAsGoldenWireBytes(Mqtt3ProtocolVersion $protocol): void
    {
        $processor = $this->processorFor($protocol);

        foreach ($this->wildcardFilterGoldenProvider() as [$filter, $expectedSubscribeHex, $expectedUnsubscribeHex]) {
            $this->assertSame(
                hex2bin($expectedSubscribeHex) . $filter . "\x01",
                $processor->buildSubscribeMessage(42, [new SubscriptionRecord($filter, 1)])
            );
            $this->assertSame(
                hex2bin($expectedUnsubscribeHex) . $filter,
                $processor->buildUnsubscribeMessage(42, [$filter])
            );
        }
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testProcessorsRejectEmptySubscribeAndUnsubscribePayloads(Mqtt3ProtocolVersion $protocol): void
    {
        $processor = $this->processorFor($protocol);
        $rejected  = 0;

        try {
            $processor->buildSubscribeMessage(1, []);
            $this->fail('Expected an empty SUBSCRIBE subscription list to be rejected.');
        } catch (\InvalidArgumentException) {
            $rejected++;
        }

        try {
            $processor->buildUnsubscribeMessage(1, []);
            $this->fail('Expected an empty UNSUBSCRIBE topic list to be rejected.');
        } catch (\InvalidArgumentException) {
            $rejected++;
        }

        $this->assertSame(2, $rejected);
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testProcessorsEncodeBoundaryTopicAndFilterLengthsAsGoldenWireBytes(Mqtt3ProtocolVersion $protocol): void
    {
        $processor = $this->processorFor($protocol);
        $value     = str_repeat('t', 65_535);

        $this->assertSame(
            hex2bin('30828004ffff') . $value . 'p',
            $processor->buildPublishMessage($value, 'p', 0, false)
        );
        $this->assertSame(
            hex2bin('82848004002affff') . $value . "\x01",
            $processor->buildSubscribeMessage(42, [new SubscriptionRecord($value, 1)])
        );
        $this->assertSame(
            hex2bin('a2838004002affff') . $value,
            $processor->buildUnsubscribeMessage(42, [$value])
        );

        $multibyteValue = str_repeat('é', 32_767) . 'a';
        $this->assertSame(
            hex2bin('30828004ffff') . $multibyteValue . 'p',
            $processor->buildPublishMessage($multibyteValue, 'p', 0, false)
        );
        $this->assertSame(
            hex2bin('82848004002affff') . $multibyteValue . "\x01",
            $processor->buildSubscribeMessage(42, [new SubscriptionRecord($multibyteValue, 1)])
        );

        $parsed = $processor->parseAndValidateMessage($this->publishPacket($value, 'payload'));
        $this->assertSame($value, $parsed?->getTopic());
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testProcessorsEncodeUtf8TopicsAndFiltersAsGoldenWireBytes(Mqtt3ProtocolVersion $protocol): void
    {
        $processor = $this->processorFor($protocol);
        $topic     = "sensors/\xC3\xA9";
        $filter    = "sensors/\xC3\xA9/#";

        $this->assertSame(
            hex2bin('300d000a') . $topic . 'x',
            $processor->buildPublishMessage($topic, 'x', 0, false)
        );
        $this->assertSame(
            hex2bin('8211002a000c') . $filter . "\x01",
            $processor->buildSubscribeMessage(42, [new SubscriptionRecord($filter, 1)])
        );
        $this->assertSame(
            hex2bin('a210002a000c') . $filter,
            $processor->buildUnsubscribeMessage(42, [$filter])
        );
        $this->assertSame(
            hex2bin('820e002a0003612f23010003622f2b02'),
            $processor->buildSubscribeMessage(42, [
                new SubscriptionRecord('a/#', 1),
                new SubscriptionRecord('b/+', 2),
            ])
        );
        $this->assertSame(
            hex2bin('a20c002a0003612f230003622f2b'),
            $processor->buildUnsubscribeMessage(42, ['a/#', 'b/+'])
        );
    }

    public function testClientHonorsLegacyMessageProcessorOverrideForAllBufferedMessages(): void
    {
        $client = $this->createClient(Mqtt3ProtocolVersion::MQTT_3_1_1);
        $client->prepareConnack();
        $client->connect();

        $processor = new class('test-client', new Logger('test.local', 1883, 'test-client')) extends Mqtt311MessageProcessor {
            /** @var string[] */
            public array $scannerBuffers = [];

            /** @var string[] */
            public array $scannedMessages = [];

            public function tryFindMessageInBuffer(string $buffer, int $bufferLength, ?string &$message = null, int &$requiredBytes = -1): bool
            {
                $this->scannerBuffers[] = $buffer;
                $result                 = parent::tryFindMessageInBuffer($buffer, $bufferLength, $message, $requiredBytes);

                if ($result && $message !== null) {
                    $this->scannedMessages[] = $message;
                }

                return $result;
            }
        };

        $messageProcessor = new \ReflectionProperty(Mqtt3Client::class, 'messageProcessor');
        $messageProcessor->setAccessible(true);
        $messageProcessor->setValue($client, $processor);

        $firstPacket  = $this->publishPacket('events/a', 'one');
        $secondPacket = $this->publishPacket('events/b', 'two');

        $client->testTransport->reads = [$firstPacket . $secondPacket];

        $client->loopOnce(0.0);

        $this->assertSame([$firstPacket . $secondPacket, $secondPacket, ''], $processor->scannerBuffers);
        $this->assertSame([$firstPacket, $secondPacket], $processor->scannedMessages);
        $this->assertTrue($client->isConnected());
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testClientRejectsInvalidPublishTopicsBeforeAnyWireWrite(Mqtt3ProtocolVersion $protocol): void
    {
        $client     = $this->connectedClient($protocol);
        $sentBefore = $client->getSentBytes();

        foreach ($this->invalidTopicNameProvider() as [$topic]) {
            foreach ([QualityOfService::AT_MOST_ONCE, QualityOfService::AT_LEAST_ONCE, QualityOfService::EXACTLY_ONCE] as $qualityOfService) {
                try {
                    $client->publish($topic, 'payload', $qualityOfService, true);
                    $this->fail('Expected an invalid publish topic to be rejected.');
                } catch (\InvalidArgumentException $exception) {
                    $this->assertStringContainsString('topic name', $exception->getMessage());
                }
            }
        }

        $this->assertSame([], $client->testTransport->written);
        $this->assertSame($sentBefore, $client->getSentBytes());
        $this->assertSame(0, $client->testRepository->countPendingOutgoing());
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testClientRejectsInvalidSubscribeAndUnsubscribeFiltersBeforeAnyWireWrite(Mqtt3ProtocolVersion $protocol): void
    {
        $client     = $this->connectedClient($protocol);
        $sentBefore = $client->getSentBytes();
        $delivered  = [];
        $callback   = static function (string $topic, string $message) use (&$delivered): void {
            $delivered[] = [$topic, $message];
        };

        foreach ($this->invalidTopicFilterProvider() as [$filter]) {
            foreach (['subscribe', 'unsubscribe'] as $method) {
                try {
                    if ($method === 'subscribe') {
                        $client->subscribe($filter, $callback, QualityOfService::AT_LEAST_ONCE);
                    } else {
                        $client->unsubscribe($filter);
                    }
                    $this->fail('Expected an invalid topic filter to be rejected.');
                } catch (\InvalidArgumentException $exception) {
                    $this->assertStringContainsString('topic filter', $exception->getMessage());
                }
            }
        }

        $this->assertSame([], $client->testTransport->written);
        $this->assertSame($sentBefore, $client->getSentBytes());
        $this->assertSame([], $delivered);
        $this->assertSame(0, $client->testRepository->countPendingOutgoing());
        $this->assertSame(0, $client->testRepository->countSubscriptions());
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testClientAcceptsValidPublishTopicsAndWritesExactWireBytes(Mqtt3ProtocolVersion $protocol): void
    {
        foreach ($this->validTopicNameProvider() as $label => [$topic]) {
            $client = $this->connectedClient($protocol);
            $client->publish($topic, 'x', QualityOfService::AT_MOST_ONCE, false);

            $body     = pack('n', strlen($topic)) . $topic . 'x';
            $expected = chr(0x30) . $this->encodeRemainingLength(strlen($body)) . $body;

            $this->assertSame([$expected], $client->testTransport->written, $label);
        }
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testClientAcceptsValidTopicFiltersAndWritesExactWireBytes(Mqtt3ProtocolVersion $protocol): void
    {
        foreach ($this->validTopicFilterProvider() as $label => [$filter]) {
            $subscriber = $this->connectedClient($protocol);
            $subscriber->subscribe($filter, null, QualityOfService::AT_LEAST_ONCE);

            $subscribeBody = pack('n', 1) . pack('n', strlen($filter)) . $filter . "\x01";
            $expected      = chr(0x82) . $this->encodeRemainingLength(strlen($subscribeBody)) . $subscribeBody;

            $this->assertSame([$expected], $subscriber->testTransport->written, $label);

            $unsubscriber = $this->connectedClient($protocol);
            $unsubscriber->unsubscribe($filter);

            $unsubscribeBody = pack('n', 1) . pack('n', strlen($filter)) . $filter;
            $expected        = chr(0xa2) . $this->encodeRemainingLength(strlen($unsubscribeBody)) . $unsubscribeBody;

            $this->assertSame([$expected], $unsubscriber->testTransport->written, $label);
        }
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testClientEncodesTopicsAndFiltersAsGoldenWireBytes(Mqtt3ProtocolVersion $protocol): void
    {
        $topic  = "sensors/\xC3\xA9";
        $filter = "sensors/\xC3\xA9/#";

        $publisher = $this->connectedClient($protocol);
        $publisher->publish($topic, 'x');
        $this->assertSame(hex2bin('300d000a') . $topic . 'x', $publisher->testTransport->written[0]);

        $subscriber = $this->connectedClient($protocol);
        $subscriber->subscribe($filter, null, QualityOfService::AT_LEAST_ONCE);
        $this->assertSame(hex2bin('82110001000c') . $filter . "\x01", $subscriber->testTransport->written[0]);

        $unsubscriber = $this->connectedClient($protocol);
        $unsubscriber->unsubscribe($filter);
        $this->assertSame(hex2bin('a2100001000c') . $filter, $unsubscriber->testTransport->written[0]);
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testClientEncodesBoundaryTopicAndFilterLengthsAsGoldenWireBytes(Mqtt3ProtocolVersion $protocol): void
    {
        $value = str_repeat('t', 65_535);

        $publisher = $this->connectedClient($protocol);
        $publisher->publish($value, 'p');
        $this->assertSame(hex2bin('30828004ffff') . $value . 'p', $publisher->testTransport->written[0]);

        $subscriber = $this->connectedClient($protocol);
        $subscriber->subscribe($value, null, QualityOfService::AT_LEAST_ONCE);
        $this->assertSame(hex2bin('828480040001ffff') . $value . "\x01", $subscriber->testTransport->written[0]);

        $unsubscriber = $this->connectedClient($protocol);
        $unsubscriber->unsubscribe($value);
        $this->assertSame(hex2bin('a28380040001ffff') . $value, $unsubscriber->testTransport->written[0]);

        $multibytePublisher = $this->connectedClient($protocol);
        $multibyteValue     = str_repeat('é', 32_767) . 'a';
        $multibytePublisher->publish($multibyteValue, 'p');
        $this->assertSame(hex2bin('30828004ffff') . $multibyteValue . 'p', $multibytePublisher->testTransport->written[0]);

        $multibyteSubscriber = $this->connectedClient($protocol);
        $multibyteSubscriber->subscribe($multibyteValue, null, QualityOfService::AT_LEAST_ONCE);
        $this->assertSame(hex2bin('828480040001ffff') . $multibyteValue . "\x01", $multibyteSubscriber->testTransport->written[0]);
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testClientAcceptsBoundaryLengthInboundPublishTopic(Mqtt3ProtocolVersion $protocol): void
    {
        $client = $this->connectedClient($protocol);
        $topic  = str_repeat('t', 65_535);
        $client->testTransport->reads = [$this->publishPacket($topic, 'x')];

        $client->loopOnce(0.0);

        $this->assertTrue($client->isConnected());
        $this->assertSame([], $client->testTransport->written);
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testClientAcceptsBinaryPayloadRoundTripAndValidTopicBoundary(Mqtt3ProtocolVersion $protocol): void
    {
        $client   = $this->connectedClient($protocol);
        $payload  = "\0\xFFbinary\0payload";
        $received = [];

        $client->subscribe('events/binary', static function (string $topic, string $message) use (&$received): void {
            $received[] = [$topic, $message];
        });
        $client->testTransport->written = [];

        $client->publish('events/out', $payload);
        $this->assertCount(1, $client->testTransport->written);
        $this->assertSame(
            "\x30" . chr(2 + strlen('events/out') + strlen($payload)) . "\x00\x0a" . 'events/out' . $payload,
            $client->testTransport->written[0]
        );

        // Feed the SUBACK for the subscription followed by a binary QoS 0 PUBLISH.
        $client->testTransport->reads = [
            "\x90\x03\x00\x01\x00" . $this->publishPacket('events/binary', $payload),
        ];

        $client->loopOnce(0.0);

        $this->assertSame([['events/binary', $payload]], $received);
        $this->assertTrue($client->isConnected());

        $boundaryTopic = str_repeat('a', 65_535);
        $client->publish($boundaryTopic, 'payload');
        $this->assertCount(2, $client->testTransport->written);
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testClientClosesTransportOnInboundProtocolViolation(Mqtt3ProtocolVersion $protocol): void
    {
        $packets = [];

        foreach ($this->invalidTopicNameProvider() as $label => [$topic]) {
            if (strlen($topic) <= 65_535) {
                $packets['invalid topic: ' . $label] = $this->publishPacket($topic, 'payload');
            }
        }

        $packets['empty body']                        = chr(0x30) . chr(0x00);
        $packets['one-byte body']                     = chr(0x30) . chr(0x01) . chr(0x00);
        $packets['zero-length topic without payload'] = chr(0x30) . chr(0x02) . chr(0x00) . chr(0x00);
        $packets['declared topic length exceeds packet']         = chr(0x30) . chr(0x04) . chr(0x00) . chr(0x05) . 'ab';
        $packets['declared maximum topic length exceeds packet'] = chr(0x30) . chr(0x04) . chr(0xFF) . chr(0xFF) . 'ab';

        foreach ($packets as $label => $packet) {
            $client     = $this->connectedClient($protocol);
            $sentBefore = $client->getSentBytes();
            $client->testTransport->written = [];
            $client->testTransport->reads   = [$packet];

            try {
                $client->loopOnce(0.0);
                $this->fail(sprintf('Expected a protocol violation for [%s].', $label));
            } catch (ProtocolViolationException $exception) {
                $this->assertNotSame('', $exception->getMessage(), $label);
            }

            $this->assertFalse($client->isConnected(), $label);
            $this->assertFalse($client->testTransport->isConnected(), $label);
            $this->assertSame([], $client->testTransport->written, $label);
            $this->assertSame($sentBefore, $client->getSentBytes(), $label);

            try {
                $client->publish('events/after', 'payload');
                $this->fail('Expected the client to require an explicit reconnect.');
            } catch (ClientNotConnectedToBrokerException) {
                // Expected.
            }
        }
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testClientClosesTransportOnMalformedPacket(Mqtt3ProtocolVersion $protocol): void
    {
        $packets = [
            'PUBLISH QoS 3' => "\x36\x02\x00\x01",
            'PUBLISH DUP at QoS 0' => "\x38\x02\x00\x01",
            'PUBLISH QoS 1 missing packet identifier' => "\x32\x03\x00\x01a",
            'PUBLISH QoS 2 zero packet identifier' => "\x34\x05\x00\x01a\x00\x00",
            'PUBACK zero packet identifier' => "\x40\x02\x00\x00",
            'PUBREC zero packet identifier' => "\x50\x02\x00\x00",
            'PUBREL zero packet identifier' => "\x62\x02\x00\x00",
            'PUBCOMP zero packet identifier' => "\x70\x02\x00\x00",
            'SUBACK truncated' => "\x90\x02\x00\x01",
            'SUBACK zero packet identifier' => "\x90\x03\x00\x00\x00",
            'UNSUBACK zero packet identifier' => "\xb0\x02\x00\x00",
            'PINGRESP with payload' => "\xd0\x01\x00",
            'malformed remaining length' => "\x30\x80\x80\x80\x80\x01",
            'unexpected PINGREQ' => "\xc0\x00",
            'unexpected DISCONNECT' => "\xe0\x00",
        ];

        if ($protocol === Mqtt3ProtocolVersion::MQTT_3_1_1) {
            $packets['PUBACK invalid flags'] = "\x41\x02\x00\x01";
            $packets['PUBREL invalid flags'] = "\x63\x02\x00\x01";
        }

        foreach ($packets as $label => $packet) {
            $client     = $this->connectedClient($protocol);
            $sentBefore = $client->getSentBytes();
            $client->testTransport->written = [];
            $client->testTransport->reads   = [$packet];

            try {
                $client->loopOnce(0.0);
                $this->fail(sprintf('Expected a protocol violation for [%s].', $label));
            } catch (ProtocolViolationException|InvalidMessageException $exception) {
                $this->assertNotSame('', $exception->getMessage(), $label);
            }

            $this->assertFalse($client->isConnected(), $label);
            $this->assertFalse($client->testTransport->isConnected(), $label);
            $this->assertSame([], $client->testTransport->written, $label);
            $this->assertSame($sentBefore, $client->getSentBytes(), $label);

            try {
                $client->publish('events/after', 'payload');
                $this->fail('Expected the client to require an explicit reconnect.');
            } catch (ClientNotConnectedToBrokerException) {
                // Expected.
            }
        }
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testClientClosesTransportOnMalformedConnack(Mqtt3ProtocolVersion $protocol): void
    {
        $packets = [
            'wrong remaining length' => "\x20\x03\x00\x00\x00",
            'malformed remaining length' => "\x20\x80\x80\x80\x80\x01",
            'oversized remaining length' => "\x20\xff\xff\xff\x7f\x00",
            'truncated connack body' => "\x20\x02",
            'reserved return code' => "\x20\x02\x00\x06",
        ];

        if ($protocol === Mqtt3ProtocolVersion::MQTT_3_1_1) {
            $packets['fixed header flags']     = "\x21\x02\x00\x00";
            $packets['reserved acknowledge flags'] = "\x20\x02\x02\x00";
            $packets['session present on failure'] = "\x20\x02\x01\x01";
        }

        foreach ($packets as $label => $packet) {
            $client = $this->createClient($protocol);
            $client->testTransport->reads = [substr($packet, 0, 1), substr($packet, 1)];

            try {
                $client->connect(null, false);
                $this->fail(sprintf('Expected a malformed CONNACK violation for [%s].', $label));
            } catch (ProtocolViolationException|InvalidMessageException $exception) {
                $this->assertNotSame('', $exception->getMessage(), $label);
            }

            $this->assertFalse($client->isConnected(), $label);
            $this->assertFalse($client->testTransport->isConnected(), $label);
            $this->assertCount(1, $client->testTransport->written, $label);

            foreach ($client->testTransport->readLimits as $readLimit) {
                $this->assertLessThanOrEqual(2, $readLimit, $label);
            }

            try {
                $client->publish('events/after', 'payload');
                $this->fail('Expected the client to require an explicit reconnect.');
            } catch (ClientNotConnectedToBrokerException) {
                // Expected.
            }
        }
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testClientAcceptsFragmentedConnack(Mqtt3ProtocolVersion $protocol): void
    {
        $client = $this->createClient($protocol);
        $client->testTransport->reads = ["\x20", "\x02", "\x00\x00"];

        $client->connect(null, false);

        $this->assertTrue($client->isConnected());

        foreach ($client->testTransport->readLimits as $readLimit) {
            $this->assertLessThanOrEqual(2, $readLimit);
        }
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testClientRespectsShorterSocketTimeoutDuringConnackRead(Mqtt3ProtocolVersion $protocol): void
    {
        $clock     = new FakeClock(1000.0);
        $transport = new FakeTransport();
        $client    = new Mqtt3Client(
            endpoint: Endpoint::createTcp('localhost', 1883),
            clientId: 'test-client',
            protocol: $protocol,
            repository: new MemoryRepository(),
            transport: $transport,
            clock: $clock,
        );

        $transport->reads = ["\x20", "\x02\x00\x00"];
        $client->connect((new ConnectionSettings())->setConnectTimeout(60)->setSocketTimeout(2), false);

        $this->assertTrue($client->isConnected());
        $this->assertNotEmpty($transport->readTimeouts);

        foreach ($transport->readTimeouts as $timeout) {
            $this->assertNotNull($timeout);
            $this->assertGreaterThan(0.0, $timeout);
            $this->assertLessThanOrEqual(2.0, $timeout);
        }
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testClientSurfacesDeferredPartialConnackReadFailure(Mqtt3ProtocolVersion $protocol): void
    {
        $clock     = new FakeClock(1000.0);
        $transport = new class extends FakeTransport {
            private int $readCount = 0;

            public function read(int $limit = 8192, bool $withoutBlocking = false, ?float $timeout = null): string
            {
                $this->readCount++;

                if ($this->readCount === 4) {
                    throw new DataTransferException(
                        DataTransferException::EXCEPTION_RX_DATA,
                        'Reading data from the WebSocket timed out.'
                    );
                }

                return parent::read($limit, $withoutBlocking, $timeout);
            }
        };
        $transport->reads = ["\x20", "\x02\x00"];

        $client = new Mqtt3Client(
            endpoint: Endpoint::createTcp('localhost', 1883),
            clientId: 'test-client',
            protocol: $protocol,
            repository: new MemoryRepository(),
            transport: $transport,
            clock: $clock,
        );

        try {
            $client->connect(null, false);
            $this->fail('Expected the partial CONNACK read failure to be surfaced.');
        } catch (ConnectingToBrokerFailedException $exception) {
            $this->assertSame(ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED, $exception->getCode());
        }

        $this->assertFalse($transport->isConnected());
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testClientReportsEmptyReadAfterDeadlineAsBrokerUnavailable(Mqtt3ProtocolVersion $protocol): void
    {
        $clock     = new FakeClock(1000.0);
        $transport = new class ($clock) extends FakeTransport {
            public function __construct(private readonly FakeClock $clock)
            {
            }

            public function read(int $limit = 8192, bool $withoutBlocking = false, ?float $timeout = null): string
            {
                $chunk = parent::read($limit, $withoutBlocking, $timeout);

                if ($chunk === '') {
                    $this->clock->advance(61.0);
                }

                return $chunk;
            }
        };
        $transport->reads = ["\x20", "\x02"];

        $client = new Mqtt3Client(
            endpoint: Endpoint::createTcp('localhost', 1883),
            clientId: 'test-client',
            protocol: $protocol,
            repository: new MemoryRepository(),
            transport: $transport,
            clock: $clock,
        );

        try {
            $client->connect(null, false);
            $this->fail('Expected the empty read after the deadline to be reported as a timeout.');
        } catch (ConnectingToBrokerFailedException $exception) {
            $this->assertSame(
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_BROKER_UNAVAILABLE,
                $exception->getCode()
            );
        }

        $this->assertFalse($transport->isConnected());
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testClientTimesOutWhenConnackStallsAcrossDeadline(Mqtt3ProtocolVersion $protocol): void
    {
        $clock     = new FakeClock(1000.0);
        $transport = new class ($clock) extends FakeTransport {
            private int $readCount = 0;

            public function __construct(private readonly FakeClock $clock)
            {
            }

            public function read(int $limit = 8192, bool $withoutBlocking = false, ?float $timeout = null): string
            {
                $chunk = parent::read($limit, $withoutBlocking, $timeout);
                $this->readCount++;

                if ($this->readCount >= 2) {
                    $this->clock->advance(61.0);
                }

                return $chunk;
            }
        };
        $transport->reads = ["\x20", "\x02"];

        $client = new Mqtt3Client(
            endpoint: Endpoint::createTcp('localhost', 1883),
            clientId: 'test-client',
            protocol: $protocol,
            repository: new MemoryRepository(),
            transport: $transport,
            clock: $clock,
        );

        try {
            $client->connect(null, false);
            $this->fail('Expected the connection handshake to time out.');
        } catch (ConnectingToBrokerFailedException $exception) {
            $this->assertSame(
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_BROKER_UNAVAILABLE,
                $exception->getCode()
            );
        }

        $this->assertFalse($transport->isConnected());
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testClientProcessesTrailingPacketAfterConnack(Mqtt3ProtocolVersion $protocol): void
    {
        $clock     = new FakeClock(1000.0);
        $transport = new FakeTransport();
        $client    = new Mqtt3Client(
            endpoint: Endpoint::createTcp('localhost', 1883),
            clientId: 'test-client',
            protocol: $protocol,
            repository: new MemoryRepository(),
            transport: $transport,
            clock: $clock,
        );

        // CONNACK followed by a QoS 0 PUBLISH on "trailing/test" with payload "hello".
        $transport->reads = ["\x20", "\x02\x00\x00\x30\x14\x00\x0dtrailing/testhello"];

        $client->connect(null, false);

        $received = [];
        $client->registerMessageReceivedEventHandler(function (
            Mqtt3Client $mqtt,
            string $topic,
            string $message,
            int $qualityOfService,
            bool $retained
        ) use (&$received): void {
            $received[] = [$topic, $message];
        });

        $client->loopOnce($clock->now());

        $this->assertSame([['trailing/test', 'hello']], $received);
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testClientClearsStaleReceiveBufferOnConnect(Mqtt3ProtocolVersion $protocol): void
    {
        $transport = new FakeTransport();
        $client    = new class ($protocol, 'test-client', $transport) extends Mqtt3Client {
            public function __construct(Mqtt3ProtocolVersion $protocol, string $clientId, FakeTransport $transport)
            {
                parent::__construct(
                    endpoint: Endpoint::createTcp('localhost', 1883),
                    clientId: $clientId,
                    protocol: $protocol,
                    repository: new MemoryRepository(),
                    transport: $transport,
                    clock: new FakeClock(1000.0),
                );
            }

            public function setStaleBuffer(): void
            {
                $this->getRuntime()->getReceiveBuffer()->replace('stale-packet-data');
            }

            public function getBufferedLength(): int
            {
                return $this->getRuntime()->getReceiveBuffer()->length();
            }
        };

        $transport->reads = ["\x20", "\x02\x00\x00"];
        $client->setStaleBuffer();
        $client->connect(null, false);

        $this->assertTrue($client->isConnected());
        $this->assertSame(0, $client->getBufferedLength());
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testClientPublishWireBytesIncludePacketIdentifierOnlyForQosGreaterThanZero(
        Mqtt3ProtocolVersion $protocol
    ): void {
        $qos0 = $this->connectedClient($protocol);
        $qos0->publish('test/foo', 'hello world', QualityOfService::AT_MOST_ONCE, false);
        $this->assertSame([hex2bin('30150008') . 'test/foo' . 'hello world'], $qos0->testTransport->written);

        $qos1 = $this->connectedClient($protocol);
        $qos1->publish('test/foo', 'hello world', QualityOfService::AT_LEAST_ONCE, false);
        $this->assertSame([hex2bin('32170008') . 'test/foo' . "\x00\x01" . 'hello world'], $qos1->testTransport->written);

        $qos2 = $this->connectedClient($protocol);
        $qos2->publish('test/foo', 'hello world', QualityOfService::EXACTLY_ONCE, false);
        $this->assertSame([hex2bin('34170008') . 'test/foo' . "\x00\x01" . 'hello world'], $qos2->testTransport->written);
    }

    private function createClient(
        Mqtt3ProtocolVersion $protocol,
        string $clientId = 'test-client'
    ): Mqtt3ValidationClient {
        return new Mqtt3ValidationClient($protocol, $clientId);
    }

    private function connectedClient(Mqtt3ProtocolVersion $protocol): Mqtt3ValidationClient
    {
        $client = $this->createClient($protocol);
        $client->prepareConnack();
        $client->connect(null, false);
        $client->testTransport->written = [];

        return $client;
    }

    private function processorFor(Mqtt3ProtocolVersion $protocol): Mqtt31MessageProcessor
    {
        $logger = new Logger('test.local', 1883, 'test-client');

        return match ($protocol) {
            Mqtt3ProtocolVersion::MQTT_3_1 => new Mqtt31MessageProcessor('test-client', $logger),
            Mqtt3ProtocolVersion::MQTT_3_1_1 => new Mqtt311MessageProcessor('test-client', $logger),
        };
    }

    private function publishPacket(string $topic, string $payload, int $qualityOfService = 0, ?int $messageId = null): string
    {
        $body = pack('n', strlen($topic)) . $topic;

        if ($qualityOfService > 0) {
            $body .= pack('n', $messageId ?? 1);
        }

        $body .= $payload;

        $command = 0x30 | ($qualityOfService << 1);

        return chr($command) . $this->encodeRemainingLength(strlen($body)) . $body;
    }

    private function encodeRemainingLength(int $length): string
    {
        $result = '';

        do {
            $digit  = $length % 128;
            $length = intdiv($length, 128);

            if ($length > 0) {
                $digit |= 0x80;
            }

            $result .= chr($digit);
        } while ($length > 0);

        return $result;
    }
}

/**
 * MQTT 3 client double using the real connection handshake over a fake transport.
 */
final class Mqtt3ValidationClient extends Mqtt3Client
{
    public FakeTransport $testTransport;
    public MemoryRepository $testRepository;

    public function __construct(Mqtt3ProtocolVersion $protocol, string $clientId)
    {
        $this->testTransport  = new FakeTransport();
        $this->testRepository = new MemoryRepository();

        parent::__construct(
            Endpoint::createTcp('localhost', 1883),
            $clientId,
            $protocol,
            $this->testRepository,
            transport: $this->testTransport,
            clock: new FakeClock(1000.0)
        );
    }

    public function prepareConnack(bool $sessionPresent = false): void
    {
        $connack = "\x20\x02" . chr($sessionPresent ? 1 : 0) . "\x00";

        $this->testTransport->reads = [substr($connack, 0, 1), substr($connack, 1)];
    }
}
