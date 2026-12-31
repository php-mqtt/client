<?php

declare(strict_types=1);

namespace Tests\Feature\Mqtt5;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\AcknowledgementHandle;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\ReasonCode;
use Tests\Harness\BrokerConnection;
use Tests\Harness\Mqtt5Wire;
use Tests\TestCase;

/**
 * MQTT 5 client flow-control, packet-size, topic-alias and message-expiry integration tests
 * against a real Mosquitto 2.x broker.
 *
 * @package Tests\Feature\Mqtt5
 */
class Mqtt5ClientLimitsTest extends TestCase
{
    /** @var BrokerConnection[] */
    private array $connections = [];

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            $connection->close();
        }

        $this->connections = [];

        parent::tearDown();
    }

    public function testClientPublishesWithTopicAliasAgainstMosquitto(): void
    {
        $topic = $this->uniqueTopic('alias');

        $subscriber = $this->openConnection();
        $this->connectRawClient($subscriber, $this->uniqueClientId('mqtt5-alias-sub'));
        $subscriber->send(Mqtt5Wire::subscribe(1, [[$topic, Mqtt5Wire::subscriptionOptions(0)]]));
        $this->assertSame([0x00], Mqtt5Wire::decodeSuback($subscriber->readPacket())['reasonCodes']);

        $client = $this->createClient('mqtt5-alias-pub');
        $client->connect((new ConnectionSettings())
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true)));

        $info          = $client->getConnectionInfo();
        $aliasMaximum  = $info?->topicAliasMaximum ?? 0;
        $this->assertGreaterThanOrEqual(1, $aliasMaximum);

        $this->assertNull($client->publishWithOptions($topic, 'first', 0, false, new PublishOptions(topicAlias: 1)));
        $this->assertNull($client->publishWithOptions($topic, 'second', 0, false, new PublishOptions(topicAlias: 1)));

        $first  = Mqtt5Wire::decodePublish($subscriber->readPacket());
        $second = Mqtt5Wire::decodePublish($subscriber->readPacket());

        $this->assertSame($topic, $first['topic']);
        $this->assertSame('first', $first['payload']);
        $this->assertSame($topic, $second['topic']);
        $this->assertSame('second', $second['payload']);

        try {
            $client->publishWithOptions($topic, 'over limit', 0, false, new PublishOptions(topicAlias: $aliasMaximum + 1));
            $this->fail('Expected a protocol violation exception.');
        } catch (ProtocolViolationException) {
            $this->assertTrue($client->isConnected());
        }

        $client->disconnect();
    }

    public function testClientRespectsBrokerReceiveMaximumWhenPublishingBurst(): void
    {
        $topic = $this->uniqueTopic('quota');

        $subscriber = $this->openConnection();
        $this->connectRawClient($subscriber, $this->uniqueClientId('mqtt5-quota-sub'));
        $subscriber->send(Mqtt5Wire::subscribe(1, [[$topic, Mqtt5Wire::subscriptionOptions(0)]]));
        $this->assertSame([0x00], Mqtt5Wire::decodeSuback($subscriber->readPacket())['reasonCodes']);

        $client = $this->createClient('mqtt5-quota-pub');
        $client->connect((new ConnectionSettings())
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true)));

        $receiveMaximum = $client->getConnectionInfo()?->receiveMaximum ?? 65535;
        $this->assertGreaterThanOrEqual(1, $receiveMaximum);

        $total   = min($receiveMaximum + 5, 100);
        $handles = [];

        for ($index = 0; $index < $total; $index++) {
            $handle = $client->publishWithOptions($topic, 'message-' . $index, 1);
            $this->assertNotNull($handle);
            $handles[] = $handle;
        }

        $this->waitForAcknowledgements($client, $handles);

        foreach ($handles as $handle) {
            $this->assertTrue($handle->isSettled());
            $this->assertSame(ReasonCode::SUCCESS, $handle->getResult()?->reasonCode);
        }

        $received = [];

        for ($index = 0; $index < $total; $index++) {
            $incoming    = Mqtt5Wire::decodePublish($subscriber->readPacket());
            $received[]  = $incoming['payload'];
            $this->assertSame($topic, $incoming['topic']);
        }

        sort($received);

        $expected = [];

        for ($index = 0; $index < $total; $index++) {
            $expected[] = 'message-' . $index;
        }

        sort($expected);

        $this->assertSame($expected, $received);

        $client->disconnect();
    }

    public function testClientPublishesMessageExpiryIntervalAgainstMosquitto(): void
    {
        $topic = $this->uniqueTopic('expiry');

        $subscriber = $this->openConnection();
        $this->connectRawClient($subscriber, $this->uniqueClientId('mqtt5-expiry-sub'));
        $subscriber->send(Mqtt5Wire::subscribe(1, [[$topic, Mqtt5Wire::subscriptionOptions(0)]]));
        $this->assertSame([0x00], Mqtt5Wire::decodeSuback($subscriber->readPacket())['reasonCodes']);

        $client = $this->createClient('mqtt5-expiry-pub');
        $client->connect((new ConnectionSettings())
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true)));

        $handle = $client->publishWithOptions($topic, 'expiring', 1, false, new PublishOptions(messageExpiryInterval: 30));
        $this->assertNotNull($handle);

        $this->waitForAcknowledgements($client, [$handle]);

        $incoming = Mqtt5Wire::decodePublish($subscriber->readPacket());

        $this->assertSame($topic, $incoming['topic']);
        $this->assertSame('expiring', $incoming['payload']);
        $this->assertArrayHasKey('messageExpiryInterval', $incoming['properties']);
        $this->assertGreaterThanOrEqual(1, $incoming['properties']['messageExpiryInterval']);
        $this->assertLessThanOrEqual(30, $incoming['properties']['messageExpiryInterval']);

        $client->disconnect();
    }

    public function testClientRejectsOutboundPublishExceedingBrokerMaximumPacketSize(): void
    {
        $client = $this->createClient('mqtt5-packet-size');
        $client->connect((new ConnectionSettings())
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true)));

        $maximum = $client->getConnectionInfo()?->maximumPacketSize ?? 268_435_455;

        $this->assertGreaterThan(0, $maximum);

        try {
            $client->publishWithOptions('oversized/topic', str_repeat('x', $maximum), 0);
            $this->fail('Expected a protocol violation exception.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('maximum packet size', $e->getMessage());
        }

        $this->assertTrue($client->isConnected());

        $client->disconnect();
    }

    private function createClient(string $clientId): Mqtt5Client
    {
        return new Mqtt5Client(Endpoint::createTcp($this->mqttBrokerHost, $this->mqttBrokerPort), $this->uniqueClientId($clientId));
    }

    /**
     * @param AcknowledgementHandle[] $handles
     */
    private function waitForAcknowledgements(Mqtt5Client $client, array $handles, float $timeout = 5.0): void
    {
        $deadline = microtime(true) + $timeout;

        while (microtime(true) < $deadline) {
            $pending = false;

            foreach ($handles as $handle) {
                if (!$handle->isSettled()) {
                    $pending = true;
                    break;
                }
            }

            if (!$pending) {
                return;
            }

            $client->loopOnce(0.0, true, 1_000);
        }

        foreach ($handles as $handle) {
            $this->assertTrue($handle->isSettled(), 'The broker acknowledgement was not received in time.');
        }
    }

    private function openConnection(?int $port = null): BrokerConnection
    {
        $connection = new BrokerConnection($this->mqttBrokerHost, $port ?? $this->mqttBrokerPort);
        $connection->open();

        $this->connections[] = $connection;

        return $connection;
    }

    private function connectRawClient(BrokerConnection $connection, string $clientId): array
    {
        $connection->send(Mqtt5Wire::connect($clientId, cleanStart: true, keepAlive: 60));

        return Mqtt5Wire::decodeConnack($connection->readPacket());
    }
}
