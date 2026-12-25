<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\DisconnectOptions;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\ServerDisconnect;
use PhpMqtt\Client\WillOptions;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Tests\Fakes\FakeClock;
use Tests\Fakes\RecordingLogger;
use Tests\Harness\FakePeerTransport;
use Tests\Harness\Mqtt5Wire;
use Tests\Harness\ScriptedPeer;

/**
 * Tests MQTT 5 client and server DISCONNECT behavior and protocol-violation handling.
 *
 * @package Tests\Unit\Mqtt5
 */
class Mqtt5DisconnectTest extends TestCase
{
    public function testServerDisconnectExposesReasonAndPropertiesAndInvokesHook(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer, 'server-disconnect-client');
        $settings = (new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(cleanStart: true, sessionExpiryInterval: 120)
        );
        $client->connect($settings);

        $received = [];

        $client->registerServerDisconnectEventHandler(
            static function (Mqtt5Client $connectedClient, ServerDisconnect $disconnect) use (&$received, $client): void {
                $received[] = [
                    'disconnect'  => $disconnect,
                    'connected'   => $connectedClient->isConnected(),
                    'sameClient'  => $connectedClient === $client,
                ];
            }
        );

        $peer->sendDisconnect(0x8B, [
            'reasonString'          => 'maintenance',
            'sessionExpiryInterval' => 30,
            'serverReference'       => 'other.example:1883',
            'userProperty'          => [['region', 'eu']],
        ]);

        $client->loopOnce(0.0, false);

        $disconnect = $client->getLastServerDisconnect();

        $this->assertFalse($client->isConnected());
        $this->assertNotNull($disconnect);
        $this->assertSame(ReasonCode::SERVER_SHUTTING_DOWN, $disconnect->reasonCode);
        $this->assertSame(30, $disconnect->sessionExpiryInterval);
        $this->assertSame('maintenance', $disconnect->reasonString);
        $this->assertSame('other.example:1883', $disconnect->serverReference);
        $this->assertFalse($disconnect->isRedirection());
        $this->assertCount(1, $disconnect->userProperties);
        $this->assertSame('region', $disconnect->userProperties[0]->name);
        $this->assertSame('eu', $disconnect->userProperties[0]->value);

        $this->assertCount(1, $received);
        $this->assertSame($disconnect, $received[0]['disconnect']);
        $this->assertFalse($received[0]['connected']);
        $this->assertTrue($received[0]['sameClient']);
    }

    public function testServerRedirectIsExposedButNeverFollowedAutomatically(): void
    {
        $logger = new RecordingLogger();
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer, 'server-redirect-client', $logger);
        $client->connect((new ConnectionSettings())
            ->setReconnectAutomatically(true)
            ->setMaxReconnectAttempts(10)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true, sessionExpiryInterval: 60)));

        $peer->sendDisconnect(0x9C, [
            'reasonString'    => 'use another server',
            'serverReference' => 'other.example:1883',
        ]);

        $client->loopOnce(0.0, false);

        $disconnect = $client->getLastServerDisconnect();

        $this->assertFalse($client->isConnected());
        $this->assertNotNull($disconnect);
        $this->assertSame(ReasonCode::USE_ANOTHER_SERVER, $disconnect->reasonCode);
        $this->assertSame('other.example:1883', $disconnect->serverReference);
        $this->assertTrue($disconnect->isRedirection());
        $this->assertSame(1, $peer->connectionCount());

        $warnings = implode("\n", $logger->messagesAtLevel(LogLevel::WARNING));

        $this->assertStringContainsString('Automatic redirection', $warnings);
        $this->assertStringContainsString('other.example:1883', $logger->allText());
        $this->assertStringContainsString('serverReference', $warnings);
    }

    public function testServerDisconnectWithClientOnlyReasonCodeIsProtocolViolationAndClosesConnection(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer, 'server-disconnect-client-only');
        $client->connect();

        $peer->sendDisconnect(ReasonCode::DISCONNECT_WITH_WILL_MESSAGE->value, [
            'reasonString' => 'not allowed from a broker',
        ]);

        try {
            $client->loopOnce(0.0, false);
            $this->fail('Expected a protocol violation exception.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('DISCONNECT_WITH_WILL_MESSAGE', $e->getMessage());
        }

        $this->assertFalse($client->isConnected());
        $this->assertNull($client->getLastServerDisconnect());
    }

    public function testServerDisconnectWithSessionExpiryGreaterThanConnectValueIsProtocolViolation(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer, 'server-disconnect-expiry');
        $client->connect((new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(cleanStart: true, sessionExpiryInterval: 10)
        ));

        $peer->sendDisconnect(0x8B, ['sessionExpiryInterval' => 11]);

        $this->expectException(ProtocolViolationException::class);

        try {
            $client->loopOnce(0.0, false);
        } finally {
            $this->assertFalse($client->isConnected());
        }
    }

    public function testServerRedirectWithoutServerReferenceIsProtocolViolation(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer, 'server-redirect-missing-reference');
        $client->connect();

        $peer->sendDisconnect(0x9D, ['reasonString' => 'moved without reference']);

        $this->expectException(ProtocolViolationException::class);

        try {
            $client->loopOnce(0.0, false);
        } finally {
            $this->assertFalse($client->isConnected());
        }
    }

    public function testServerDisconnectDuringHandshakeIsExposedOnTheClient(): void
    {
        $logger = new RecordingLogger();
        $peer   = new ScriptedPeer();
        $peer->autoConnack = false;
        $peer->on(Mqtt5Wire::CONNECT, static function ($packet, ScriptedPeer $peer): bool {
            $peer->sendDisconnect(0x9C, [
                'reasonString'    => 'use another server',
                'serverReference' => 'other:1883',
            ]);

            return false;
        });

        $client = $this->createClient($peer, 'handshake-disconnect-client', $logger);

        try {
            $client->connect();
            $this->fail('Expected a connection failure exception.');
        } catch (ConnectingToBrokerFailedException $e) {
            $this->assertSame('0x9C', $e->getConnectionErrorCode());
        }

        $disconnect = $client->getLastServerDisconnect();

        $this->assertNotNull($disconnect);
        $this->assertSame(ReasonCode::USE_ANOTHER_SERVER, $disconnect->reasonCode);
        $this->assertSame('other:1883', $disconnect->serverReference);
        $this->assertFalse($client->isConnected());
        $this->assertStringContainsString(
            'Automatic redirection',
            implode("\n", $logger->messagesAtLevel(LogLevel::WARNING))
        );
    }

    public function testClientNormalDisconnectSendsSuccessReasonAndClosesTransport(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer, 'client-normal-disconnect');
        $client->connect((new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(
                cleanStart: true,
                sessionExpiryInterval: 60,
                will: new WillOptions('clients/normal/offline', 'offline')
            )
        ));

        $client->disconnect();

        $disconnect = $peer->receivedPacketsOfType(Mqtt5Wire::DISCONNECT)[0]->decoded;

        $this->assertSame(ReasonCode::SUCCESS->value, $disconnect['reasonCode']);
        $this->assertSame([], $disconnect['properties']);
        $this->assertFalse($client->isConnected());
    }

    public function testClientDisconnectWithWillMessageRequiresConfiguredWill(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer, 'client-will-without-will');
        $client->connect((new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(cleanStart: true, sessionExpiryInterval: 60)
        ));

        $this->expectException(ProtocolViolationException::class);

        try {
            $client->disconnectWithOptions(new DisconnectOptions(ReasonCode::DISCONNECT_WITH_WILL_MESSAGE));
        } finally {
            $this->assertSame([], $peer->receivedPacketsOfType(Mqtt5Wire::DISCONNECT));
            $this->assertTrue($client->isConnected());
        }
    }

    public function testClientDisconnectWithWillMessagePublishesReasonCodeWhenWillIsConfigured(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer, 'client-will-configured');
        $client->connect((new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(
                cleanStart: true,
                sessionExpiryInterval: 60,
                will: new WillOptions('clients/will/offline', 'offline', 1, true, 30)
            )
        ));

        $client->disconnectWithOptions(new DisconnectOptions(ReasonCode::DISCONNECT_WITH_WILL_MESSAGE, 30));

        $disconnect = $peer->receivedPacketsOfType(Mqtt5Wire::DISCONNECT)[0]->decoded;

        $this->assertSame(ReasonCode::DISCONNECT_WITH_WILL_MESSAGE->value, $disconnect['reasonCode']);
        $this->assertSame(30, $disconnect['properties']['sessionExpiryInterval']);
        $this->assertFalse($client->isConnected());
    }

    public function testMalformedServerDisconnectClosesConnectionAsProtocolViolation(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer, 'malformed-disconnect-client');
        $client->connect();

        // DISCONNECT with a reason code which is not valid for DISCONNECT (0x10).
        $peer->sendRaw("\xE0\x01\x10");

        try {
            $client->loopOnce(0.0, false);
            $this->fail('Expected a protocol violation exception.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('DISCONNECT', $e->getMessage());
        }

        $this->assertFalse($client->isConnected());
    }

    public function testUnexpectedBrokerPacketClosesConnectionAsProtocolViolation(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer, 'unexpected-packet-client');
        $client->connect();

        // PINGREQ (0xC0 0x00) is client-to-server only and must not be sent by a broker.
        $peer->sendRaw("\xC0\x00");

        try {
            $client->loopOnce(0.0, false);
            $this->fail('Expected a protocol violation exception.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('PINGREQ', $e->getMessage());
        }

        $this->assertFalse($client->isConnected());
    }

    private function createClient(
        ScriptedPeer $peer,
        string $clientId,
        ?RecordingLogger $logger = null,
    ): Mqtt5Client {
        return new Mqtt5Client(
            'localhost',
            1883,
            $clientId,
            transport: new FakePeerTransport($peer),
            clock: new FakeClock(),
            logger: $logger
        );
    }
}
