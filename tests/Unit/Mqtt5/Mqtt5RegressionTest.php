<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\MessageContext;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PhpMqtt\Client\SubscribeOptions;
use PhpMqtt\Client\Subscription;
use PhpMqtt\Client\SubscriptionOptions;
use PhpMqtt\Client\Persistence\PendingSubscribe;
use PhpMqtt\Client\UnsubscribeOptions;
use PhpMqtt\Client\UserProperty;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Harness\FakePeerTransport;
use Tests\Harness\Mqtt5Wire;
use Tests\Harness\ScriptedPeer;
use Tests\Helpers\RepositoryTestHelpers;

/**
 * Regression tests for session loss, identity adoption, re-authentication and subscription recovery.
 *
 * @package Tests\Unit\Mqtt5
 */
class Mqtt5RegressionTest extends TestCase
{
    use RepositoryTestHelpers;

    public function testSessionLossDiscardsStaleQosStateAndDoesNotReplayPendingPublishes(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = false;
        });

        $repository = new MemoryRepository();
        $delivered  = [];

        $client = $this->createClient($peer, $repository);
        $this->seedSubscription($client, $repository, new Subscription(
            'events/#',
            2,
            static function (string $topic, string $payload) use (&$delivered): void {
                $delivered[] = [$topic, $payload];
            }
        ));
        $client->connect($this->reconnectingSettings());

        $pendingPublish = $client->publishWithOptions('events/pending', 'old', 1);

        $this->assertNotNull($pendingPublish);

        $peer->sendPublish('events/stale', 'stale', qos: 2, packetId: 9);
        $client->loopOnce(0.0);

        $this->assertSame(1, $repository->countPendingIncoming());

        $peer->dropConnection();

        $this->assertNull($client->publishWithOptions('events/trigger', 'go', 0));
        $this->assertSame(2, $peer->connectionCount());
        $this->assertSame(0, $repository->countPendingIncoming());

        $pendingAfterReconnect = $repository->getPendingOutgoingMessages();
        $this->assertCount(1, $pendingAfterReconnect);
        $this->assertInstanceOf(PendingSubscribe::class, $pendingAfterReconnect[0]);
        $this->assertTrue($pendingPublish->isSettled());
        $this->assertSame(ReasonCode::UNSPECIFIED_ERROR, $pendingPublish->getResult()?->reasonCode);

        $peer->sendPublish('events/new', 'new', qos: 2, packetId: 9);
        $client->loopOnce(0.0);
        $peer->sendPubRel(9);
        $client->loopOnce(0.0);

        $this->assertContains(['events/new', 'new'], $delivered);
        $this->assertNotContains(['events/stale', 'stale'], $delivered);
    }

    public function testAssignedClientIdentifierIsAdoptedForReconnectAndGetClientId(): void
    {
        $peer = new ScriptedPeer();
        $peer->connackProperties = ['assignedClientIdentifier' => 'assigned-client'];
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackProperties = [];
            $peer->connackSessionPresent = true;
        });

        $client = $this->createClient($peer, new MemoryRepository(), null, '');
        $client->connect((new ConnectionSettings())
            ->setReconnectAutomatically(true)
            ->setMaxReconnectAttempts(1)
            ->setKeepAliveInterval(1000)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true, sessionExpiryInterval: 60)));

        $this->assertSame('assigned-client', $client->getClientId());

        $peer->dropConnection();
        $this->assertNull($client->publishWithOptions('events/trigger', 'go', 0));

        $connects = $peer->receivedPacketsOfType(Mqtt5Wire::CONNECT);
        $this->assertCount(2, $connects);
        $this->assertSame('assigned-client', $connects[1]->decoded['clientId']);
    }

    public function testUnsolicitedAuthAfterConnectionIsRejected(): void
    {
        $peer   = new ScriptedPeer();
        $peer->connackProperties = ['authenticationMethod' => 'PLAIN'];
        $client = $this->createClient($peer);

        $client->connect((new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(
            cleanStart: true,
            authenticationMethod: 'PLAIN'
        )));

        $peer->sendAuth(ReasonCode::CONTINUE_AUTHENTICATION->value, ['authenticationMethod' => 'PLAIN']);

        $this->expectException(ProtocolViolationException::class);
        $client->loopOnce(0.0);
    }

    public function testUnsubAckLeavesANewerSubscriptionForTheSameFilterInPlace(): void
    {
        $peer       = new ScriptedPeer();
        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);
        $delivered  = [];

        $client->connect();
        $client->subscribe('events/#', null, 1);
        $client->subscribe('other/#', null, 1);
        $client->loopOnce(0.0);

        $peer->autoAckUnsubscribe = false;
        $peer->autoAckSubscribe   = false;
        $unsubscribe = $client->unsubscribeWithOptions(new UnsubscribeOptions(['events/#', 'other/#']));
        $subscribe   = $client->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions(
            topicFilter: 'events/#',
            qualityOfService: 1,
            callback: static function (string $topic, string $payload) use (&$delivered): void {
                $delivered[] = $payload;
            }
        )));
        $this->assertNotNull($unsubscribe);
        $this->assertNotNull($subscribe);

        $peer->sendUnsubAck($unsubscribe->packetIdentifier, [0, 0]);
        $peer->sendPublish('events/a', 'early', 1, packetId: 57);
        $client->loopOnce(0.0);

        $this->assertTrue($unsubscribe->isSettled());
        $this->assertFalse($subscribe->isSettled());
        $this->assertSame(57, $peer->lastReceivedPacket(Mqtt5Wire::PUBACK)?->decoded['packetId']);
        $this->assertSame(['early'], $delivered);
        $this->assertSame(1, $repository->countSubscriptions());

        $peer->sendSubAck($subscribe->packetIdentifier, [1]);
        $peer->sendPublish('events/a', 'late', 1, packetId: 58);
        $client->loopOnce(0.0);

        $this->assertTrue($subscribe->isSettled());
        $this->assertSame(['early', 'late'], $delivered);
    }

    public function testEarlyPublishBeforeSubAckIsDeliveredAndUnknownIdentifierIsRejected(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->autoAckSubscribe  = false;
        $repository              = new MemoryRepository();
        $client                  = $this->createClient($peer, $repository);
        $delivered               = [];

        $client->connect();

        $handle = $client->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions(
            'events/#',
            1,
            callback: static function (string $topic, string $payload) use (&$delivered): void {
                $delivered[] = [$topic, $payload];
            }
        )));

        $this->assertNotNull($handle);

        $peer->sendPublish('events/early', 'before-suback');
        $client->loopOnce(0.0);

        $this->assertSame([['events/early', 'before-suback']], $delivered);

        $peer->sendSubAck($handle->packetIdentifier, [ReasonCode::GRANTED_QOS_1->value]);
        $client->loopOnce(0.0);

        $this->assertTrue($handle->isSettled());

        $peer->sendPublish('events/late', 'bad-identifier', properties: ['subscriptionIdentifier' => [99]]);

        $this->expectException(ProtocolViolationException::class);
        $client->loopOnce(0.0);
    }

    public function testFreshDriverRestoresPendingSubscribeAndUnsubscribeFromRepository(): void
    {
        $peer = new ScriptedPeer();
        $peer->connackSessionPresent = true;

        $repository = new MemoryRepository();
        $repository->createPendingSubscribe([new \PhpMqtt\Client\Persistence\SubscriptionRecord('events/#', 1)]);
        $repository->upsertSubscription(new \PhpMqtt\Client\Persistence\SubscriptionRecord('other/#', 1));
        $repository->createPendingUnsubscribe(['other/#']);

        $client = $this->createClient($peer, $repository);
        $client->connect($this->settings(cleanStart: false));

        $subscribes = $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE);
        $unsubscribes = $peer->receivedPacketsOfType(Mqtt5Wire::UNSUBSCRIBE);

        $this->assertCount(1, $subscribes);
        $this->assertCount(1, $unsubscribes);

        $peer->sendSubAck(1, [ReasonCode::GRANTED_QOS_1->value]);
        $peer->sendUnsubAck(2, [ReasonCode::SUCCESS->value]);
        $client->loopOnce(0.0);

        $this->assertSame(0, $repository->countPendingOutgoing());
        $this->assertSame(1, $repository->countSubscriptions());
        $this->assertCount(1, $this->subscriptionsMatching($repository, 'events/test'));
    }

    public function testUnsubscribeUserPropertiesAreEncoded(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer);

        $client->connect();

        $handle = $client->unsubscribeWithOptions(new UnsubscribeOptions(
            ['events/#'],
            [new UserProperty('trace', 'unsub')]
        ));

        $this->assertNotNull($handle);

        $unsubscribe = $peer->receivedPacketsOfType(Mqtt5Wire::UNSUBSCRIBE)[0]->decoded;
        $this->assertSame([['trace', 'unsub']], $unsubscribe['properties']['userProperty']);
    }

    public function testReconnectClearsOutstandingPingDeadline(): void
    {
        $peer = new ScriptedPeer();
        $peer->autoPingResponse = false;

        $clock  = new FakeClock(1_700_000_000.0);
        $client = $this->createClient($peer, new MemoryRepository(), $clock);

        $client->connect($this->reconnectingSettings(keepAliveInterval: 5));

        $clock->advance(5);
        $client->loopOnce(0.0);
        $peer->dropConnection();

        $this->assertNull($client->publishWithOptions('events/trigger', 'go', 0));
        $this->assertSame(2, $peer->connectionCount());

        $clock->advance(5);
        $client->loopOnce(0.0);

        $this->assertSame(2, $peer->connectionCount());
        $this->assertTrue($client->isConnected());
    }

    public function testFragmentedPubAckSettlesPublishHandle(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $transport            = new FakePeerTransport($peer);
        $client               = new Mqtt5Client(
            Endpoint::createTcp('localhost', 1883),
            'fragmented-client',
            transport: $transport,
            clock: new FakeClock(1_700_000_000.0)
        );

        $client->connect();
        $handle = $client->publishWithOptions('events/fragmented', 'payload', 1);

        $this->assertNotNull($handle);

        $peer->sendPubAck($handle->packetIdentifier);
        $transport->queueReadChunks(1, 1, 1, 1, 1, 1);

        for ($i = 0; $i < 10 && !$handle->isSettled(); $i++) {
            $client->loopOnce(0.0);
        }

        $this->assertTrue($handle->isSettled());
        $this->assertSame(ReasonCode::SUCCESS, $handle->getResult()?->reasonCode);
    }

    public function testNegativePubRecSettlesErrorWithoutSendingPubRel(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $client               = $this->createClient($peer);

        $client->connect();
        $handle = $client->publishWithOptions('events/qos2', 'payload', 2);

        $this->assertNotNull($handle);

        $peer->sendPubRec($handle->packetIdentifier, ReasonCode::UNSPECIFIED_ERROR->value);
        $client->loopOnce(0.0);

        $this->assertTrue($handle->isSettled());
        $this->assertSame(ReasonCode::UNSPECIFIED_ERROR, $handle->getResult()?->reasonCode);
        $this->assertCount(0, $peer->receivedPacketsOfType(Mqtt5Wire::PUBREL));
    }

    public function testConnackAuthenticationMethodWithoutEnhancedAuthIsRejected(): void
    {
        $peer   = new ScriptedPeer();
        $peer->connackProperties = ['authenticationMethod' => 'SCRAM-SHA-1'];
        $client = $this->createClient($peer);

        $this->expectException(ProtocolViolationException::class);

        $client->connect();
    }

    public function testNegativeConnackAuthenticationMethodMismatchIsRejected(): void
    {
        $peer = new ScriptedPeer();
        $peer->connackReasonCode = ReasonCode::NOT_AUTHORIZED->value;
        $peer->connackProperties = ['authenticationMethod' => 'SCRAM-SHA-1'];
        $client = $this->createClient($peer);

        $this->expectException(ProtocolViolationException::class);

        $client->connect();
    }

    public function testAcceptedQos2DeliveryCompletesAfterLocalUnsubscribe(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;

        $repository = new MemoryRepository();
        $delivered  = [];

        $client = $this->createClient($peer, $repository);
        $this->seedSubscription($client, $repository, new Subscription(
            'events/#',
            2,
            static function (string $topic, string $payload) use (&$delivered): void {
                $delivered[] = [$topic, $payload];
            },
            9
        ));
        $client->connect();

        $peer->sendPublish('events/accepted', 'payload', qos: 2, packetId: 7, properties: ['subscriptionIdentifier' => [9]]);
        $client->loopOnce(0.0);

        $this->assertSame(1, count($peer->receivedPacketsOfType(Mqtt5Wire::PUBREC)));

        $repository->removeSubscription('events/#');
        $peer->sendPubRel(7);
        $client->loopOnce(0.0);

        $this->assertSame(1, count($peer->receivedPacketsOfType(Mqtt5Wire::PUBCOMP)));
        $this->assertSame(0, $repository->countPendingIncoming());
        $this->assertSame([['events/accepted', 'payload']], $delivered);
        $this->assertTrue($client->isConnected());
    }

    public function testSessionLossDoesNotResubscribeFilterWithPendingUnsubscribe(): void
    {
        $peer = new ScriptedPeer();
        $peer->connackSessionPresent = true;
        $peer->autoAckUnsubscribe = false;
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = false;
        });

        $repository = new MemoryRepository();
        $repository->upsertSubscription(new \PhpMqtt\Client\Persistence\SubscriptionRecord('events/#', 1));

        $client = $this->createClient($peer, $repository);
        $client->connect($this->reconnectingSettings());

        $client->unsubscribeWithOptions(new UnsubscribeOptions(['events/#']));
        $peer->dropConnection();
        $this->assertNull($client->publishWithOptions('events/trigger', 'go', 0));

        $connectionTwoTypes = array_map(
            static fn ($packet): int => $packet->type,
            array_values(array_filter(
                $peer->receivedPackets(),
                static fn ($packet): bool => $packet->connectionIndex === 2
            ))
        );

        $this->assertNotContains(Mqtt5Wire::SUBSCRIBE, $connectionTwoTypes);
        $this->assertSame(0, $repository->countSubscriptions());
    }

    public function testSessionLossRestoresSubscriptionReplacingPendingUnsubscribe(): void
    {
        $peer = new ScriptedPeer();
        $peer->connackSessionPresent = true;
        $peer->autoAckUnsubscribe = false;
        $peer->autoAckSubscribe = false;
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = false;
        });

        $repository = new MemoryRepository();
        $repository->upsertSubscription(new \PhpMqtt\Client\Persistence\SubscriptionRecord('events/#', 1));
        $client = $this->createClient($peer, $repository);
        $client->connect($this->reconnectingSettings());

        $client->unsubscribe('events/#');
        $client->subscribe('events/#', null, 1);
        $peer->dropConnection();
        $client->publish('events/trigger', 'go');

        $subscribes = $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE);
        $this->assertCount(2, $subscribes);
        $this->assertSame(2, $subscribes[1]->connectionIndex);
        $this->assertSame(1, $repository->countSubscriptions());
    }

    public function testRestoredSubscribeDeliversEarlyPublishBeforeSubAck(): void
    {
        $peer = new ScriptedPeer();
        $peer->connackSessionPresent = true;
        $peer->autoAckSubscribe = false;

        $repository = new MemoryRepository();
        $delivered  = [];

        $repository->createPendingSubscribe([
            new \PhpMqtt\Client\Persistence\SubscriptionRecord('events/#', 1),
        ]);

        $client   = $this->createClient($peer, $repository);
        $callback = static function (string $topic, string $payload) use (&$delivered): void {
            $delivered[] = [$topic, $payload];
        };
        $this->bindSubscriptionCallback($client, 'events/#', $callback);

        $client->connect($this->settings(cleanStart: false));

        $peer->sendPublish('events/early', 'before-suback');
        $client->loopOnce(0.0);

        $this->assertSame([['events/early', 'before-suback']], $delivered);

        $peer->sendSubAck(1, [ReasonCode::GRANTED_QOS_1->value]);
        $client->loopOnce(0.0);

        $this->assertSame(1, $repository->countSubscriptions());
        $this->assertSame(0, $repository->countPendingOutgoing());
    }

    public function testNextOperationRequiresExplicitReconnectAfterProtocolViolation(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $client               = $this->createClient($peer);

        $client->connect($this->reconnectingSettings());
        $handle = $client->publishWithOptions('events/pending', 'payload', 1);

        $this->assertNotNull($handle);

        $peer->sendRaw(chr(Mqtt5Wire::PUBACK << 4) . "\x03\x00\x01\x01");

        try {
            $client->loopOnce(0.0);
            $this->fail('Expected a protocol violation.');
        } catch (ProtocolViolationException) {
            // Expected.
        }

        $this->assertFalse($client->isConnected());

        $this->expectException(\PhpMqtt\Client\Exceptions\ClientNotConnectedToBrokerException::class);

        $client->publishWithOptions('events/trigger', 'go', 0);
    }

    public function testIntentionalDisconnectDoesNotImplicitlyReconnect(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer);

        $client->connect($this->reconnectingSettings());
        $client->disconnect();

        $this->assertSame(1, $peer->connectionCount());

        $this->expectException(\PhpMqtt\Client\Exceptions\ClientNotConnectedToBrokerException::class);

        try {
            $client->publishWithOptions('events/trigger', 'go', 0);
        } finally {
            $this->assertSame(1, $peer->connectionCount());
        }
    }

    public function testOutOfOrderPubCompIsRejectedWithoutSettlingHandle(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $repository           = new MemoryRepository();
        $client               = $this->createClient($peer, $repository);

        $client->connect();
        $handle = $client->publishWithOptions('events/qos2', 'payload', 2);

        $this->assertNotNull($handle);

        $peer->sendPubComp($handle->packetIdentifier);

        try {
            $client->loopOnce(0.0);
            $this->fail('Expected a protocol violation for PUBCOMP before PUBREC.');
        } catch (ProtocolViolationException) {
            // Expected.
        }

        $this->assertFalse($handle->isSettled());
        $this->assertSame(1, $repository->countPendingOutgoing());
    }

    public function testThrowingCompletionCallbackDoesNotBlockLaterCallbacks(): void
    {
        $handle = new \PhpMqtt\Client\AcknowledgementHandle(
            1,
            \PhpMqtt\Client\MessageType::PUBLISH_ACKNOWLEDGEMENT
        );

        $called = false;

        $handle->onComplete(static function (): void {
            throw new \RuntimeException('callback failure'); // NOSONAR
        });
        $handle->onComplete(static function () use (&$called): void {
            $called = true;
        });

        $handle->settle(new \PhpMqtt\Client\AcknowledgementResult(ReasonCode::SUCCESS));

        $this->assertTrue($called);
    }

    public function testRequestProblemInformationZeroRejectsReasonStringOnPubAck(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $client               = $this->createClient($peer);
        $client->connect((new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(cleanStart: true, requestProblemInformation: false)
        ));

        $handle = $client->publishWithOptions('events/problem', 'payload', 1);
        $this->assertNotNull($handle);

        $peer->sendPubAck($handle->packetIdentifier, 0, ['reasonString' => 'not allowed']);

        try {
            $client->loopOnce(0.0);
            $this->fail('Expected a Request Problem Information violation.');
        } catch (ProtocolViolationException) {
            // Expected.
        }

        $disconnects = $peer->receivedPacketsOfType(Mqtt5Wire::DISCONNECT);
        $this->assertCount(1, $disconnects);
        $this->assertSame(ReasonCode::PROTOCOL_ERROR->value, $disconnects[0]->decoded['reasonCode']);
        $this->assertFalse($client->isConnected());
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public function problemInformationPropertyProvider(): array
    {
        return [
            'reason string' => [['reasonString' => 'not allowed']],
            'user property' => [['userProperty' => [['trace', 'not-allowed']]]],
        ];
    }

    /**
     * @dataProvider problemInformationPropertyProvider
     *
     * @param array<string, mixed> $properties
     */
    public function testRequestProblemInformationZeroRejectsProblemPropertiesOnSubAck(array $properties): void
    {
        $peer                   = new ScriptedPeer();
        $peer->autoAckSubscribe = false;
        $client                 = $this->createClient($peer);
        $client->connect((new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(cleanStart: true, requestProblemInformation: false)
        ));

        $handle = $client->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions('events/#')));
        $this->assertNotNull($handle);

        $peer->sendSubAck($handle->packetIdentifier, [ReasonCode::SUCCESS->value], $properties);

        try {
            $client->loopOnce(0.0);
            $this->fail('Expected a Request Problem Information violation.');
        } catch (ProtocolViolationException) {
            // Expected.
        }

        $disconnects = $peer->receivedPacketsOfType(Mqtt5Wire::DISCONNECT);
        $this->assertCount(1, $disconnects);
        $this->assertSame(ReasonCode::PROTOCOL_ERROR->value, $disconnects[0]->decoded['reasonCode']);
        $this->assertFalse($handle->isSettled());
        $this->assertFalse($client->isConnected());
    }

    /**
     * @dataProvider problemInformationPropertyProvider
     *
     * @param array<string, mixed> $properties
     */
    public function testRequestProblemInformationZeroRejectsProblemPropertiesOnUnsubAck(array $properties): void
    {
        $peer                     = new ScriptedPeer();
        $peer->autoAckUnsubscribe = false;
        $repository               = new MemoryRepository();
        $repository->upsertSubscription((new Subscription('events/#', 0))->toRecord());
        $client = $this->createClient($peer, $repository);
        $client->connect((new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(cleanStart: true, requestProblemInformation: false)
        ));

        $handle = $client->unsubscribeWithOptions(new UnsubscribeOptions(['events/#']));
        $this->assertNotNull($handle);

        $peer->sendUnsubAck($handle->packetIdentifier, [ReasonCode::SUCCESS->value], $properties);

        try {
            $client->loopOnce(0.0);
            $this->fail('Expected a Request Problem Information violation.');
        } catch (ProtocolViolationException) {
            // Expected.
        }

        $disconnects = $peer->receivedPacketsOfType(Mqtt5Wire::DISCONNECT);
        $this->assertCount(1, $disconnects);
        $this->assertSame(ReasonCode::PROTOCOL_ERROR->value, $disconnects[0]->decoded['reasonCode']);
        $this->assertFalse($handle->isSettled());
        $this->assertFalse($client->isConnected());
    }

    public function testUtf8BomIsPreservedInTopicsFiltersAndUserProperties(): void
    {
        $bom        = "\xEF\xBB\xBF";
        $peer       = new ScriptedPeer();
        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $client->connect((new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(cleanStart: true)
        ));

        $deliveries = [];

        $client->registerMessageReceivedEventHandler(static function (
            Mqtt5Client $mqtt,
            string $topic,
            string $message,
            int $qualityOfService,
            bool $retained,
            MessageContext $context
        ) use (&$deliveries): void {
            $deliveries[] = [
                $topic,
                $message,
                array_map(
                    static fn (UserProperty $property): array => [$property->name, $property->value],
                    $context->message->properties->userProperties
                ),
            ];
        });

        $filter = $bom . 'events/' . $bom . 'room/#';
        $handle = $client->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions(
            topicFilter: $filter,
            userProperties: [new UserProperty($bom . 'name', $bom . 'value')]
        )));

        $this->assertNotNull($handle);
        $client->loopOnce(0.0);

        $subscribe = $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE)[0];

        $this->assertSame($filter, $subscribe->decoded['subscriptions'][0]['filter']);
        $this->assertSame([[$bom . 'name', $bom . 'value']], $subscribe->decoded['properties']['userProperty']);
        $this->assertStringContainsString($bom, $subscribe->raw);

        $topic = $bom . 'events/' . $bom . 'room/temperature';

        $client->publishWithOptions(
            topic: $topic,
            message: 'outbound',
            qualityOfService: 0,
            options: new PublishOptions(userProperties: [new UserProperty($bom . 'pname', $bom . 'pvalue')])
        );

        $publish = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH)[0];

        $this->assertSame($topic, $publish->decoded['topic']);
        $this->assertSame([[$bom . 'pname', $bom . 'pvalue']], $publish->decoded['properties']['userProperty']);
        $this->assertStringContainsString($bom, $publish->raw);

        $peer->sendPublish($topic, 'inbound', qos: 0, properties: [
            'userProperty' => [[$bom . 'sname', $bom . 'svalue']],
        ]);
        $client->loopOnce(0.0);

        $this->assertSame([
            [$topic, 'inbound', [[$bom . 'sname', $bom . 'svalue']]],
        ], $deliveries);
    }

    public function testInboundPublishIsAcceptedEvenWhenServerMaximumQosIsLower(): void
    {
        $peer = new ScriptedPeer();
        $peer->connackProperties = ['maximumQos' => 0];
        $client = $this->createClient($peer);
        $client->connect();

        $peer->sendPublish('events/from-server', 'payload', qos: 1, packetId: 1);
        $client->loopOnce(0.0);

        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBACK));
        $this->assertTrue($client->isConnected());
    }

    public function testServerDisconnectSessionExpiryIntervalIsAlwaysRejected(): void
    {
        $peer = new ScriptedPeer();
        $client = $this->createClient($peer);
        $client->connect();

        $peer->sendDisconnect(ReasonCode::SUCCESS->value, ['sessionExpiryInterval' => 0]);

        $this->expectException(ProtocolViolationException::class);

        $client->loopOnce(0.0);
    }

    public function testInboundReceiveMaximumExcessSendsDisconnectReason93(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer);
        $client->connect((new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(cleanStart: true, receiveMaximum: 2)
        ));

        $peer->sendPublish('events/one', 'one', qos: 2, packetId: 1);
        $peer->sendPublish('events/two', 'two', qos: 2, packetId: 2);
        $peer->sendPublish('events/three', 'three', qos: 2, packetId: 3);

        try {
            $client->loopOnce(0.0);
            $this->fail('Expected a receive maximum violation.');
        } catch (ProtocolViolationException) {
            // Expected.
        }

        $disconnects = $peer->receivedPacketsOfType(Mqtt5Wire::DISCONNECT);
        $this->assertCount(1, $disconnects);
        $this->assertSame(ReasonCode::RECEIVE_MAXIMUM_EXCEEDED->value, $disconnects[0]->decoded['reasonCode']);
        $this->assertFalse($client->isConnected());
    }

    public function testErrorConnackWithoutAuthenticationMethodReportsConnectionFailure(): void
    {
        $peer               = new ScriptedPeer();
        $peer->autoConnack  = false;
        $peer->on(Mqtt5Wire::CONNECT, static function ($packet, ScriptedPeer $peer): bool {
            $peer->sendConnack(false, ReasonCode::NOT_AUTHORIZED->value);
            return false;
        });

        $client = $this->createClient($peer, null, null, 'auth-error-client', static fn (): string => 'data');

        $this->expectException(\PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException::class);

        $client->connect((new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(cleanStart: true, authenticationMethod: 'PLAIN')
        ));
    }

    public function testSessionPresentWithoutLocalStateIsRejected(): void
    {
        $peer = new ScriptedPeer();
        $peer->connackSessionPresent = true;
        $client = $this->createClient($peer);

        try {
            $client->connect($this->settings(cleanStart: false));
            $this->fail('Expected a protocol violation exception.');
        } catch (ProtocolViolationException) {
            // Expected.
        }

        $this->assertFalse($client->isConnected());
        $this->assertFalse($peer->isConnectionOpen());
    }

    public function testPayloadFormatIndicatorRejectsInvalidUtf8Payload(): void
    {
        $codec = new \PhpMqtt\Client\Protocol\Mqtt5\Mqtt5PacketCodec();
        $packet = new \PhpMqtt\Client\Protocol\Mqtt5\PublishPacket(
            'events/utf8',
            "\xC0\xAF",
            0,
            false,
            false,
            null,
            new \PhpMqtt\Client\PublishProperties(
                payloadFormatIndicator: \PhpMqtt\Client\PayloadFormatIndicator::UTF8
            )
        );

        $this->expectException(\PhpMqtt\Client\Exceptions\InvalidMessageException::class);

        $codec->encode($packet);
    }

    public function testAliasOnlyPublishAfterAliasIsEstablished(): void
    {
        $peer = new ScriptedPeer();
        $peer->connackProperties = ['topicAliasMaximum' => 5];
        $client = $this->createClient($peer);
        $client->connect();

        $client->publishWithOptions('events/alias', 'one', 0, false, new \PhpMqtt\Client\PublishOptions(topicAlias: 1));
        $client->publishWithOptions('', 'two', 0, false, new \PhpMqtt\Client\PublishOptions(topicAlias: 1));

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);
        $this->assertCount(2, $publishes);
        $this->assertSame('events/alias', $publishes[0]->decoded['topic']);
        $this->assertSame('', $publishes[1]->decoded['topic']);
        $this->assertSame(1, $publishes[1]->decoded['properties']['topicAlias']);
    }

    public function testPubRelReplayPreservesPubRecArrivalOrder(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = true;
        });

        $client = $this->createClient($peer);
        $client->connect($this->reconnectingSettings());

        $first  = $client->publishWithOptions('events/first', 'one', 2);
        $second = $client->publishWithOptions('events/second', 'two', 2);

        $this->assertNotNull($first);
        $this->assertNotNull($second);

        $peer->sendPubRec($second->packetIdentifier);
        $client->loopOnce(0.0);
        $peer->sendPubRec($first->packetIdentifier);
        $client->loopOnce(0.0);

        $peer->dropConnection();
        $this->assertNull($client->publishWithOptions('events/trigger', 'go', 0));

        $pubrels = array_values(array_filter(
            $peer->receivedPacketsOfType(Mqtt5Wire::PUBREL),
            static fn ($packet): bool => $packet->connectionIndex === 2
        ));

        $this->assertSame(
            [$second->packetIdentifier, $first->packetIdentifier],
            array_map(static fn ($packet): int => $packet->decoded['packetId'], $pubrels)
        );
    }

    public function testServerDisconnectBeforeConnackFailsWithServerDisconnect(): void
    {
        $peer              = new ScriptedPeer();
        $peer->autoConnack = false;
        $peer->on(Mqtt5Wire::CONNECT, static function ($packet, ScriptedPeer $peer): bool {
            $peer->sendDisconnect(ReasonCode::SERVER_SHUTTING_DOWN->value, ['reasonString' => 'maintenance']);
            return false;
        });

        $client = $this->createClient($peer);

        try {
            $client->connect();
            $this->fail('Expected a connection failure for a pre-CONNACK server DISCONNECT.');
        } catch (ConnectingToBrokerFailedException $exception) {
            $this->assertStringContainsString('SERVER_SHUTTING_DOWN', $exception->getMessage());
        }

        $disconnect = $client->getLastServerDisconnect();

        $this->assertNotNull($disconnect);
        $this->assertSame(ReasonCode::SERVER_SHUTTING_DOWN, $disconnect->reasonCode);
        $this->assertSame('maintenance', $disconnect->reasonString);
    }

    private function createClient(
        ScriptedPeer $peer,
        ?MemoryRepository $repository = null,
        ?FakeClock $clock = null,
        string $clientId = 'regression-client',
        ?callable $authenticationHandler = null,
    ): Mqtt5Client {
        return new Mqtt5Client(
            Endpoint::createTcp('localhost', 1883),
            $clientId,
            repository: $repository ?? new MemoryRepository(),
            transport: new FakePeerTransport($peer),
            clock: $clock ?? new FakeClock(1_700_000_000.0),
            authenticationHandler: $authenticationHandler
        );
    }

    private function settings(bool $cleanStart = false): ConnectionSettings
    {
        return (new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(
            cleanStart: $cleanStart,
            sessionExpiryInterval: 60
        ));
    }

    private function reconnectingSettings(int $keepAliveInterval = 1000): ConnectionSettings
    {
        return (new ConnectionSettings())
            ->setReconnectAutomatically(true)
            ->setMaxReconnectAttempts(1)
            ->setKeepAliveInterval($keepAliveInterval)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: false, sessionExpiryInterval: 60));
    }
}
