<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\AcknowledgementHandle;
use PhpMqtt\Client\AcknowledgementResult;
use PhpMqtt\Client\ConnectionInfo;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Contracts\MqttClient;
use PhpMqtt\Client\DisconnectOptions;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\Mqtt5ProtocolVersion;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\RetainHandling;
use PhpMqtt\Client\ServerDisconnect;
use PhpMqtt\Client\SubscribeOptions;
use PhpMqtt\Client\SubscriptionOptions;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Fakes\FakeProtocolDriver;
use Tests\Fakes\FakeTransport;
use Tests\Harness\FakePeerTransport;
use Tests\Harness\Mqtt5Wire;
use Tests\Harness\ScriptedPeer;

/**
 * Tests the public Mqtt5Client skeleton and its delegation to the protocol driver seam.
 *
 * @package Tests\Unit\Mqtt5
 */
class Mqtt5ClientTest extends TestCase
{
    private FakeTransport $transport;
    private FakeProtocolDriver $driver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transport = new FakeTransport();
        $this->driver    = new FakeProtocolDriver();
    }

    public function testClientImplementsSharedContractAndExposesBasicProperties(): void
    {
        $client = $this->createClient();

        $this->assertInstanceOf(MqttClient::class, $client);
        $this->assertSame('localhost', $client->getHost());
        $this->assertSame(1883, $client->getPort());
        $this->assertSame('test-client', $client->getClientId());
        $this->assertSame(Mqtt5ProtocolVersion::MQTT_5_0, $client->getProtocolVersion());
        $this->assertFalse($client->isConnected());
        $this->assertSame(0, $client->getReceivedBytes());
        $this->assertSame(0, $client->getSentBytes());
        $this->assertNull($client->getConnectionInfo());
    }

    public function testIdleLoopReadsAPacketArrivingDuringTheWait(): void
    {
        $clock = new FakeClock();
        $client = new Mqtt5Client(Endpoint::createTcp('localhost', 1883), 'test', transport: $this->transport, clock: $clock);
        $this->transport->reads = str_split(Mqtt5Wire::connack());
        $client->connect();

        $this->transport->readiness = true;
        $this->transport->reads = ['', Mqtt5Wire::publish('events/a', 'early', 1, packetId: 57)];
        $client->loopOnce(0.0, true, 5000);

        $this->assertSame([], $clock->sleeps);
        $this->assertSame(57, Mqtt5Wire::decodeAck($this->transport->written[1])['packetId']);
    }

    public function testIdleLoopOnlySleepsWhenTheTransportCannotWait(): void
    {
        $clock = new FakeClock();
        $client = new Mqtt5Client(Endpoint::createTcp('localhost', 1883), 'test', transport: $this->transport, clock: $clock);
        $this->transport->reads = str_split(Mqtt5Wire::connack());
        $client->connect();

        $this->transport->readiness = false;
        $client->loopOnce(0.0, true, 5000);
        $this->assertSame([], $clock->sleeps);

        $this->transport->readiness = null;
        $client->loopOnce(0.0, true, 5000);
        $this->assertSame([5000], $clock->sleeps);
    }

    public function testConnectWithoutExplicitDriverUsesDefaultMqtt5Driver(): void
    {
        $peer = new ScriptedPeer();
        $peer->connackProperties = ['serverKeepAlive' => 7];

        $transport = new FakePeerTransport($peer);
        $client    = new Mqtt5Client(Endpoint::createTcp('localhost', 1883), 'test-client', transport: $transport, clock: new FakeClock());

        $client->connect();

        $this->assertTrue($client->isConnected());
        $this->assertNotNull($client->getConnectionInfo());
        $this->assertSame(7, $client->getConnectionInfo()->serverKeepAlive);
        $this->assertSame([Mqtt5Wire::CONNECT], $peer->receivedTypes());
    }

    public function testConnectDelegatesToDriverAndStoresNegotiatedConnectionInfo(): void
    {
        $info                     = new ConnectionInfo(true, ReasonCode::SUCCESS, 'assigned-client');
        $this->driver->connectionInfo = $info;
        $client                   = $this->createClient();

        $settings = (new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(true, 120));
        $client->connect($settings);

        $this->assertSame(['connect'], $this->driver->calls);
        $this->assertTrue($this->transport->connected);
        $this->assertTrue($client->isConnected());
        $this->assertSame($info, $client->getConnectionInfo());
        $this->assertNotNull($this->driver->lastConnectionOptions);
        $this->assertTrue($this->driver->lastConnectionOptions->cleanStart);
        $this->assertSame(120, $this->driver->lastConnectionOptions->sessionExpiryInterval);
    }

    public function testConnectMapsLegacyCleanSessionWhenNoMqtt5OptionsAreGiven(): void
    {
        $client = $this->createClient();

        $client->connect(null, true);

        $this->assertNotNull($this->driver->lastConnectionOptions);
        $this->assertTrue($this->driver->lastConnectionOptions->cleanStart);
        $this->assertSame(0, $this->driver->lastConnectionOptions->sessionExpiryInterval);
    }

    public function testConnectWithoutLegacyCleanSessionUsesSpecCleanStartDefault(): void
    {
        $client = $this->createClient();

        $client->connect();

        $this->assertNotNull($this->driver->lastConnectionOptions);
        $this->assertFalse($this->driver->lastConnectionOptions->cleanStart);
    }

    public function testPublishWithOptionsReturnsHandleAndRegistersCompletionCallback(): void
    {
        $client = $this->createClient();
        $client->connect();

        $this->driver->publishHandle = new AcknowledgementHandle(9, MessageType::PUBLISH_ACKNOWLEDGEMENT);
        $events                      = [];
        $options                     = new PublishOptions(contentType: 'text/plain', topicAlias: 2);

        $handle = $client->publishWithOptions('events/topic', 'payload', 1, true, $options, static function (AcknowledgementResult $result) use (&$events): void {
            $events[] = $result->reasonCode->name;
        });

        $this->assertSame($this->driver->publishHandle, $handle);
        $this->assertSame(['connect', 'publish'], $this->driver->calls);
        $this->assertSame($options, $this->driver->lastPublishOptions);
        $this->assertSame([], $events);

        $this->driver->publishHandle->settle(new AcknowledgementResult(ReasonCode::SUCCESS, packetId: 9));

        $this->assertSame(['SUCCESS'], $events);
    }

    public function testPublishContractMethodReturnsVoidAndDelegates(): void
    {
        $client = $this->createClient();
        $client->connect();

        $this->assertNull($client->publish('events/topic', 'payload', 1, false));
        $this->assertSame(['connect', 'publish'], $this->driver->calls);
        $this->assertNull($this->driver->lastPublishOptions);
    }

    public function testPublishWithOptionsRejectsInvalidQos(): void
    {
        $client = $this->createClient();
        $client->connect();

        $this->expectException(\InvalidArgumentException::class);

        $client->publishWithOptions('events/topic', 'payload', 3);
    }

    public function testSubscribeContractMethodBuildsSubscribeOptions(): void
    {
        $client = $this->createClient();
        $client->connect();

        $callback = static function (): void {
            // Intentionally empty callback.
        };

        $client->subscribe('events/+/temperature', $callback, 2);

        $this->assertSame(['connect', 'subscribe'], $this->driver->calls);
        $this->assertNotNull($this->driver->lastSubscribeOptions);
        $this->assertSame(1, $this->driver->lastSubscribeOptions->count());
        $this->assertSame('events/+/temperature', $this->driver->lastSubscribeOptions->subscriptions[0]->topicFilter);
        $this->assertSame(2, $this->driver->lastSubscribeOptions->subscriptions[0]->qualityOfService);
        $this->assertSame($callback, $this->driver->lastSubscribeOptions->subscriptions[0]->callback);
    }

    public function testSubscribeWithOptionsDelegatesAndRegistersCompletionCallback(): void
    {
        $client = $this->createClient();
        $client->connect();

        $this->driver->subscribeHandle = new AcknowledgementHandle(11, MessageType::SUBSCRIBE_ACKNOWLEDGEMENT);
        $options                       = SubscribeOptions::single(new SubscriptionOptions('events/#', 1, true, true, RetainHandling::DO_NOT_SEND, 10));
        $received                      = [];

        $handle = $client->subscribeWithOptions($options, static function (AcknowledgementResult $result) use (&$received): void {
            $received[] = $result->reasonCode->name;
        });

        $this->assertSame($this->driver->subscribeHandle, $handle);
        $this->assertSame($options, $this->driver->lastSubscribeOptions);

        $this->driver->subscribeHandle->settle(new AcknowledgementResult(ReasonCode::GRANTED_QOS_1, packetId: 11));

        $this->assertSame(['GRANTED_QOS_1'], $received);
    }

    public function testUnsubscribeDelegatesTopicFilters(): void
    {
        $client = $this->createClient();
        $client->connect();

        $this->clientUnsubscribe($client);

        $this->assertSame(['connect', 'unsubscribe'], $this->driver->calls);
        $this->assertSame(['events/+/temperature'], $this->driver->lastUnsubscribeTopicFilters);
    }

    public function testUnsubscribeWithOptionsRejectsEmptyTopicFilterList(): void
    {
        $client = $this->createClient();
        $client->connect();

        $this->expectException(\InvalidArgumentException::class);

        $client->unsubscribeWithOptions(new \PhpMqtt\Client\UnsubscribeOptions([]));
    }

    public function testUnsubscribeWithOptionsRegistersCompletionCallback(): void
    {
        $client = $this->createClient();
        $client->connect();

        $this->driver->unsubscribeHandle = new AcknowledgementHandle(12, MessageType::UNSUBSCRIBE_ACKNOWLEDGEMENT);
        $received                        = [];

        $handle = $client->unsubscribeWithOptions(new \PhpMqtt\Client\UnsubscribeOptions(['events/#']), static function (AcknowledgementResult $result) use (&$received): void {
            $received[] = $result->reasonCode->name;
        });

        $this->assertSame($this->driver->unsubscribeHandle, $handle);

        $this->driver->unsubscribeHandle->settle(new AcknowledgementResult(ReasonCode::SUCCESS, packetId: 12));

        $this->assertSame(['SUCCESS'], $received);
    }

    public function testDisconnectWithOptionsDelegatesAndClosesTransport(): void
    {
        $client = $this->createClient();
        $client->connect();

        $options = new DisconnectOptions(ReasonCode::DISCONNECT_WITH_WILL_MESSAGE, 60, 'bye');
        $client->disconnectWithOptions($options);

        $this->assertSame(['connect', 'disconnect'], $this->driver->calls);
        $this->assertSame($options, $this->driver->lastDisconnectOptions);
        $this->assertTrue($this->driver->disconnectCalled);
        $this->assertFalse($client->isConnected());
    }

    public function testLoopOnceDelegatesToDriver(): void
    {
        $client = $this->createClient();
        $client->connect();

        $client->loopOnce(0.0, true, 100);

        $this->assertSame(['connect', 'loopOnce'], $this->driver->calls);
        $this->assertSame(1, $this->driver->loopOnceCalls);
    }

    public function testLoopExitsWhenInterrupted(): void
    {
        $client = $this->createClient();
        $client->connect();

        $client->registerLoopEventHandler(static function () use ($client): void {
            $client->interrupt();
        });

        $client->loop(false);

        $this->assertGreaterThanOrEqual(1, $this->driver->loopOnceCalls);
    }

    public function testHookRegistrationReturnsStaticAndUsesRuntime(): void
    {
        $client = $this->createClient();

        $this->assertSame($client, $client->registerLoopEventHandler(static function (): void {
            // Intentionally empty callback.
        }));
        $this->assertSame($client, $client->registerPublishEventHandler(static function (): void {
            // Intentionally empty callback.
        }));
        $this->assertSame($client, $client->registerMessageReceivedEventHandler(static function (): void {
            // Intentionally empty callback.
        }));
        $this->assertSame($client, $client->registerConnectedEventHandler(static function (): void {
            // Intentionally empty callback.
        }));
        $this->assertSame($client, $client->unregisterLoopEventHandler());
    }

    public function testProtocolOperationsRequireActiveConnection(): void
    {
        $client = $this->createClient();

        $this->expectException(\PhpMqtt\Client\Exceptions\ClientNotConnectedToBrokerException::class);

        $client->publish('events/topic', 'payload');
    }

    public function testSetAuthenticationHandlerDelegatesToDriver(): void
    {
        $client  = $this->createClient();
        $handler = static fn (): ?string => 'data';

        $this->assertSame($client, $client->setAuthenticationHandler($handler));
        $this->assertSame(['setAuthenticationHandler'], $this->driver->calls);
        $this->assertSame($handler, $this->driver->authenticationHandler);
    }

    public function testReauthenticateDelegatesToDriver(): void
    {
        $client = $this->createClient();
        $client->connect();

        $client->reauthenticate();

        $this->assertSame(['connect', 'reauthenticate'], $this->driver->calls);
        $this->assertTrue($this->driver->reauthenticateCalled);
        $this->assertTrue($client->isConnected());
    }

    public function testGetLastServerDisconnectDelegatesToDriver(): void
    {
        $client = $this->createClient();
        $disconnect = new ServerDisconnect(ReasonCode::SERVER_SHUTTING_DOWN, reasonString: 'maintenance');
        $this->driver->lastServerDisconnect = $disconnect;

        $this->assertSame($disconnect, $client->getLastServerDisconnect());
    }

    public function testServerDisconnectHookRegistrationReturnsStatic(): void
    {
        $client = $this->createClient();

        $this->assertSame($client, $client->registerServerDisconnectEventHandler(static function (): void {
            // Intentionally empty callback.
        }));
        $this->assertSame($client, $client->unregisterServerDisconnectEventHandler());
    }

    private function createClient(): Mqtt5Client
    {
        return new Mqtt5Client(
            Endpoint::createTcp('localhost', 1883),
            'test-client',
            Mqtt5ProtocolVersion::MQTT_5_0,
            transport: $this->transport,
            clock: new FakeClock(),
            driver: $this->driver
        );
    }

    private function clientUnsubscribe(Mqtt5Client $client): void
    {
        $client->unsubscribe('events/+/temperature');
    }
}
