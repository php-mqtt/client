<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PhpMqtt\Client\SubscribeOptions;
use PhpMqtt\Client\Subscription;
use PhpMqtt\Client\SubscriptionOptions;
use PhpMqtt\Client\UnsubscribeOptions;
use PhpMqtt\Client\UnsubscribeRequest;
use PhpMqtt\Client\SubscribeRequest;
use PhpMqtt\Client\UserProperty;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Harness\FakePeerTransport;
use Tests\Harness\Mqtt5Wire;
use Tests\Harness\ScriptedPeer;

/**
 * Regression tests for session loss, identity adoption, re-authentication and subscription recovery.
 *
 * @package Tests\Unit\Mqtt5
 */
class Mqtt5RegressionTest extends TestCase
{
    public function testSessionLossDiscardsStaleQosStateAndDoesNotReplayPendingPublishes(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = false;
        });

        $repository = new MemoryRepository();
        $delivered  = [];

        $repository->addSubscription(new Subscription(
            'events/#',
            2,
            static function (string $topic, string $payload) use (&$delivered): void {
                $delivered[] = [$topic, $payload];
            }
        ));

        $client = $this->createClient($peer, $repository);
        $client->connect($this->reconnectingSettings());

        $pendingPublish = $client->publishWithOptions('events/pending', 'old', 1);

        $this->assertNotNull($pendingPublish);

        $peer->sendPublish('events/stale', 'stale', qos: 2, packetId: 9);
        $client->loopOnce(0.0);

        $this->assertSame(1, $repository->countPendingIncomingMessages());

        $peer->dropConnection();

        $this->assertNull($client->publishWithOptions('events/trigger', 'go', 0));
        $this->assertSame(2, $peer->connectionCount());
        $this->assertSame(0, $repository->countPendingIncomingMessages());

        $pendingAfterReconnect = $repository->getPendingOutgoingMessagesLastSentBefore(null);
        $this->assertCount(1, $pendingAfterReconnect);
        $this->assertInstanceOf(SubscribeRequest::class, $pendingAfterReconnect[0]);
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
        $repository->addPendingOutgoingMessage(new SubscribeRequest(
            1,
            [new Subscription('events/#', 1)]
        ));
        $repository->addSubscription(new Subscription('other/#', 1));
        $repository->addPendingOutgoingMessage(new UnsubscribeRequest(
            2,
            new UnsubscribeOptions(['other/#'])
        ));

        $client = $this->createClient($peer, $repository);
        $client->connect($this->settings(cleanStart: false));

        $subscribes = $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE);
        $unsubscribes = $peer->receivedPacketsOfType(Mqtt5Wire::UNSUBSCRIBE);

        $this->assertCount(1, $subscribes);
        $this->assertCount(1, $unsubscribes);

        $peer->sendSubAck(1, [ReasonCode::GRANTED_QOS_1->value]);
        $peer->sendUnsubAck(2, [ReasonCode::SUCCESS->value]);
        $client->loopOnce(0.0);

        $this->assertSame(0, $repository->countPendingOutgoingMessages());
        $this->assertSame(1, $repository->countSubscriptions());
        $this->assertCount(1, $repository->getSubscriptionsMatchingTopic('events/test'));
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
            'localhost',
            1883,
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

        $repository->addSubscription(new Subscription(
            'events/#',
            2,
            static function (string $topic, string $payload) use (&$delivered): void {
                $delivered[] = [$topic, $payload];
            },
            9
        ));

        $client = $this->createClient($peer, $repository);
        $client->connect();

        $peer->sendPublish('events/accepted', 'payload', qos: 2, packetId: 7, properties: ['subscriptionIdentifier' => [9]]);
        $client->loopOnce(0.0);

        $this->assertSame(1, count($peer->receivedPacketsOfType(Mqtt5Wire::PUBREC)));

        $repository->removeSubscription('events/#');
        $peer->sendPubRel(7);
        $client->loopOnce(0.0);

        $this->assertSame(1, count($peer->receivedPacketsOfType(Mqtt5Wire::PUBCOMP)));
        $this->assertSame(0, $repository->countPendingIncomingMessages());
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
        $repository->addSubscription(new Subscription('events/#', 1));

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

    public function testRestoredSubscribeDeliversEarlyPublishBeforeSubAck(): void
    {
        $peer = new ScriptedPeer();
        $peer->connackSessionPresent = true;
        $peer->autoAckSubscribe = false;

        $repository = new MemoryRepository();
        $delivered  = [];

        $repository->addPendingOutgoingMessage(new SubscribeRequest(
            1,
            [new Subscription('events/#', 1, static function (string $topic, string $payload) use (&$delivered): void {
                $delivered[] = [$topic, $payload];
            })]
        ));

        $client = $this->createClient($peer, $repository);
        $client->connect($this->settings(cleanStart: false));

        $peer->sendPublish('events/early', 'before-suback');
        $client->loopOnce(0.0);

        $this->assertSame([['events/early', 'before-suback']], $delivered);

        $peer->sendSubAck(1, [ReasonCode::GRANTED_QOS_1->value]);
        $client->loopOnce(0.0);

        $this->assertSame(1, $repository->countSubscriptions());
        $this->assertSame(0, $repository->countPendingOutgoingMessages());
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
        $this->assertSame(1, $repository->countPendingOutgoingMessages());
    }

    public function testThrowingCompletionCallbackDoesNotBlockLaterCallbacks(): void
    {
        $handle = new \PhpMqtt\Client\AcknowledgementHandle(
            1,
            \PhpMqtt\Client\MessageType::PUBLISH_ACKNOWLEDGEMENT
        );

        $called = false;

        $handle->onComplete(static function (): void {
            throw new \RuntimeException('callback failure');
        });
        $handle->onComplete(static function () use (&$called): void {
            $called = true;
        });

        $handle->settle(new \PhpMqtt\Client\AcknowledgementResult(ReasonCode::SUCCESS));

        $this->assertTrue($called);
    }

    private function createClient(
        ScriptedPeer $peer,
        ?MemoryRepository $repository = null,
        ?FakeClock $clock = null,
        string $clientId = 'regression-client',
        ?callable $authenticationHandler = null,
    ): Mqtt5Client {
        return new Mqtt5Client(
            'localhost',
            1883,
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
