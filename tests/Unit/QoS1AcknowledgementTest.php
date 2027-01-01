<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Message;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PhpMqtt\Client\Subscription;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Fakes\FakeTransport;

/**
 * Tests that QoS 1 messages are delivered before they are acknowledged.
 *
 * @package Tests\Unit
 */
class QoS1AcknowledgementTest extends TestCase
{
    private MemoryRepository $repository;
    private QoS1AcknowledgementTestClient $client;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repository = new MemoryRepository();
        $this->client     = new QoS1AcknowledgementTestClient($this->repository);
        $this->client->connect();
    }

    protected function tearDown(): void
    {
        $this->client->closeTestSocket();

        parent::tearDown();
    }

    public function testInvalidQoSDoesNotQueueOrSendPackets(): void
    {
        foreach ([-1, 3, 4] as $qos) {
            foreach (['publish', 'subscribe'] as $method) {
                try {
                    if ($method === 'publish') {
                        $this->client->publish('events', 'value', $qos);
                    } else {
                        $this->client->subscribe('events', null, $qos);
                    }
                    $this->fail('Expected invalid QoS to be rejected.');
                } catch (\InvalidArgumentException $exception) {
                    $this->assertStringContainsString('QoS', $exception->getMessage());
                }
            }
        }

        $this->assertSame([], $this->client->events);
        $this->assertSame(0, $this->repository->countPendingOutgoing());
    }

    public function testPublishBeforeSubackReachesThePendingSubscriptionBeforePuback(): void
    {
        $client = $this->client;
        $client->subscribe('events/+', function ($topic, $message, $retained, $wildcards) use ($client): void {
            $client->events[] = [$message, $wildcards];
        }, 1);
        $client->events = [];

        $client->receivePublish($this->qos1Publish(7, 'events/data', 'first'));
        $this->assertSame(0, $this->repository->countSubscriptions());
        $client->receivePublish((new Message(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT))
            ->setMessageId(1)->setAcknowledgedQualityOfServices([1]));
        $client->receivePublish($this->qos1Publish(8, 'events/data', 'second'));

        $this->assertSame([['first', ['data']], '40020007', ['second', ['data']], '40020008'], $client->events);
    }

    public function testPendingSubscriptionDoesNotDuplicateAnActiveMatchOrSurviveRejection(): void
    {
        $client = $this->client;
        $this->client->seedSubscription(new Subscription('events/data', 1, function () use ($client): void {
            $client->events[] = 'active';
        }));
        $client->subscribe('events/#', function () use ($client): void {
            $client->events[] = 'pending';
        }, 1);
        $client->events = [];
        $client->receivePublish($this->qos1Publish(7, 'events/data', 'first'));
        $client->receivePublish((new Message(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT))
            ->setMessageId(1)->setAcknowledgedQualityOfServices([128]));
        $client->receivePublish($this->qos1Publish(8, 'events/other', 'second'));

        $this->assertSame(['active', '40020007', '40020008'], $client->events);
    }

    public function testQoS1AcknowledgesAfterAllMatchingSubscriptionsAndHooks(): void
    {
        $client = $this->client;

        $this->client->seedSubscription(new Subscription('events/+', 1, function (string $topic, string $message, bool $retained, array $wildcards) use ($client): void {
            $client->events[] = ['subscription-1', $topic, $message, $retained, $wildcards];
        }));
        $this->client->seedSubscription(new Subscription('events/#', 1, function (string $topic, string $message, bool $retained, array $wildcards) use ($client): void {
            $client->events[] = ['subscription-2', $topic, $message, $retained, $wildcards];
        }));
        $client->registerMessageReceivedEventHandler(function (Mqtt3Client $mqtt, string $topic, string $message, int $qualityOfService, bool $retained) use ($client): void {
            $client->events[] = ['message-received', $topic, $qualityOfService, $retained];
        });

        $client->receivePublish($this->qos1Publish(7, 'events/data', 'payload'));

        $this->assertSame([
            ['subscription-1', 'events/data', 'payload', false, ['data']],
            ['subscription-2', 'events/data', 'payload', false, ['data']],
            ['message-received', 'events/data', 1, false],
            '40020007',
        ], $client->events);
        $this->assertSame(['40020007'], array_map('bin2hex', $client->transport->written));
    }

    public function testQoS1AcknowledgesAfterCallbackThatThrows(): void
    {
        $client = $this->client;

        $this->client->seedSubscription(new Subscription('events/+', 1, function (string $topic, string $message, bool $retained, array $wildcards) use ($client): void {
            $client->events[] = 'subscription-1';

            throw new \RuntimeException('Unable to process message.');
        }));
        $this->client->seedSubscription(new Subscription('events/#', 1, function (string $topic, string $message, bool $retained, array $wildcards) use ($client): void {
            $client->events[] = 'subscription-2';
        }));

        $client->receivePublish($this->qos1Publish(9, 'events/data', 'payload'));

        $this->assertSame(['subscription-1', 'subscription-2', '40020009'], $client->events);
        $this->assertSame(['40020009'], array_map('bin2hex', $client->transport->written));
    }

    public function testQoS0DoesNotSendPublishAcknowledgement(): void
    {
        $client = $this->client;

        $this->client->seedSubscription(new Subscription('events', 0, function (string $topic, string $message, bool $retained, array $wildcards) use ($client): void {
            $client->events[] = 'subscriber';
        }));

        $client->receivePublish((new Message(MessageType::PUBLISH, 0))->setTopic('events')->setContent('payload'));

        $this->assertSame(['subscriber'], $client->events);
        $this->assertSame([], $client->transport->written);
    }

    public function testQoS2KeepsRecipientsAcrossUnsubscribeAndDuplicatePackets(): void
    {
        $client = $this->client;
        $this->client->seedSubscription(new Subscription('events', 2, static function () use ($client): void {
            $client->events[] = 'original';
        }));

        $publish = (new Message(MessageType::PUBLISH, 2))->setMessageId(42)->setTopic('events')->setContent('value');
        $client->receivePublish($publish);
        $client->unsubscribe('events');
        $client->receivePublish((new Message(MessageType::UNSUBSCRIBE_ACKNOWLEDGEMENT))->setMessageId(1));
        $client->events = [];
        $client->receivePublish($publish);
        $release = (new Message(MessageType::PUBLISH_RELEASE))->setMessageId(42);
        $client->receivePublish($release);
        $client->receivePublish($release);

        $this->assertSame(['5002002a', 'original', '7002002a', '7002002a'], $client->events);
    }

    public function testQoS2DeliversToCurrentlyBoundCallbackForSnapshotFilter(): void
    {
        $client = $this->client;
        $this->client->seedSubscription(new Subscription('events', 2, static function () use ($client): void {
            $client->events[] = 'original';
        }));
        $client->receivePublish((new Message(MessageType::PUBLISH, 2))->setMessageId(42)->setTopic('events')->setContent('value'));
        $this->client->seedSubscription(new Subscription('events', 2, static function () use ($client): void {
            $client->events[] = 'replacement';
        }));
        $client->receivePublish((new Message(MessageType::PUBLISH_RELEASE))->setMessageId(42));

        $this->assertSame(['5002002a', 'replacement', '7002002a'], $client->events);
    }

    private function qos1Publish(int $messageId, string $topic, string $content): Message
    {
        return (new Message(MessageType::PUBLISH, 1))
            ->setMessageId($messageId)
            ->setTopic($topic)
            ->setContent($content);
    }
}

/**
 * A client double that records writes without opening a network connection.
 */
class QoS1AcknowledgementTestClient extends Mqtt3Client
{
    public array $events = [];
    public FakeTransport $transport;

    public MemoryRepository $testRepository;

    public function __construct(MemoryRepository $repository)
    {
        $this->testRepository = $repository;
        $this->transport      = new FakeTransport();

        parent::__construct(
            Endpoint::createTcp('localhost', 1883),
            'test-client',
            Mqtt3ProtocolVersion::MQTT_3_1_1,
            $repository,
            transport: $this->transport,
            clock: new FakeClock()
        );
    }

    protected function performConnectionHandshake(bool $useCleanSession = false): void
    {
        // The test client does not perform a network handshake.
    }

    protected function writeToSocketWithAutoReconnect(string $data, ?int $length = null): void
    {
        parent::writeToSocketWithAutoReconnect($data, $length);

        $this->events[] = bin2hex($length !== null ? substr($data, 0, $length) : $data);
    }

    public function receivePublish(Message $message): void
    {
        $this->handleMessage($message);
    }

    /**
     * Seeds a durable active subscription record and its process-local callback.
     */
    public function seedSubscription(Subscription $subscription): void
    {
        $this->testRepository->upsertSubscription($subscription->toRecord());
        $this->getRuntime()->getSubscriptionRegistry()->bind($subscription->getTopicFilter(), $subscription->getCallback());
    }

    public function closeTestSocket(): void
    {
        $this->closeSocket();
    }
}
