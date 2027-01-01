<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\DisconnectOptions;
use PhpMqtt\Client\Exceptions\ConfigurationInvalidException;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\EnhancedAuthenticationException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\PayloadFormatIndicator;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PhpMqtt\Client\Subscription;
use PhpMqtt\Client\UserProperty;
use PhpMqtt\Client\WillOptions;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Harness\FakePeerTransport;
use Tests\Harness\Mqtt5Wire;
use Tests\Harness\ScriptedPeer;

/**
 * Tests the MQTT 5 connection handshake and negotiated connection state with a scripted peer.
 *
 * @package Tests\Unit\Mqtt5
 */
class Mqtt5ConnectionTest extends TestCase
{
    public function testConnectNegotiatesAndExposesConnectionCapabilities(): void
    {
        $peer = new ScriptedPeer();
        $peer->connackProperties = [
            'sessionExpiryInterval'          => 7200,
            'receiveMaximum'                 => 25,
            'maximumQos'                     => 1,
            'retainAvailable'                => 0,
            'maximumPacketSize'              => 4096,
            'assignedClientIdentifier'       => 'broker-assigned-client',
            'topicAliasMaximum'              => 7,
            'reasonString'                   => 'welcome',
            'userProperty'                   => [['region', 'eu']],
            'wildcardSubscriptionAvailable'  => 0,
            'subscriptionIdentifierAvailable' => 0,
            'sharedSubscriptionAvailable'    => 0,
            'serverKeepAlive'                => 45,
            'responseInformation'            => 'response/info',
            'serverReference'                => 'other.example:1883',
            'authenticationMethod'           => 'PLAIN',
            'authenticationData'             => 'server-auth-data',
        ];

        $client = $this->createClient($peer, '', null, static fn (): string => 'client-auth-data');
        $client->connect((new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(
                cleanStart: true,
                requestResponseInformation: true,
                authenticationMethod: 'PLAIN'
            )
        ));

        $info = $client->getConnectionInfo();

        $this->assertNotNull($info);
        $this->assertFalse($info->sessionPresent);
        $this->assertSame(ReasonCode::SUCCESS, $info->reasonCode);
        $this->assertSame('broker-assigned-client', $info->assignedClientIdentifier);
        $this->assertSame(45, $info->serverKeepAlive);
        $this->assertSame(25, $info->receiveMaximum);
        $this->assertSame(4096, $info->maximumPacketSize);
        $this->assertSame(1, $info->maximumQos);
        $this->assertFalse($info->retainAvailable);
        $this->assertSame(7, $info->topicAliasMaximum);
        $this->assertFalse($info->wildcardSubscriptionAvailable);
        $this->assertFalse($info->subscriptionIdentifiersAvailable);
        $this->assertFalse($info->sharedSubscriptionAvailable);
        $this->assertSame(7200, $info->sessionExpiryInterval);
        $this->assertSame('response/info', $info->responseInformation);
        $this->assertSame('other.example:1883', $info->serverReference);
        $this->assertSame('PLAIN', $info->authenticationMethod);
        $this->assertSame('server-auth-data', $info->authenticationData);
        $this->assertSame('welcome', $info->reasonString);
        $this->assertCount(1, $info->userProperties);
        $this->assertSame('region', $info->userProperties[0]->name);
        $this->assertSame('eu', $info->userProperties[0]->value);

        $connect = $peer->receivedPacketsOfType(Mqtt5Wire::CONNECT)[0]->decoded;
        $this->assertSame('', $connect['clientId']);
    }

    public function testConnectUsesMqtt5DefaultsWhenConnackPropertiesAreAbsent(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer, 'defaults-client');

        $client->connect();

        $info = $client->getConnectionInfo();

        $this->assertNotNull($info);
        $this->assertFalse($info->sessionPresent);
        $this->assertNull($info->assignedClientIdentifier);
        $this->assertNull($info->serverKeepAlive);
        $this->assertSame(65535, $info->receiveMaximum);
        $this->assertSame(268_435_455, $info->maximumPacketSize);
        $this->assertSame(2, $info->maximumQos);
        $this->assertTrue($info->retainAvailable);
        $this->assertSame(0, $info->topicAliasMaximum);
        $this->assertTrue($info->wildcardSubscriptionAvailable);
        $this->assertTrue($info->subscriptionIdentifiersAvailable);
        $this->assertTrue($info->sharedSubscriptionAvailable);
        $this->assertNull($info->sessionExpiryInterval);
        $this->assertNull($info->responseInformation);
        $this->assertNull($info->serverReference);
        $this->assertNull($info->reasonString);
        $this->assertSame([], $info->userProperties);
    }

    public function testConnectEncodesAllConnectionOptionsAndWillProperties(): void
    {
        $peer     = new ScriptedPeer();
        $peer->connackProperties = ['authenticationMethod' => 'PLAIN'];
        $client   = $this->createClient($peer, 'options-client');
        $options  = new Mqtt5ConnectionOptions(
            true,
            3600,
            10,
            1024,
            5,
            true,
            false,
            [new UserProperty('trace-id', 'abc')],
            'PLAIN',
            'aGVsbG8=',
            new WillOptions(
                'clients/offline',
                'offline',
                1,
                true,
                30,
                PayloadFormatIndicator::UTF8,
                60,
                'text/plain',
                'responses/will',
                "\x01\x02correlation",
                [new UserProperty('will', 'property')]
            )
        );
        $settings = (new ConnectionSettings())
            ->setKeepAliveInterval(45)
            ->setUsername('mqtt-user')
            ->setPassword('mqtt-password')
            ->setMqtt5Options($options);

        $client->connect($settings);

        $connect = $peer->receivedPacketsOfType(Mqtt5Wire::CONNECT)[0]->decoded;

        $this->assertSame('options-client', $connect['clientId']);
        $this->assertTrue($connect['cleanStart']);
        $this->assertSame(45, $connect['keepAlive']);
        $this->assertSame('mqtt-user', $connect['username']);
        $this->assertSame('mqtt-password', $connect['password']);
        $this->assertSame(3600, $connect['properties']['sessionExpiryInterval']);
        $this->assertSame(10, $connect['properties']['receiveMaximum']);
        $this->assertSame(1024, $connect['properties']['maximumPacketSize']);
        $this->assertSame(5, $connect['properties']['topicAliasMaximum']);
        $this->assertSame(1, $connect['properties']['requestResponseInformation']);
        $this->assertSame(0, $connect['properties']['requestProblemInformation']);
        $this->assertSame('PLAIN', $connect['properties']['authenticationMethod']);
        $this->assertSame('aGVsbG8=', $connect['properties']['authenticationData']);
        $this->assertSame([['trace-id', 'abc']], $connect['properties']['userProperty']);

        $this->assertNotNull($connect['will']);
        $this->assertSame('clients/offline', $connect['will']['topic']);
        $this->assertSame('offline', $connect['will']['payload']);
        $this->assertSame(1, $connect['will']['qos']);
        $this->assertTrue($connect['will']['retain']);
        $this->assertSame(30, $connect['will']['properties']['willDelayInterval']);
        $this->assertSame(PayloadFormatIndicator::UTF8->value, $connect['will']['properties']['payloadFormatIndicator']);
        $this->assertSame(60, $connect['will']['properties']['messageExpiryInterval']);
        $this->assertSame('text/plain', $connect['will']['properties']['contentType']);
        $this->assertSame('responses/will', $connect['will']['properties']['responseTopic']);
        $this->assertSame("\x01\x02correlation", $connect['will']['properties']['correlationData']);
        $this->assertSame([['will', 'property']], $connect['will']['properties']['userProperty']);
    }

    public function testConnectMapsLegacyLastWillSettingsToConnectPacket(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer, 'legacy-will-client');
        $settings = (new ConnectionSettings())
            ->setKeepAliveInterval(20)
            ->setLastWillTopic('clients/legacy/offline')
            ->setLastWillMessage('gone')
            ->setLastWillQualityOfService(1)
            ->setRetainLastWill(true)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true));

        $client->connect($settings);

        $connect = $peer->receivedPacketsOfType(Mqtt5Wire::CONNECT)[0]->decoded;

        $this->assertNotNull($connect['will']);
        $this->assertSame('clients/legacy/offline', $connect['will']['topic']);
        $this->assertSame('gone', $connect['will']['payload']);
        $this->assertSame(1, $connect['will']['qos']);
        $this->assertTrue($connect['will']['retain']);
    }

    public function testConnectRejectsConflictingMqtt5AndLegacyWills(): void
    {
        $peer      = new ScriptedPeer();
        $client    = $this->createClient($peer, 'conflicting-will-client');
        $options   = new Mqtt5ConnectionOptions(will: new WillOptions('clients/mqtt5', 'offline'));
        $settings  = (new ConnectionSettings())
            ->setLastWillTopic('clients/legacy')
            ->setLastWillMessage('offline')
            ->setMqtt5Options($options);

        $this->expectException(ConfigurationInvalidException::class);

        try {
            $client->connect($settings);
        } finally {
            $this->assertFalse($client->isConnected());
            $this->assertSame([], $peer->receivedTypes());
        }
    }

    /**
     * @return array<string, array{0: bool, 1: int, 2: bool}>
     */
    public function cleanStartAndSessionExpiryProvider(): array
    {
        return [
            'clean start without session expiry' => [true, 0, false],
            'clean start with session expiry'    => [true, 120, false],
            'resume without session expiry'      => [false, 0, false],
            'resume with session expiry'         => [false, 120, true],
        ];
    }

    /**
     * @dataProvider cleanStartAndSessionExpiryProvider
     */
    public function testConnectSendsCleanStartAndSessionExpiryAndStoresSessionPresent(
        bool $cleanStart,
        int $sessionExpiryInterval,
        bool $sessionPresent,
    ): void
    {
        $peer = new ScriptedPeer();
        $peer->connackSessionPresent = $sessionPresent;

        $repository = new MemoryRepository();

        if ($sessionPresent) {
            $repository->upsertSubscription(new \PhpMqtt\Client\Persistence\SubscriptionRecord('session/#', 0));
        }

        $client   = $this->createClient($peer, 'session-client', repository: $repository);
        $options  = new Mqtt5ConnectionOptions($cleanStart, $sessionExpiryInterval);
        $settings = (new ConnectionSettings())->setMqtt5Options($options);

        $client->connect($settings);

        $info = $client->getConnectionInfo();

        $this->assertNotNull($info);
        $this->assertSame($sessionPresent, $info->sessionPresent);

        $connect = $peer->receivedPacketsOfType(Mqtt5Wire::CONNECT)[0]->decoded;

        $this->assertSame($cleanStart, $connect['cleanStart']);
        $this->assertSame($sessionExpiryInterval, $connect['properties']['sessionExpiryInterval']);
    }

    public function testConnectRejectsSessionPresentAfterCleanStart(): void
    {
        $peer = new ScriptedPeer();
        $peer->connackSessionPresent = true;

        $client   = $this->createClient($peer, 'clean-start-client');
        $settings = (new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true));

        try {
            $client->connect($settings);
            $this->fail('Expected a protocol violation exception.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('session present', $e->getMessage());
        }

        $this->assertFalse($client->isConnected());
        $this->assertNull($client->getConnectionInfo());
    }

    public function testConnectAcceptsAssignedClientIdentifierForEmptyClientIdentifier(): void
    {
        $peer = new ScriptedPeer();
        $peer->connackProperties = ['assignedClientIdentifier' => 'assigned-client'];

        $client = $this->createClient($peer, '');
        $client->connect((new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(cleanStart: true)
        ));

        $info = $client->getConnectionInfo();

        $this->assertNotNull($info);
        $this->assertSame('assigned-client', $info->assignedClientIdentifier);
        $this->assertSame('assigned-client', $client->getClientId());

        $connect = $peer->receivedPacketsOfType(Mqtt5Wire::CONNECT)[0]->decoded;
        $this->assertSame('', $connect['clientId']);
    }

    public function testConnectRejectsAssignedClientIdentifierForNonEmptyClientIdentifier(): void
    {
        $peer = new ScriptedPeer();
        $peer->connackProperties = ['assignedClientIdentifier' => 'assigned-client'];

        $client = $this->createClient($peer, 'own-client-id');

        try {
            $client->connect();
            $this->fail('Expected a protocol violation exception.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('assigned client identifier', $e->getMessage());
        }

        $this->assertFalse($client->isConnected());
        $this->assertNull($client->getConnectionInfo());
    }

    public function testServerKeepAliveOverridesRuntimePingIntervalWithoutMutatingSettings(): void
    {
        $clock = new FakeClock(1_000.0);
        $peer  = new ScriptedPeer();
        $peer->connackProperties = ['serverKeepAlive' => 5];

        $client   = $this->createClient($peer, 'keepalive-client', $clock);
        $settings = (new ConnectionSettings())
            ->setKeepAliveInterval(30)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true));

        $client->connect($settings);

        $this->assertSame(5, $client->getConnectionInfo()?->serverKeepAlive);

        $clock->advance(4);
        $client->loopOnce($clock->now(), false);

        $this->assertNotContains(Mqtt5Wire::PINGREQ, $peer->receivedTypes());

        $clock->advance(1);
        $client->loopOnce($clock->now(), false);

        $this->assertContains(Mqtt5Wire::PINGREQ, $peer->receivedTypes());
        $this->assertSame(30, $settings->getKeepAliveInterval());
    }

    public function testServerKeepAliveZeroDisablesPingRequests(): void
    {
        $clock = new FakeClock(1_000.0);
        $peer  = new ScriptedPeer();
        $peer->connackProperties = ['serverKeepAlive' => 0];

        $client   = $this->createClient($peer, 'keepalive-zero-client', $clock);
        $settings = (new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true));

        $client->connect($settings);

        $clock->advance(10_000);
        $client->loopOnce($clock->now(), false);

        $this->assertNotContains(Mqtt5Wire::PINGREQ, $peer->receivedTypes());
    }

    /**
     * @return array<string, array{0: ReasonCode, 1: int}>
     */
    public function failedConnackProvider(): array
    {
        return [
            'unspecified error'            => [ReasonCode::UNSPECIFIED_ERROR, ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED],
            'protocol error'               => [ReasonCode::PROTOCOL_ERROR, ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED],
            'client identifier not valid'  => [ReasonCode::CLIENT_IDENTIFIER_NOT_VALID, ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_IDENTIFIER_REJECTED],
            'bad username or password'     => [ReasonCode::BAD_USER_NAME_OR_PASSWORD, ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_INVALID_CREDENTIALS],
            'not authorized'               => [ReasonCode::NOT_AUTHORIZED, ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_UNAUTHORIZED],
            'banned'                       => [ReasonCode::BANNED, ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_UNAUTHORIZED],
            'server unavailable'           => [ReasonCode::SERVER_UNAVAILABLE, ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_BROKER_UNAVAILABLE],
            'server busy'                  => [ReasonCode::SERVER_BUSY, ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_BROKER_UNAVAILABLE],
            'use another server'           => [ReasonCode::USE_ANOTHER_SERVER, ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_BROKER_UNAVAILABLE],
            'unsupported protocol version' => [ReasonCode::UNSUPPORTED_PROTOCOL_VERSION, ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_PROTOCOL_VERSION],
        ];
    }

    /**
     * @dataProvider failedConnackProvider
     */
    public function testFailedConnackIsRejectedWithMappedException(ReasonCode $reasonCode, int $expectedCode): void
    {
        $peer = new ScriptedPeer();
        $peer->connackReasonCode = $reasonCode->value;
        $peer->connackProperties = ['reasonString' => 'rejected by broker'];

        $client = $this->createClient($peer, 'failed-client');

        try {
            $client->connect();
            $this->fail('Expected a connection failure exception.');
        } catch (ConnectingToBrokerFailedException $e) {
            $this->assertSame($expectedCode, $e->getCode());
            $this->assertSame(sprintf('0x%02X', $reasonCode->value), $e->getConnectionErrorCode());
            $this->assertSame('rejected by broker', $e->getConnectionErrorMessage());
            $this->assertStringContainsString($reasonCode->name, $e->getMessage());
        }

        $this->assertFalse($client->isConnected());
        $this->assertNull($client->getConnectionInfo());
    }

    public function testFailedConnackWithoutReasonStringStillNamesTheReasonCode(): void
    {
        $peer = new ScriptedPeer();
        $peer->connackReasonCode = ReasonCode::NOT_AUTHORIZED->value;

        $client = $this->createClient($peer, 'failed-client');

        try {
            $client->connect();
            $this->fail('Expected a connection failure exception.');
        } catch (ConnectingToBrokerFailedException $e) {
            $this->assertSame('0x87', $e->getConnectionErrorCode());
            $this->assertStringContainsString('NOT_AUTHORIZED', $e->getMessage());
            $this->assertStringContainsString('NOT_AUTHORIZED', (string) $e->getConnectionErrorMessage());
        }
    }

    public function testServerDisconnectBeforeConnackFailsConnection(): void
    {
        $peer = new ScriptedPeer();
        $peer->autoConnack = false;
        $peer->on(Mqtt5Wire::CONNECT, static function ($packet, ScriptedPeer $peer): bool {
            $peer->sendDisconnect(0x9C, ['reasonString' => 'use another server', 'serverReference' => 'other:1883']);

            return false;
        });

        $client = $this->createClient($peer, 'disconnect-client');

        $this->expectException(ConnectingToBrokerFailedException::class);

        try {
            $client->connect();
        } finally {
            $this->assertFalse($client->isConnected());
            $this->assertNull($client->getConnectionInfo());
        }
    }

    public function testAuthDuringHandshakeWithoutRequestedMethodIsProtocolViolation(): void
    {
        $peer = new ScriptedPeer();
        $peer->autoConnack = false;
        $peer->on(Mqtt5Wire::CONNECT, static function ($packet, ScriptedPeer $peer): bool {
            $peer->sendAuth(0x18, ['authenticationMethod' => 'SCRAM-SHA-1', 'authenticationData' => 'challenge']);

            return false;
        });

        $client = $this->createClient($peer, 'auth-client');

        $this->expectException(ProtocolViolationException::class);

        $client->connect();
    }

    public function testAuthDuringHandshakeWithRequestedMethodIsRejectedExplicitly(): void
    {
        $peer = new ScriptedPeer();
        $peer->autoConnack = false;
        $peer->on(Mqtt5Wire::CONNECT, static function ($packet, ScriptedPeer $peer): bool {
            $peer->sendAuth(0x18, ['authenticationMethod' => 'SCRAM-SHA-1', 'authenticationData' => 'challenge']);

            return false;
        });

        $client   = $this->createClient($peer, 'auth-client');
        $settings = (new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(cleanStart: true, authenticationMethod: 'SCRAM-SHA-1')
        );

        $this->expectException(EnhancedAuthenticationException::class);

        try {
            $client->connect($settings);
        } finally {
            $this->assertFalse($client->isConnected());
        }
    }

    public function testUnexpectedPacketDuringHandshakeIsProtocolViolation(): void
    {
        $peer = new ScriptedPeer();
        $peer->autoConnack = false;
        $peer->on(Mqtt5Wire::CONNECT, static function ($packet, ScriptedPeer $peer): bool {
            $peer->sendPublish('events/topic', 'payload');

            return false;
        });

        $client = $this->createClient($peer, 'unexpected-packet-client');

        $this->expectException(ProtocolViolationException::class);

        $client->connect();
    }

    public function testHandshakeHandlesFragmentedConnackAndKeepsTrailingPacketsBuffered(): void
    {
        $peer = new ScriptedPeer();
        $peer->autoConnack = false;
        $peer->on(Mqtt5Wire::CONNECT, static function ($packet, ScriptedPeer $peer): bool {
            $peer->sendConnack();
            $peer->sendPingResp();

            return false;
        });

        $transport = new FakePeerTransport($peer);
        $transport->setMaxReadSize(1);

        $client = new Mqtt5Client(Endpoint::createTcp('localhost', 1883), 'fragmented-client', transport: $transport, clock: new FakeClock());

        $client->connect();

        $this->assertTrue($client->isConnected());
        $this->assertSame([Mqtt5Wire::CONNECT], $peer->receivedTypes());

        $client->loopOnce(0.0, false);

        $this->assertTrue($client->isConnected());
    }

    public function testServerDisconnectDuringLoopClosesTheConnection(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer, 'server-disconnect-client');
        $client->connect();

        $peer->sendDisconnect(0x8E, ['reasonString' => 'session taken over']);
        $client->loopOnce(0.0, false);

        $this->assertFalse($client->isConnected());
    }

    public function testDisconnectWithOptionsSendsMqtt5DisconnectPacket(): void
    {
        $peer = new ScriptedPeer();
        $client = $this->createClient($peer, 'disconnect-options-client');
        $settings = (new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(
                cleanStart: true,
                sessionExpiryInterval: 120,
                will: new WillOptions('clients/disconnect-options/offline', 'offline')
            )
        );
        $client->connect($settings);

        $client->disconnectWithOptions(new DisconnectOptions(
            ReasonCode::DISCONNECT_WITH_WILL_MESSAGE,
            60,
            'shutting down',
            [new UserProperty('shutdown', 'now')]
        ));

        $disconnect = $peer->receivedPacketsOfType(Mqtt5Wire::DISCONNECT)[0]->decoded;

        $this->assertSame(ReasonCode::DISCONNECT_WITH_WILL_MESSAGE->value, $disconnect['reasonCode']);
        $this->assertSame(60, $disconnect['properties']['sessionExpiryInterval']);
        $this->assertSame('shutting down', $disconnect['properties']['reasonString']);
        $this->assertSame([['shutdown', 'now']], $disconnect['properties']['userProperty']);
        $this->assertFalse($client->isConnected());
    }

    public function testDisconnectRejectsNonZeroSessionExpiryWhenConnectUsedZero(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer, 'disconnect-expiry-client');
        $settings = (new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(cleanStart: true, sessionExpiryInterval: 0)
        );
        $client->connect($settings);

        $this->expectException(ProtocolViolationException::class);

        $client->disconnectWithOptions(new DisconnectOptions(sessionExpiryInterval: 60));
    }

    private function createClient(
        ScriptedPeer $peer,
        string $clientId,
        ?FakeClock $clock = null,
        ?callable $authenticationHandler = null,
        ?MemoryRepository $repository = null,
    ): Mqtt5Client {
        return new Mqtt5Client(
            Endpoint::createTcp('localhost', 1883),
            $clientId,
            repository: $repository,
            transport: new FakePeerTransport($peer),
            clock: $clock ?? new FakeClock(),
            authenticationHandler: $authenticationHandler
        );
    }
}
