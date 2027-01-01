<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Exceptions\ClientNotConnectedToBrokerException;
use PhpMqtt\Client\Exceptions\ConfigurationInvalidException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Logger;
use PhpMqtt\Client\MessageProcessors\Mqtt311MessageProcessor;
use PhpMqtt\Client\MessageProcessors\Mqtt31MessageProcessor;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\Persistence\SubscriptionRecord;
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

        $expected = count($processors) * count($invalidSettings);
        $this->assertSame($expected, $rejected);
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
    public function invalidTopicProvider(): array
    {
        return [
            'empty' => [''],
            'NUL' => ["topic\0name"],
            'invalid UTF-8' => ["topic\xFFname"],
            'surrogate' => ["topic\xED\xA0\x80name"],
            'wildcard hash' => ['topic/#'],
            'wildcard plus' => ['topic/+'],
            'too long' => [str_repeat('t', 65_536)],
        ];
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testProcessorsRejectInvalidPublishTopics(Mqtt3ProtocolVersion $protocol): void
    {
        $processor     = $this->processorFor($protocol);
        $invalidTopics = $this->invalidTopicProvider();
        $rejected      = 0;

        foreach ($invalidTopics as [$topic]) {
            try {
                $processor->buildPublishMessage($topic, 'payload', 0, false);
                $this->fail('Expected an invalid publish topic to be rejected.');
            } catch (\InvalidArgumentException) {
                $rejected++;
            }
        }

        $expected = count($invalidTopics);
        $this->assertSame($expected, $rejected);
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testProcessorsRejectInvalidInboundPublishTopics(Mqtt3ProtocolVersion $protocol): void
    {
        $processor    = $this->processorFor($protocol);
        $invalidTopics = ['', "topic\0name", "topic\xFFname", "topic\xED\xA0\x80name", 'topic/#', 'topic/+'];
        $rejected     = 0;

        foreach ($invalidTopics as $topic) {
            try {
                $processor->parseAndValidateMessage($this->publishPacket($topic, 'payload'));
                $this->fail('Expected an invalid PUBLISH topic to be rejected.');
            } catch (ProtocolViolationException) {
                $rejected++;
            }
        }

        $expected = count($invalidTopics);
        $this->assertSame($expected, $rejected);
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testProcessorsRejectInvalidTopicFilters(Mqtt3ProtocolVersion $protocol): void
    {
        $processor = $this->processorFor($protocol);

        $invalidFilters = [
            '',
            "filter\0name",
            "filter\xFFname",
            "filter\xC0\xAFname",
            'invalid/#/filter',
            'invalid+filter',
            str_repeat('f', 65_536),
        ];
        $rejected       = 0;

        foreach ($invalidFilters as $filter) {
            try {
                $processor->buildSubscribeMessage(1, [new SubscriptionRecord($filter, 0)]);
                $this->fail('Expected an invalid SUBSCRIBE topic filter to be rejected.');
            } catch (\InvalidArgumentException) {
                $rejected++;
            }

            try {
                $processor->buildUnsubscribeMessage(1, [$filter]);
                $this->fail('Expected an invalid UNSUBSCRIBE topic filter to be rejected.');
            } catch (\InvalidArgumentException) {
                $rejected++;
            }
        }

        $expected = count($invalidFilters) * 2;
        $this->assertSame($expected, $rejected);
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
    public function testProcessorsAcceptValidTopicAndFilterLengthBoundary(Mqtt3ProtocolVersion $protocol): void
    {
        $processor = $this->processorFor($protocol);
        $value     = str_repeat('a', 65_535);

        $this->assertNotSame('', $processor->buildPublishMessage($value, 'payload', 0, false));
        $this->assertNotSame('', $processor->buildSubscribeMessage(1, [new SubscriptionRecord($value, 0)]));
        $this->assertNotSame('', $processor->buildUnsubscribeMessage(1, [$value]));

        $parsed = $processor->parseAndValidateMessage($this->publishPacket($value, 'payload'));
        $this->assertSame($value, $parsed?->getTopic());
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testClientRejectsInvalidPublishTopicsBeforeAnyWireWrite(Mqtt3ProtocolVersion $protocol): void
    {
        $client = $this->connectedClient($protocol);

        foreach (['', "topic\0name", "topic\xFFname", "topic\xED\xA0\x80name", 'topic/#', 'topic/+', str_repeat('t', 65_536)] as $topic) {
            try {
                $client->publish($topic, 'payload');
                $this->fail('Expected an invalid publish topic to be rejected.');
            } catch (\InvalidArgumentException) {
                // Expected.
            }
        }

        $this->assertSame([], $client->testTransport->written);
        $this->assertSame(0, $client->testRepository->countPendingOutgoing());
    }

    /**
     * @dataProvider protocolProvider
     */
    public function testClientRejectsInvalidSubscribeAndUnsubscribeFiltersBeforeAnyWireWrite(Mqtt3ProtocolVersion $protocol): void
    {
        $client = $this->connectedClient($protocol);

        $invalidFilters = [
            '',
            "filter\0name",
            "filter\xFFname",
            "filter\xC0\xAFname",
            'invalid/#/filter',
            'invalid+filter',
            str_repeat('f', 65_536),
        ];

        foreach ($invalidFilters as $filter) {
            foreach (['subscribe', 'unsubscribe'] as $method) {
                try {
                    if ($method === 'subscribe') {
                        $client->subscribe($filter);
                    } else {
                        $client->unsubscribe($filter);
                    }
                    $this->fail('Expected an invalid topic filter to be rejected.');
                } catch (\InvalidArgumentException) {
                    // Expected.
                }
            }
        }

        $this->assertSame([], $client->testTransport->written);
        $this->assertSame(0, $client->testRepository->countPendingOutgoing());

        $boundaryFilter = str_repeat('f', 65_535);
        $client->subscribe($boundaryFilter);
        $this->assertCount(1, $client->testTransport->written);

        $client->testTransport->written = [];
        $client->unsubscribe($boundaryFilter);
        $this->assertCount(1, $client->testTransport->written);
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
        foreach (['', "topic\0name", "topic\xFFname", "topic\xED\xA0\x80name", 'topic/#', 'topic/+'] as $topic) {
            $client = $this->connectedClient($protocol);
            $client->testTransport->written = [];
            $client->testTransport->reads   = [$this->publishPacket($topic, 'payload')];

            try {
                $client->loopOnce(0.0);
                $this->fail('Expected a protocol violation for an invalid inbound PUBLISH topic.');
            } catch (ProtocolViolationException) {
                // Expected.
            }

            $this->assertFalse($client->isConnected());
            $this->assertFalse($client->testTransport->isConnected());
            $this->assertSame([], $client->testTransport->written);

            try {
                $client->publish('events/after', 'payload');
                $this->fail('Expected the client to require an explicit reconnect.');
            } catch (ClientNotConnectedToBrokerException) {
                // Expected.
            }
        }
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
