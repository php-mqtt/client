<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\Exceptions\MqttClientException;
use PhpMqtt\Client\Message;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\MqttClient;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PhpMqtt\Client\Subscription;
use PHPUnit\Framework\TestCase;

class ManualAcknowledgementTest extends TestCase
{
    private AcknowledgementClient $client;
    private Message $message;

    protected function setUp(): void
    {
        $repository = new MemoryRepository();
        $this->client = new AcknowledgementClient('localhost', 1883, 'test', MqttClient::MQTT_3_1_1, $repository);
        $repository->addSubscription(new Subscription('events', 1, function () {
            $this->client->events[] = 'subscriber';
        }));
        $this->client->connect();
        $this->message = (new Message(MessageType::PUBLISH(), 1))->setMessageId(7)->setTopic('events')->setContent('data');
    }

    public function testDefaultOrder(): void
    {
        $this->client->receive($this->message);
        $this->assertSame(['40020007', 'subscriber'], $this->client->events);
    }

    public function testAcknowledgementIsSentOnceAfterHandlerReturns(): void
    {
        $this->client->setManualAcknowledgementHandler(function ($topic, $payload, $retained, $ack) {
            $this->client->events[] = [$topic, $payload, $retained];
            $ack();
            $ack();
            $this->client->events[] = 'committed';
        });
        $this->client->receive($this->message);
        $this->assertSame([['events', 'data', false], 'committed', '40020007', 'subscriber'], $this->client->events);
    }

    public function testMissingAcknowledgementClosesConnection(): void
    {
        $this->client->setManualAcknowledgementHandler(static fn () => null);
        try {
            $this->client->receive($this->message);
            $this->fail('Expected missing acknowledgement to interrupt delivery.');
        } catch (MqttClientException $e) {
            $this->assertFalse($this->client->isConnected());
            $this->assertSame([], $this->client->events);
        }
    }

    public function testFailureDoesNotAcknowledgeEvenAfterCallingAck(): void
    {
        $this->client->setManualAcknowledgementHandler(function ($topic, $payload, $retained, $ack) {
            $ack();
            throw new \RuntimeException('commit failed');
        });
        $this->expectException(\RuntimeException::class);
        try {
            $this->client->receive($this->message);
        } finally {
            $this->assertFalse($this->client->isConnected());
            $this->assertSame([], $this->client->events);
        }
    }

    public function testHandlerCannotAcknowledgeASecondPublishFirst(): void
    {
        $this->client->setManualAcknowledgementHandler(fn () => $this->client->loopOnce(microtime(true)));
        $this->expectException(MqttClientException::class);
        $this->expectExceptionMessage('Cannot run the loop');
        $this->client->receive($this->message);
    }

    public function testOtherDeliveryLevelsBypassHandler(): void
    {
        $this->client->setManualAcknowledgementHandler(static fn () => null);
        $this->client->receive((new Message(MessageType::PUBLISH(), 0))->setTopic('events')->setContent('zero'));
        $this->client->receive((new Message(MessageType::PUBLISH(), 2))->setMessageId(8)->setTopic('events')->setContent('two'));
        $this->assertSame(['subscriber', '50020008'], $this->client->events);
    }
}

class AcknowledgementClient extends MqttClient
{
    public array $events = [];

    protected function establishSocketConnection(): void
    {
        $this->socket = fopen('php://temp', 'w+');
    }

    protected function performConnectionHandshake(bool $useCleanSession = false): void
    {
    }

    protected function writeToSocket(string $data, ?int $length = null): void
    {
        $this->events[] = bin2hex($data);
    }

    public function receive(Message $message): void
    {
        $this->handleMessage($message);
    }
}
