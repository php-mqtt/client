<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\AcknowledgementResult;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\PayloadFormatIndicator;
use PhpMqtt\Client\Persistence\OutgoingState;
use PhpMqtt\Client\Persistence\PendingIncomingPublish;
use PhpMqtt\Client\Persistence\PendingPublish;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PhpMqtt\Client\Subscription;
use PhpMqtt\Client\UserProperty;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Harness\FakePeerTransport;
use Tests\Harness\Mqtt5Wire;
use Tests\Harness\ScriptedPeer;
use Tests\Helpers\RepositoryTestHelpers;

/**
 * Tests MQTT 5 publishing, acknowledgement handling and QoS 0/1/2 state transitions with a fake peer.
 *
 * @package Tests\Unit\Mqtt5
 */
class Mqtt5PublishTest extends TestCase
{
    use RepositoryTestHelpers;

    public function testQoS0PublishSendsAllPropertiesAndReturnsNoHandle(): void
    {
        $peer = new ScriptedPeer();
        $peer->connackProperties = ['topicAliasMaximum' => 5];

        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $client->connect();

        $options = new PublishOptions(
            PayloadFormatIndicator::UTF8,
            60,
            'text/plain',
            'responses/topic',
            "\x01\x02corr",
            [new UserProperty('trace', 'abc')],
            2
        );

        $handle = $client->publishWithOptions('sensors/temp', '21.5', 0, true, $options);

        $this->assertNull($handle);
        $this->assertSame(0, $repository->countPendingOutgoing());

        $publish = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH)[0]->decoded;

        $this->assertSame('sensors/temp', $publish['topic']);
        $this->assertSame('21.5', $publish['payload']);
        $this->assertSame(0, $publish['qos']);
        $this->assertTrue($publish['retain']);
        $this->assertFalse($publish['dup']);
        $this->assertNull($publish['packetId']);
        $this->assertSame(PayloadFormatIndicator::UTF8->value, $publish['properties']['payloadFormatIndicator']);
        $this->assertSame(60, $publish['properties']['messageExpiryInterval']);
        $this->assertSame('text/plain', $publish['properties']['contentType']);
        $this->assertSame('responses/topic', $publish['properties']['responseTopic']);
        $this->assertSame("\x01\x02corr", $publish['properties']['correlationData']);
        $this->assertSame([['trace', 'abc']], $publish['properties']['userProperty']);
        $this->assertSame(2, $publish['properties']['topicAlias']);
    }

    public function testQoS1PublishIsSettledByShortenedPubAckAndInvokesHooks(): void
    {
        $peer       = new ScriptedPeer();
        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $client->connect();

        $publishHooks = [];
        $client->registerPublishEventHandler(static function (
            Mqtt5Client $mqtt,
            string $topic,
            string $message,
            ?int $messageId,
            int $qualityOfService,
            bool $retain
        ) use (&$publishHooks): void {
            $publishHooks[] = [$topic, $message, $messageId, $qualityOfService, $retain];
        });

        $results = [];
        $handle  = $client->publishWithOptions(
            'events/temp',
            '21.5',
            1,
            false,
            null,
            static function (AcknowledgementResult $result) use (&$results): void {
                $results[] = $result;
            }
        );

        $this->assertNotNull($handle);
        $this->assertSame(1, $handle->packetIdentifier);
        $this->assertSame(MessageType::PUBLISH_ACKNOWLEDGEMENT, $handle->messageType);
        $this->assertFalse($handle->isSettled());
        $this->assertSame([['events/temp', '21.5', 1, 1, false]], $publishHooks);
        $this->assertSame(1, $repository->countPendingOutgoing());

        $publish = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH)[0]->decoded;

        $this->assertSame(1, $publish['qos']);
        $this->assertSame(1, $publish['packetId']);
        $this->assertFalse($publish['dup']);

        $client->loopOnce(0.0);

        $this->assertTrue($handle->isSettled());
        $this->assertCount(1, $results);
        $this->assertSame(ReasonCode::SUCCESS, $results[0]->reasonCode);
        $this->assertTrue($results[0]->isSuccess());
        $this->assertNull($results[0]->reasonString);
        $this->assertSame(1, $results[0]->packetId);
        $this->assertSame([], $results[0]->userProperties);
        $this->assertSame(0, $repository->countPendingOutgoing());
    }

    public function testQoS1PublishAcceptsFullPubAckWithSuccessReasonCodeAndProperties(): void
    {
        $peer = new ScriptedPeer();
        $peer->publishAckReasonCode = ReasonCode::NO_MATCHING_SUBSCRIBERS->value;
        $peer->publishAckProperties = [
            'reasonString' => 'no subscribers',
            'userProperty' => [['region', 'eu']],
        ];

        $client = $this->createClient($peer);
        $client->connect();

        $handle = $client->publishWithOptions('events/temp', '21.5', 1);
        $this->assertNotNull($handle);

        $client->loopOnce(0.0);

        $result = $handle->getResult();

        $this->assertNotNull($result);
        $this->assertSame(ReasonCode::NO_MATCHING_SUBSCRIBERS, $result->reasonCode);
        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->isError());
        $this->assertSame('no subscribers', $result->reasonString);
        $this->assertCount(1, $result->userProperties);
        $this->assertSame('region', $result->userProperties[0]->name);
        $this->assertSame('eu', $result->userProperties[0]->value);
        $this->assertSame(1, $result->packetId);
    }

    public function testNegativePubAckSettlesAsErrorRemovesPendingStateAndIsNotRetransmitted(): void
    {
        $peer                   = new ScriptedPeer();
        $peer->autoAckPublish   = false;

        $clock      = new FakeClock(1_700_000_000.0);
        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository, $clock);

        $client->connect((new ConnectionSettings())
            ->setKeepAliveInterval(1000)
            ->setResendTimeout(1)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true)));

        $handle = $client->publishWithOptions('events/temp', '21.5', 1);
        $this->assertNotNull($handle);

        $peer->sendPubAck(1, ReasonCode::NOT_AUTHORIZED->value, [
            'reasonString' => 'denied',
            'userProperty' => [['reason', 'acl']],
        ]);

        $client->loopOnce(0.0);

        $result = $handle->getResult();

        $this->assertNotNull($result);
        $this->assertTrue($handle->isSettled());
        $this->assertSame(ReasonCode::NOT_AUTHORIZED, $result->reasonCode);
        $this->assertTrue($result->isError());
        $this->assertFalse($result->isSuccess());
        $this->assertSame('denied', $result->reasonString);
        $this->assertSame([], $repository->getPendingOutgoingMessages());
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));

        $clock->advance(30);
        $client->loopOnce(0.0);

        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));
    }

    public function testPendingQoS1PublishIsNotRetransmittedByActiveConnectionTimers(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;

        $clock      = new FakeClock(1_700_000_000.0);
        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository, $clock);

        $client->connect((new ConnectionSettings())
            ->setKeepAliveInterval(1000)
            ->setResendTimeout(1)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true)));

        $handle = $client->publishWithOptions('events/temp', '21.5', 1);
        $this->assertNotNull($handle);

        $clock->advance(60);
        $client->loopOnce(0.0);
        $client->loopOnce(0.0);

        $this->assertFalse($handle->isSettled());
        $this->assertSame(1, $repository->countPendingOutgoing());
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));

        $peer->sendPubAck(1);
        $client->loopOnce(0.0);

        $this->assertTrue($handle->isSettled());
        $this->assertSame(ReasonCode::SUCCESS, $handle->getResult()?->reasonCode);
        $this->assertSame(0, $repository->countPendingOutgoing());
    }

    public function testQoS2PublishCompletesPubRecPubRelPubCompFlow(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = true;
        });

        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);
        $client->connect();

        $handle = $client->publishWithOptions('events/temp', '21.5', 2);
        $this->assertNotNull($handle);
        $this->assertSame(1, $handle->packetIdentifier);
        $this->assertSame(MessageType::PUBLISH_COMPLETE, $handle->messageType);

        $publish = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH)[0]->decoded;
        $this->assertSame(2, $publish['qos']);
        $this->assertSame(1, $publish['packetId']);
        $this->assertFalse($handle->isSettled());

        $client->loopOnce(0.0);
        $this->assertSame([], $peer->receivedPacketsOfType(Mqtt5Wire::PUBREL));

        $peer->sendPubRec(1, 0x00, ['reasonString' => 'received']);
        $client->loopOnce(0.0);

        $pubrel = $peer->receivedPacketsOfType(Mqtt5Wire::PUBREL);
        $this->assertCount(1, $pubrel);
        $this->assertSame(1, $pubrel[0]->decoded['packetId']);
        $this->assertFalse($handle->isSettled());
        $this->assertSame(1, $repository->countPendingOutgoing());

        $pending = $repository->getPendingOutgoing(1);
        $this->assertInstanceOf(PendingPublish::class, $pending);
        $this->assertSame(OutgoingState::AWAITING_PUBCOMP, $pending->state);

        $peer->sendPubComp(1, 0x00, [
            'reasonString' => 'done',
            'userProperty' => [['stage', 'complete']],
        ]);
        $client->loopOnce(0.0);

        $result = $handle->getResult();

        $this->assertNotNull($result);
        $this->assertTrue($handle->isSettled());
        $this->assertSame(ReasonCode::SUCCESS, $result->reasonCode);
        $this->assertSame('done', $result->reasonString);
        $this->assertSame([['stage', 'complete']], array_map(
            static fn (UserProperty $property): array => [$property->name, $property->value],
            $result->userProperties
        ));
        $this->assertSame(0, $repository->countPendingOutgoing());
    }

    public function testNegativePubRecSettlesAsErrorRemovesPendingStateAndDoesNotSendPubRel(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = true;
        });

        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);
        $client->connect();

        $handle = $client->publishWithOptions('events/temp', '21.5', 2);
        $this->assertNotNull($handle);

        $peer->sendPubRec(1, ReasonCode::NOT_AUTHORIZED->value, ['reasonString' => 'denied']);
        $client->loopOnce(0.0);

        $result = $handle->getResult();

        $this->assertNotNull($result);
        $this->assertTrue($handle->isSettled());
        $this->assertSame(ReasonCode::NOT_AUTHORIZED, $result->reasonCode);
        $this->assertTrue($result->isError());
        $this->assertSame('denied', $result->reasonString);
        $this->assertSame(0, $repository->countPendingOutgoing());
        $this->assertSame([], $peer->receivedPacketsOfType(Mqtt5Wire::PUBREL));
        $this->assertSame([Mqtt5Wire::CONNECT, Mqtt5Wire::PUBLISH], $peer->receivedTypes());
    }

    public function testMalformedAcknowledgementReasonCodeIsRejectedWithoutRemovingPendingState(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = true;
        });

        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);
        $client->connect();

        $handle = $client->publishWithOptions('events/temp', '21.5', 1);
        $this->assertNotNull($handle);

        // PUBACK with packet id 1 and the invalid PUBACK reason code 0x01 (Granted QoS 1).
        $peer->sendRaw(chr(Mqtt5Wire::PUBACK << 4) . "\x03\x00\x01\x01");

        try {
            $client->loopOnce(0.0);
            $this->fail('Expected a protocol violation exception.');
        } catch (ProtocolViolationException) {
            $this->assertFalse($handle->isSettled());
            $this->assertSame(1, $repository->countPendingOutgoing());
        }
    }

    public function testReconnectReplaysQoS1PublishFromLogicalStateAsDuplicate(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = true;
        });

        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $settings = (new ConnectionSettings())
            ->setReconnectAutomatically(true)
            ->setMaxReconnectAttempts(1)
            ->setKeepAliveInterval(1000)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: false, sessionExpiryInterval: 60));

        $client->connect($settings);

        $options = new PublishOptions(contentType: 'text/plain', userProperties: [new UserProperty('trace', 'abc')]);

        $firstHandle = $client->publishWithOptions('events/first', 'one', 1, true, $options);
        $this->assertNotNull($firstHandle);

        $first = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH)[0];
        $this->assertSame(1, $first->connectionIndex);
        $this->assertFalse($first->decoded['dup']);
        $this->assertSame('events/first', $first->decoded['topic']);

        $peer->dropConnection();

        $secondHandle = $client->publishWithOptions('events/second', 'two', 1);
        $this->assertNotNull($secondHandle);

        $this->assertSame(2, $peer->connectionCount());

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);
        $this->assertCount(3, $publishes);

        $replayed = $publishes[1];

        $this->assertSame(2, $replayed->connectionIndex);
        $this->assertTrue($replayed->decoded['dup']);
        $this->assertSame($firstHandle->packetIdentifier, $replayed->decoded['packetId']);
        $this->assertSame('events/first', $replayed->decoded['topic']);
        $this->assertSame('one', $replayed->decoded['payload']);
        $this->assertTrue($replayed->decoded['retain']);
        $this->assertSame('text/plain', $replayed->decoded['properties']['contentType']);
        $this->assertSame([['trace', 'abc']], $replayed->decoded['properties']['userProperty']);
        $this->assertNotSame($first->raw, $replayed->raw);

        $this->assertSame(2, $replayed->connectionIndex);
        $this->assertTrue($publishes[2]->decoded['dup']);
        $this->assertSame($secondHandle->packetIdentifier, $publishes[2]->decoded['packetId']);

        $peer->sendPubAck($firstHandle->packetIdentifier);
        $peer->sendPubAck($secondHandle->packetIdentifier);
        $client->loopOnce(0.0);

        $this->assertTrue($firstHandle->isSettled());
        $this->assertTrue($secondHandle->isSettled());
        $this->assertSame(0, $repository->countPendingOutgoing());
    }

    public function testReconnectAfterPubRecReplaysPubRelInsteadOfPublish(): void
    {
        $peer                 = new ScriptedPeer();
        $peer->autoAckPublish = false;
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = true;
        });

        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $settings = (new ConnectionSettings())
            ->setReconnectAutomatically(true)
            ->setMaxReconnectAttempts(1)
            ->setKeepAliveInterval(1000)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: false, sessionExpiryInterval: 60));

        $client->connect($settings);

        $handle = $client->publishWithOptions('events/qos2', 'payload', 2);
        $this->assertNotNull($handle);

        $peer->sendPubRec($handle->packetIdentifier);
        $client->loopOnce(0.0);

        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBREL));

        $pending = $repository->getPendingOutgoing($handle->packetIdentifier);
        $this->assertInstanceOf(PendingPublish::class, $pending);
        $this->assertSame(OutgoingState::AWAITING_PUBCOMP, $pending->state);

        $peer->dropConnection();

        // A QoS 0 publish triggers the reconnect; it has no pending state of its own.
        $this->assertNull($client->publishWithOptions('events/trigger', 'go', 0));

        $this->assertSame(2, $peer->connectionCount());

        $pubrels = $peer->receivedPacketsOfType(Mqtt5Wire::PUBREL);
        $this->assertCount(2, $pubrels);
        $this->assertSame(2, $pubrels[1]->connectionIndex);
        $this->assertSame($handle->packetIdentifier, $pubrels[1]->decoded['packetId']);

        $publishesOnReconnect = array_values(array_filter(
            $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH),
            static fn ($packet): bool => $packet->connectionIndex === 2
        ));

        $this->assertCount(0, $publishesOnReconnect);

        $peer->sendPubComp($handle->packetIdentifier);
        $client->loopOnce(0.0);

        $this->assertTrue($handle->isSettled());
        $this->assertSame(ReasonCode::SUCCESS, $handle->getResult()?->reasonCode);
        $this->assertSame(0, $repository->countPendingOutgoing());
    }

    public function testIncomingQoS1PublishIsDeliveredBeforePubAck(): void
    {
        $peer       = new ScriptedPeer();
        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $client->connect();

        $events = [];

        $this->seedSubscription($client, $repository, new Subscription('events/+', 1, static function (
            string $topic,
            string $message,
            bool $retained,
            array $wildcards
        ) use (&$events): void {
            $events[] = ['subscription', $topic, $message, $retained, $wildcards];
        }));

        $client->registerMessageReceivedEventHandler(static function (
            Mqtt5Client $mqtt,
            string $topic,
            string $message,
            int $qualityOfService,
            bool $retained
        ) use (&$events): void {
            $events[] = ['hook', $topic, $message, $qualityOfService, $retained];
        });

        $peer->sendPublish('events/temp', '21.5', qos: 1, packetId: 7, properties: ['contentType' => 'text/plain']);
        $client->loopOnce(0.0);

        $this->assertSame([
            ['subscription', 'events/temp', '21.5', false, ['temp']],
            ['hook', 'events/temp', '21.5', 1, false],
        ], $events);

        $pubacks = $peer->receivedPacketsOfType(Mqtt5Wire::PUBACK);
        $this->assertCount(1, $pubacks);
        $this->assertSame(7, $pubacks[0]->decoded['packetId']);
        $this->assertSame(ReasonCode::SUCCESS->value, $pubacks[0]->decoded['reasonCode']);
    }

    public function testIncomingQoS2PublishStoresStateUntilPubRelAndCompletesFlow(): void
    {
        $peer       = new ScriptedPeer();
        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $client->connect();

        $delivered = [];

        $this->seedSubscription($client, $repository, new Subscription('events/#', 2, static function (
            string $topic,
            string $message,
            bool $retained,
            array $wildcards
        ) use (&$delivered): void {
            $delivered[] = [$topic, $message, $retained, $wildcards];
        }));

        $peer->sendPublish('events/temp', '21.5', qos: 2, packetId: 9, properties: ['contentType' => 'text/plain']);
        $client->loopOnce(0.0);

        $this->assertSame([], $delivered);
        $this->assertSame(1, $repository->countPendingIncoming());

        $pending = $repository->getPendingIncoming(9);
        $this->assertInstanceOf(PendingIncomingPublish::class, $pending);
        $this->assertSame('text/plain', $pending->message->properties->contentType);

        $pubrecs = $peer->receivedPacketsOfType(Mqtt5Wire::PUBREC);
        $this->assertCount(1, $pubrecs);
        $this->assertSame(9, $pubrecs[0]->decoded['packetId']);
        $this->assertSame(ReasonCode::SUCCESS->value, $pubrecs[0]->decoded['reasonCode']);

        // Duplicate PUBLISH is acknowledged again without replacing pending state.
        $peer->sendPublish('events/temp', '21.5', qos: 2, dup: true, packetId: 9);
        $client->loopOnce(0.0);

        $this->assertSame([], $delivered);
        $this->assertSame(1, $repository->countPendingIncoming());
        $this->assertCount(2, $peer->receivedPacketsOfType(Mqtt5Wire::PUBREC));

        $peer->sendPubRel(9);
        $client->loopOnce(0.0);

        $this->assertSame([['events/temp', '21.5', false, ['temp']]], $delivered);
        $this->assertSame(0, $repository->countPendingIncoming());

        $pubcomps = $peer->receivedPacketsOfType(Mqtt5Wire::PUBCOMP);
        $this->assertCount(1, $pubcomps);
        $this->assertSame(9, $pubcomps[0]->decoded['packetId']);
        $this->assertSame(ReasonCode::SUCCESS->value, $pubcomps[0]->decoded['reasonCode']);

        // A repeated PUBREL for already released state completes with Packet Identifier not found.
        $peer->sendPubRel(9);
        $client->loopOnce(0.0);

        $pubcomps = $peer->receivedPacketsOfType(Mqtt5Wire::PUBCOMP);
        $this->assertCount(2, $pubcomps);
        $this->assertSame(ReasonCode::PACKET_IDENTIFIER_NOT_FOUND->value, $pubcomps[1]->decoded['reasonCode']);
        $this->assertCount(1, $delivered);
    }

    private function createClient(
        ScriptedPeer $peer,
        ?MemoryRepository $repository = null,
        ?FakeClock $clock = null,
    ): Mqtt5Client {
        return new Mqtt5Client(
            Endpoint::createTcp('localhost', 1883),
            'publish-client',
            repository: $repository ?? new MemoryRepository(),
            transport: new FakePeerTransport($peer),
            clock: $clock ?? new FakeClock(1_700_000_000.0)
        );
    }
}
