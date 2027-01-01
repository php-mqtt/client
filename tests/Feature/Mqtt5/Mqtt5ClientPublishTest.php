<?php

declare(strict_types=1);

namespace Tests\Feature\Mqtt5;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\AcknowledgementHandle;
use PhpMqtt\Client\AcknowledgementResult;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\OutboundTopicAliasPolicy;
use PhpMqtt\Client\PayloadFormatIndicator;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\UserProperty;
use Tests\Harness\BrokerConnection;
use Tests\Harness\Mqtt5Wire;
use Tests\TestCase;

/**
 * MQTT 5 client publish integration tests against a real Mosquitto 2.x broker.
 *
 * @package Tests\Feature\Mqtt5
 */
class Mqtt5ClientPublishTest extends TestCase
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

    public function testClientPublishesQoS0WithProperties(): void
    {
        $topic = $this->uniqueTopic('qos0');

        $subscriber = $this->openConnection();
        $this->connectRawClient($subscriber, $this->uniqueClientId('mqtt5-qos0-sub'));
        $subscriber->send(Mqtt5Wire::subscribe(1, [[$topic, Mqtt5Wire::subscriptionOptions(0)]]));
        $this->assertSame([0x00], Mqtt5Wire::decodeSuback($subscriber->readPacket())['reasonCodes']);

        $client = $this->createClient('mqtt5-qos0-pub');
        $client->connect((new ConnectionSettings())
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true)));

        $options = new PublishOptions(
            PayloadFormatIndicator::UTF8,
            60,
            'text/plain',
            'responses/topic',
            "\x01\x02corr",
            [new UserProperty('trace', 'abc')]
        );

        $this->assertNull($client->publishWithOptions($topic, 'hello', 0, false, $options));

        $incoming = Mqtt5Wire::decodePublish($subscriber->readPacket());

        $this->assertSame($topic, $incoming['topic']);
        $this->assertSame('hello', $incoming['payload']);
        $this->assertSame(0, $incoming['qos']);
        $this->assertSame(PayloadFormatIndicator::UTF8->value, $incoming['properties']['payloadFormatIndicator']);
        $this->assertSame('text/plain', $incoming['properties']['contentType']);
        $this->assertSame('responses/topic', $incoming['properties']['responseTopic']);
        $this->assertSame("\x01\x02corr", $incoming['properties']['correlationData']);
        $this->assertSame([['trace', 'abc']], $incoming['properties']['userProperty']);

        $client->disconnect();
    }

    public function testClientPublishesQoS1AndSettlesAcknowledgement(): void
    {
        $topic = $this->uniqueTopic('qos1');

        $subscriber = $this->openConnection();
        $this->connectRawClient($subscriber, $this->uniqueClientId('mqtt5-qos1-sub'));
        $subscriber->send(Mqtt5Wire::subscribe(1, [[$topic, Mqtt5Wire::subscriptionOptions(1)]]));
        $this->assertSame([0x01], Mqtt5Wire::decodeSuback($subscriber->readPacket())['reasonCodes']);

        $client = $this->createClient('mqtt5-qos1-pub');
        $client->connect((new ConnectionSettings())
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true)));

        $results = [];
        $handle  = $client->publishWithOptions(
            $topic,
            'hello qos1',
            1,
            false,
            new PublishOptions(contentType: 'text/plain'),
            static function (AcknowledgementResult $result) use (&$results): void {
                $results[] = $result;
            }
        );

        $this->assertNotNull($handle);
        $this->waitForAcknowledgement($client, $handle);

        $this->assertTrue($handle->isSettled());
        $this->assertCount(1, $results);
        $this->assertSame(ReasonCode::SUCCESS, $results[0]->reasonCode);
        $this->assertTrue($results[0]->isSuccess());

        $incoming = Mqtt5Wire::decodePublish($subscriber->readPacket());

        $this->assertSame($topic, $incoming['topic']);
        $this->assertSame('hello qos1', $incoming['payload']);
        $this->assertSame(1, $incoming['qos']);
        $this->assertNotNull($incoming['packetId']);
        $this->assertSame('text/plain', $incoming['properties']['contentType']);

        $subscriber->send(Mqtt5Wire::puback((int) $incoming['packetId']));

        $client->disconnect();
    }

    public function testClientCompressesRepeatedPublishesWithAutomaticTopicAliases(): void
    {
        $topic = $this->uniqueTopic('alias-compression');

        $subscriber = $this->openConnection();
        $this->connectRawClient($subscriber, $this->uniqueClientId('mqtt5-alias-sub'));
        $subscriber->send(Mqtt5Wire::subscribe(1, [[$topic, Mqtt5Wire::subscriptionOptions(0)]]));
        $this->assertSame([0x00], Mqtt5Wire::decodeSuback($subscriber->readPacket())['reasonCodes']);

        $client = $this->createClient('mqtt5-alias-pub');
        $client->connect((new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(
            cleanStart: true,
            outboundTopicAliasPolicy: new OutboundTopicAliasPolicy()
        )));

        if (($client->getConnectionInfo()?->topicAliasMaximum ?? 0) < 1) {
            $client->disconnect();
            $this->markTestSkipped('The broker does not advertise any outbound topic alias capacity.');
        }

        $first  = $client->publishWithOptions($topic, 'first', qualityOfService: 1);
        $second = $client->publishWithOptions($topic, 'second', qualityOfService: 1);

        $this->assertNotNull($first);
        $this->assertNotNull($second);

        $this->waitForAcknowledgement($client, $first);
        $this->waitForAcknowledgement($client, $second);

        $incomingFirst  = Mqtt5Wire::decodePublish($subscriber->readPacket());
        $incomingSecond = Mqtt5Wire::decodePublish($subscriber->readPacket());

        $this->assertSame($topic, $incomingFirst['topic']);
        $this->assertSame('first', $incomingFirst['payload']);
        $this->assertSame($topic, $incomingSecond['topic']);
        $this->assertSame('second', $incomingSecond['payload']);

        $client->disconnect();
    }

    public function testClientPublishesQoS2AndCompletesPubRecPubRelPubCompFlow(): void
    {
        $topic = $this->uniqueTopic('qos2');

        $client = $this->createClient('mqtt5-qos2-pub');
        $client->connect((new ConnectionSettings())
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true)));

        $handle = $client->publishWithOptions($topic, 'hello qos2', 2, false, new PublishOptions(contentType: 'text/plain'));

        $this->assertNotNull($handle);
        $this->waitForAcknowledgement($client, $handle);

        $this->assertTrue($handle->isSettled());
        $this->assertSame(ReasonCode::SUCCESS, $handle->getResult()?->reasonCode);

        $client->disconnect();
    }

    private function createClient(string $clientId): Mqtt5Client
    {
        return new Mqtt5Client(Endpoint::createTcp($this->mqttBrokerHost, $this->mqttBrokerPort), $this->uniqueClientId($clientId));
    }

    private function waitForAcknowledgement(Mqtt5Client $client, AcknowledgementHandle $handle, float $timeout = 3.0): void
    {
        $deadline = microtime(true) + $timeout;

        while (!$handle->isSettled() && microtime(true) < $deadline) {
            $client->loopOnce(0.0, true, 10_000);
        }

        $this->assertTrue($handle->isSettled(), 'The broker acknowledgement was not received in time.');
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
