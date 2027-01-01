<?php

declare(strict_types=1);

namespace Tests\Unit\Harness;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\Logger;
use PhpMqtt\Client\Runtime\ClientRuntime;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Harness\FakePeerTransport;
use Tests\Harness\Mqtt5Wire;
use Tests\Harness\ReceivedPacket;
use Tests\Harness\ScriptedPeer;

/**
 * Tests the scripted MQTT 5 peer and its in-memory transport.
 *
 * @package Tests\Unit\Harness
 */
class ScriptedPeerTest extends TestCase
{
    private ScriptedPeer $peer;
    private FakePeerTransport $transport;
    private FakeClock $clock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->peer      = new ScriptedPeer();
        $this->transport = new FakePeerTransport($this->peer);
        $this->clock     = new FakeClock();
    }

    public function testConnectReceivesConnackWithConfiguredCapabilities(): void
    {
        $this->peer->connackSessionPresent = true;
        $this->peer->connackProperties     = [
            'receiveMaximum'    => 10,
            'topicAliasMaximum' => 4,
            'maximumPacketSize' => 65535,
            'assignedClientIdentifier' => 'assigned-client',
            'serverKeepAlive'   => 30,
        ];

        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('client-1', cleanStart: false, keepAlive: 45, properties: ['sessionExpiryInterval' => 120]));

        $connack = Mqtt5Wire::decodeConnack($this->drain());

        $this->assertTrue($connack['sessionPresent']);
        $this->assertSame(0, $connack['reasonCode']);
        $this->assertSame($this->peer->connackProperties, $connack['properties']);

        $connect = $this->peer->lastReceivedPacket(Mqtt5Wire::CONNECT);

        $this->assertNotNull($connect);
        $this->assertSame('client-1', $connect->decoded['clientId']);
        $this->assertFalse($connect->decoded['cleanStart']);
        $this->assertSame(45, $connect->decoded['keepAlive']);
        $this->assertSame(['sessionExpiryInterval' => 120], $connect->decoded['properties']);
        $this->assertSame([Mqtt5Wire::CONNECT], $this->peer->receivedTypes());
        $this->assertSame([Mqtt5Wire::CONNACK], $this->peer->sentTypes());
    }

    public function testConnackCapabilityMatrixIsDeliveredVerbatim(): void
    {
        $this->peer->connackProperties = [
            'sessionExpiryInterval'           => 300,
            'receiveMaximum'                  => 12,
            'maximumQos'                      => 1,
            'retainAvailable'                 => 0,
            'maximumPacketSize'               => 1048576,
            'assignedClientIdentifier'        => 'assigned-client-id',
            'topicAliasMaximum'               => 8,
            'reasonString'                    => 'welcome',
            'userProperty'                    => [['region', 'eu'], ['tier', 'test']],
            'wildcardSubscriptionAvailable'   => 0,
            'subscriptionIdentifierAvailable' => 0,
            'sharedSubscriptionAvailable'     => 0,
            'serverKeepAlive'                 => 25,
            'responseInformation'             => 'response/prefix',
            'serverReference'                 => 'other.example.com:1883',
        ];

        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('capability-client'));

        $connack = Mqtt5Wire::decodeConnack($this->drain());

        $this->assertSame($this->peer->connackProperties, $connack['properties']);
    }

    public function testPerConnectionScriptsControlSessionPresentAcrossReconnects(): void
    {
        $this->peer->onConnection(1, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = false;
        });
        $this->peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = true;
        });

        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('session-client', cleanStart: true));

        $first = Mqtt5Wire::decodeConnack($this->drain());

        $this->assertFalse($first['sessionPresent']);

        $this->peer->dropConnection();
        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('session-client', cleanStart: false));

        $second = Mqtt5Wire::decodeConnack($this->drain());

        $this->assertTrue($second['sessionPresent']);
        $this->assertSame(2, $this->peer->connectionCount());
        $this->assertSame([Mqtt5Wire::CONNACK, Mqtt5Wire::CONNACK], $this->peer->sentTypes());
    }

    public function testNegativeConnackClosesTheConnection(): void
    {
        $this->peer->connackReasonCode = 0x87;

        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('rejected-client'));

        $connack = Mqtt5Wire::decodeConnack($this->drain());

        $this->assertSame(0x87, $connack['reasonCode']);
        $this->assertFalse($this->transport->isConnected());
        $this->assertFalse($this->peer->isConnectionOpen());

        $this->expectException(DataTransferException::class);

        $this->transport->read(8192);
    }

    public function testPublishQos1ReceivesConfiguredPubAckReasonCode(): void
    {
        $this->peer->publishAckReasonCode = 0x10;
        $this->peer->publishAckProperties = ['reasonString' => 'no subscribers'];

        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('publisher'));
        $this->drain();

        $this->transport->write(Mqtt5Wire::publish('sensor/temp', '21.5', qos: 1, packetId: 5));

        $puback = Mqtt5Wire::decodeAck($this->drain());

        $this->assertSame(Mqtt5Wire::PUBACK, $puback['type']);
        $this->assertSame(5, $puback['packetId']);
        $this->assertSame(0x10, $puback['reasonCode']);
        $this->assertSame(['reasonString' => 'no subscribers'], $puback['properties']);

        $publish = $this->peer->lastReceivedPacket(Mqtt5Wire::PUBLISH);

        $this->assertNotNull($publish);
        $this->assertSame('sensor/temp', $publish->decoded['topic']);
        $this->assertSame('21.5', $publish->decoded['payload']);
        $this->assertSame(1, $publish->decoded['qos']);
    }

    public function testPublishQos2CompletesReceiptAndReleaseFlow(): void
    {
        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('qos2-publisher'));
        $this->drain();

        $this->transport->write(Mqtt5Wire::publish('sensor/temp', '21.5', qos: 2, packetId: 7));

        $pubrec = Mqtt5Wire::decodeAck($this->drain());

        $this->assertSame(Mqtt5Wire::PUBREC, $pubrec['type']);
        $this->assertSame(7, $pubrec['packetId']);
        $this->assertSame(0, $pubrec['reasonCode']);

        $this->transport->write(Mqtt5Wire::pubrel(7));

        $pubcomp = Mqtt5Wire::decodeAck($this->drain());

        $this->assertSame(Mqtt5Wire::PUBCOMP, $pubcomp['type']);
        $this->assertSame(7, $pubcomp['packetId']);
        $this->assertSame([Mqtt5Wire::CONNECT, Mqtt5Wire::PUBLISH, Mqtt5Wire::PUBREL], $this->peer->receivedTypes());
    }

    public function testNegativePubRecIsDeliveredWithoutPubComp(): void
    {
        $this->peer->publishReceiptReasonCode = 0x92;

        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('qos2-publisher'));
        $this->drain();

        $this->transport->write(Mqtt5Wire::publish('sensor/temp', '21.5', qos: 2, packetId: 8));

        $pubrec = Mqtt5Wire::decodeAck($this->drain());

        $this->assertSame(0x92, $pubrec['reasonCode']);
        $this->assertSame('', $this->drain());
        $this->assertSame([Mqtt5Wire::CONNECT, Mqtt5Wire::PUBLISH], $this->peer->receivedTypes());
    }

    public function testSubscribeReceivesConfiguredSubAckReasonCodes(): void
    {
        $this->peer->subscribeReasonCodes = [0x01, 0x87];

        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('subscriber'));
        $this->drain();

        $this->transport->write(Mqtt5Wire::subscribe(9, [
            ['sensor/+/temp', Mqtt5Wire::subscriptionOptions(1, noLocal: true)],
            ['admin/#', Mqtt5Wire::subscriptionOptions(2)],
        ]));

        $suback = Mqtt5Wire::decodeSuback($this->drain());

        $this->assertSame(9, $suback['packetId']);
        $this->assertSame([0x01, 0x87], $suback['reasonCodes']);

        $subscribe = $this->peer->lastReceivedPacket(Mqtt5Wire::SUBSCRIBE);

        $this->assertNotNull($subscribe);
        $this->assertCount(2, $subscribe->decoded['subscriptions']);
        $this->assertTrue($subscribe->decoded['subscriptions'][0]['noLocal']);
        $this->assertSame(2, $subscribe->decoded['subscriptions'][1]['qos']);
    }

    public function testSubscribeDefaultsToGrantingRequestedQos(): void
    {
        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('subscriber'));
        $this->drain();

        $this->transport->write(Mqtt5Wire::subscribe(10, [
            ['a/b', Mqtt5Wire::subscriptionOptions(1)],
            ['c/d', Mqtt5Wire::subscriptionOptions(2)],
        ]));

        $this->assertSame([0x01, 0x02], Mqtt5Wire::decodeSuback($this->drain())['reasonCodes']);
    }

    public function testUnsubscribeReceivesConfiguredUnsubAckReasonCodes(): void
    {
        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('subscriber'));
        $this->drain();

        $this->transport->write(Mqtt5Wire::unsubscribe(11, ['a/b', 'c/d']));

        $this->assertSame([0x00, 0x00], Mqtt5Wire::decodeUnsuback($this->drain())['reasonCodes']);

        $this->peer->unsubscribeReasonCodes = [0x11, 0x00];

        $this->transport->write(Mqtt5Wire::unsubscribe(12, ['a/b', 'c/d']));

        $this->assertSame([0x11, 0x00], Mqtt5Wire::decodeUnsuback($this->drain())['reasonCodes']);
    }

    public function testPingRequestReceivesPingResponse(): void
    {
        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('pinger'));
        $this->drain();

        $this->transport->write(Mqtt5Wire::pingreq());

        $this->assertSame(Mqtt5Wire::pingresp(), $this->drain());
    }

    public function testClientDisconnectClosesTheConnection(): void
    {
        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('disconnecting-client'));
        $this->drain();

        $this->transport->write(Mqtt5Wire::disconnect());

        $this->assertFalse($this->peer->isConnectionOpen());
        $this->assertFalse($this->transport->isConnected());
        $this->assertSame([Mqtt5Wire::CONNECT, Mqtt5Wire::DISCONNECT], $this->peer->receivedTypes());
    }

    public function testServerInitiatedDisconnectIsDeliveredBeforeEof(): void
    {
        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('client'));
        $this->drain();

        $this->peer->sendDisconnect(0x8E, ['serverReference' => 'other:1883']);

        $disconnect = Mqtt5Wire::decodeDisconnect($this->drain());

        $this->assertSame(0x8E, $disconnect['reasonCode']);
        $this->assertSame(['serverReference' => 'other:1883'], $disconnect['properties']);
        $this->assertFalse($this->transport->isConnected());

        $this->expectException(DataTransferException::class);

        $this->transport->read(8192);
    }

    public function testAuthExchangeCanBeScriptedBeforeConnack(): void
    {
        $this->peer->autoConnack = false;
        $this->peer->on(Mqtt5Wire::CONNECT, function (ReceivedPacket $packet, ScriptedPeer $peer): bool {
            $peer->sendAuth(0x18, ['authenticationMethod' => 'TEST', 'authenticationData' => 'challenge']);

            return false;
        });

        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('auth-client'));

        $auth = Mqtt5Wire::decodeAuth($this->drain());

        $this->assertSame(0x18, $auth['reasonCode']);
        $this->assertSame('TEST', $auth['properties']['authenticationMethod']);
        $this->assertSame('challenge', $auth['properties']['authenticationData']);

        $this->transport->write(Mqtt5Wire::auth(0x18, ['authenticationMethod' => 'TEST', 'authenticationData' => 'response']));
        $this->peer->sendConnack(false, 0, ['receiveMaximum' => 5]);

        $connack = Mqtt5Wire::decodeConnack($this->drain());

        $this->assertSame(0, $connack['reasonCode']);
        $this->assertSame(['receiveMaximum' => 5], $connack['properties']);
        $this->assertSame([Mqtt5Wire::CONNECT, Mqtt5Wire::AUTH], $this->peer->receivedTypes());
        $this->assertSame([Mqtt5Wire::AUTH, Mqtt5Wire::CONNACK], $this->peer->sentTypes());
    }

    public function testClientTopicAliasesAreTrackedAndResetOnReconnect(): void
    {
        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('alias-client'));
        $this->drain();

        $this->transport->write(Mqtt5Wire::publish('sensor/temp', '21.5', properties: ['topicAlias' => 1]));
        $this->transport->write(Mqtt5Wire::publish('', '22.0', properties: ['topicAlias' => 1]));

        $publishes = $this->peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);

        $this->assertCount(2, $publishes);
        $this->assertSame('sensor/temp', $publishes[0]->decoded['topic']);
        $this->assertSame('', $publishes[1]->decoded['topic']);
        $this->assertSame('sensor/temp', $publishes[1]->decoded['resolvedTopic']);
        $this->assertSame([1 => 'sensor/temp'], $this->peer->clientTopicAliases());
        $this->assertSame('sensor/temp', $this->peer->resolveClientTopicAlias(1));

        $this->transport->close();
        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('alias-client'));
        $this->drain();

        $this->assertSame([], $this->peer->clientTopicAliases());

        $this->transport->write(Mqtt5Wire::publish('', '23.0', properties: ['topicAlias' => 1]));

        $publishes = $this->peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);

        $this->assertNull($publishes[2]->decoded['resolvedTopic']);
    }

    public function testServerTopicAliasesSendTopicOnlyOnce(): void
    {
        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('alias-subscriber'));
        $this->drain();

        $this->peer->sendPublishWithAlias(1, 'sensor/temp', '21.5');
        $this->peer->sendPublishWithAlias(1, 'sensor/temp', '22.0');

        $packets = Mqtt5Wire::parsePackets($this->drain())['packets'];

        $this->assertCount(2, $packets);

        $first  = Mqtt5Wire::decodePublish($packets[0]['raw']);
        $second = Mqtt5Wire::decodePublish($packets[1]['raw']);

        $this->assertSame('sensor/temp', $first['topic']);
        $this->assertSame(1, $first['properties']['topicAlias']);
        $this->assertSame('', $second['topic']);
        $this->assertSame(1, $second['properties']['topicAlias']);
        $this->assertSame([1 => 'sensor/temp'], $this->peer->serverTopicAliases());
    }

    public function testServerPublishQos1CanBeAcknowledgedByClient(): void
    {
        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('incoming-subscriber'));
        $this->drain();

        $this->peer->sendPublish('sensor/temp', '21.5', qos: 1, packetId: 42);

        $publish = Mqtt5Wire::decodePublish($this->drain());

        $this->assertSame('sensor/temp', $publish['topic']);
        $this->assertSame(42, $publish['packetId']);

        $this->transport->write(Mqtt5Wire::puback(42));

        $puback = $this->peer->lastReceivedPacket(Mqtt5Wire::PUBACK);

        $this->assertNotNull($puback);
        $this->assertSame(42, $puback->decoded['packetId']);
        $this->assertSame(0, $puback->decoded['reasonCode']);
    }

    public function testFragmentedResponsesAreDeliveredInConfiguredChunks(): void
    {
        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('fragmented-client'));

        $expected = Mqtt5Wire::connack();
        $this->transport->queueReadChunks(1, 2, 1);

        $received = '';

        while (strlen($received) < strlen($expected)) {
            $chunk = $this->transport->read(8192, true);

            $this->assertNotSame('', $chunk);
            $this->assertLessThanOrEqual(2, strlen($chunk));

            $received .= $chunk;
        }

        $this->assertSame($expected, $received);
    }

    public function testMaxReadSizeFragmentsEveryRead(): void
    {
        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('fragmented-client'));

        $this->transport->setMaxReadSize(1);

        $expected = Mqtt5Wire::connack();
        $received = '';

        while (strlen($received) < strlen($expected)) {
            $chunk = $this->transport->read(8192, true);

            $this->assertSame(1, strlen($chunk));

            $received .= $chunk;
        }

        $this->assertSame($expected, $received);
    }

    public function testCoalescedResponsesAreDeliveredInOneRead(): void
    {
        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('coalesced-client'));
        $this->drain();

        $this->peer->sendPingResp();
        $this->peer->sendPingResp();

        $buffer = $this->drain();
        $result = Mqtt5Wire::parsePackets($buffer);

        $this->assertCount(2, $result['packets']);
        $this->assertSame(Mqtt5Wire::PINGRESP, $result['packets'][0]['type']);
        $this->assertSame(Mqtt5Wire::PINGRESP, $result['packets'][1]['type']);
        $this->assertSame('', $result['remainder']);
    }

    public function testFragmentedClientWritesAreReassembledBeforeDispatch(): void
    {
        $this->connect();

        $connect = Mqtt5Wire::connect('fragmented-writer');

        for ($i = 0; $i < strlen($connect) - 1; $i++) {
            $this->transport->write($connect[$i]);
        }

        $this->assertSame([], $this->peer->receivedPackets());
        $this->assertSame(0, $this->peer->outboundLength());

        $this->transport->write($connect[strlen($connect) - 1]);

        $this->assertCount(1, $this->peer->receivedPackets());
        $this->assertSame(Mqtt5Wire::CONNACK, Mqtt5Wire::parsePacket($this->drain())['type']);
    }

    public function testCoalescedClientWritesAreDispatchedInOrder(): void
    {
        $this->connect();

        $this->transport->write(
            Mqtt5Wire::connect('coalesced-writer')
            . Mqtt5Wire::subscribe(1, [['a/b', 0x00]])
            . Mqtt5Wire::pingreq()
        );

        $this->assertSame(
            [Mqtt5Wire::CONNECT, Mqtt5Wire::SUBSCRIBE, Mqtt5Wire::PINGREQ],
            $this->peer->receivedTypes()
        );

        $result = Mqtt5Wire::parsePackets($this->drain());

        $this->assertCount(3, $result['packets']);
        $this->assertSame(
            [Mqtt5Wire::CONNACK, Mqtt5Wire::SUBACK, Mqtt5Wire::PINGRESP],
            array_column($result['packets'], 'type')
        );
    }

    public function testReconnectUsesClockForDelaysAndPerConnectionScripts(): void
    {
        $this->peer->failNextConnects(2);
        $this->peer->onConnection(1, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = true;
        });

        $runtime  = new ClientRuntime($this->transport, $this->clock, new Logger('localhost', 1883, 'reconnect-client'));
        $settings = (new ConnectionSettings())
            ->setKeepAliveInterval(10)
            ->setMaxReconnectAttempts(3)
            ->setDelayBetweenReconnectAttempts(250);

        $runtime->setSettings($settings);
        $runtime->setReconnectHandler(function () use ($runtime): void {
            $runtime->openTransport();
            $runtime->writeToSocket(Mqtt5Wire::connect('reconnect-client', cleanStart: false));
        });

        $runtime->reconnect();

        $this->assertSame(3, $this->transport->connectAttempts);
        $this->assertSame([250000, 250000], $this->clock->sleeps);
        $this->assertSame(1, $this->peer->connectionCount());
        $this->assertSame([Mqtt5Wire::CONNECT], $this->peer->receivedTypes());

        $connack = Mqtt5Wire::decodeConnack($runtime->readFromSocket(8192));

        $this->assertTrue($connack['sessionPresent']);
        $this->assertSame(0, $connack['reasonCode']);
    }

    public function testDropConnectionAfterPacketsTriggersEofAfterQueuedResponse(): void
    {
        $this->peer->dropConnectionAfter(1);

        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('dropped-client'));

        $connack = Mqtt5Wire::decodeConnack($this->drain());

        $this->assertSame(0, $connack['reasonCode']);
        $this->assertFalse($this->transport->isConnected());

        $this->expectException(DataTransferException::class);

        $this->transport->read(8192);
    }

    public function testBlockingReadWithoutDataThrowsWhileNonBlockingReadReturnsEmpty(): void
    {
        $this->connect();

        $this->assertSame('', $this->transport->read(8192, true));

        $this->expectException(DataTransferException::class);

        $this->transport->read(8192);
    }

    public function testBlockingReadCanReturnEmptyWhenConfigured(): void
    {
        $this->transport->throwOnBlockingReadWhenEmpty = false;

        $this->connect();

        $this->assertSame('', $this->transport->read(8192));
    }

    public function testKeepAlivePingUsesFakeClockWithoutRealSleep(): void
    {
        $runtime  = new ClientRuntime($this->transport, $this->clock, new Logger('localhost', 1883, 'ping-client'));
        $settings = (new ConnectionSettings())->setKeepAliveInterval(10);

        $runtime->setSettings($settings);
        $runtime->openTransport();
        $runtime->writeToSocket(Mqtt5Wire::connect('ping-client'));
        $runtime->readFromSocket(8192);
        $runtime->markConnected();

        $startedAt = microtime(true);

        $this->assertFalse($runtime->getPingTimer()->shouldSendPing());

        $this->clock->advance(10);

        $this->assertTrue($runtime->getPingTimer()->shouldSendPing());

        $runtime->writeToSocket(Mqtt5Wire::pingreq());

        $this->assertSame(Mqtt5Wire::pingresp(), $runtime->readFromSocket(8192));
        $this->assertSame([], $this->clock->sleeps);
        $this->assertLessThan(1.0, microtime(true) - $startedAt);
    }

    public function testHandlerReturningFalseSuppressesDefaultResponse(): void
    {
        $this->peer->on(Mqtt5Wire::PUBLISH, static fn (): bool => false);

        $this->connect();
        $this->transport->write(Mqtt5Wire::connect('publisher'));
        $this->drain();

        $this->transport->write(Mqtt5Wire::publish('a/b', 'payload', qos: 1, packetId: 1));

        $this->assertSame('', $this->drain());
        $this->assertSame([Mqtt5Wire::CONNECT, Mqtt5Wire::PUBLISH], $this->peer->receivedTypes());
        $this->assertSame([Mqtt5Wire::CONNACK], $this->peer->sentTypes());
    }

    public function testTransportWriteAfterPeerCloseThrows(): void
    {
        $this->connect();
        $this->peer->dropConnection();

        $this->expectException(DataTransferException::class);

        $this->transport->write(Mqtt5Wire::pingreq());
    }

    public function testConnectionSettingsAreCapturedOnConnect(): void
    {
        $settings = (new ConnectionSettings())->setKeepAliveInterval(15);

        $this->transport->connect($settings);

        $this->assertSame($settings, $this->transport->settings);
        $this->assertSame(1, $this->transport->connectAttempts);
        $this->assertTrue($this->transport->isConnected());
    }

    private function connect(): void
    {
        $this->transport->connect((new ConnectionSettings())->setKeepAliveInterval(10));
    }

    private function drain(): string
    {
        $data = '';

        while (($chunk = $this->transport->read(8192, true)) !== '') {
            $data .= $chunk;
        }

        return $data;
    }
}
