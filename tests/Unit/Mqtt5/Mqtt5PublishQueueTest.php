<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\ReasonCode;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\CountingMemoryRepository;
use Tests\Fakes\FakeClock;
use Tests\Harness\FakePeerTransport;
use Tests\Harness\Mqtt5Wire;
use Tests\Harness\ScriptedPeer;

/**
 * Tests the pending-publish queue used for queued QoS 1/2 publishes.
 *
 * @package Tests\Unit\Mqtt5
 */
class Mqtt5PublishQueueTest extends TestCase
{
    public function testPubAckDoesNotRescanPendingOutgoingRepositoryForQueuedPublishes(): void
    {
        $peer = new ScriptedPeer();
        $peer->autoAckPublish     = false;
        $peer->connackProperties  = ['receiveMaximum' => 1];

        $repository = new CountingMemoryRepository();
        $client     = new Mqtt5Client(
            Endpoint::createTcp('localhost', 1883),
            'publish-queue-client',
            repository: $repository,
            transport: new FakePeerTransport($peer),
            clock: new FakeClock(1_700_000_000.0)
        );

        $client->connect((new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(cleanStart: true)
        ));

        $first  = $client->publishWithOptions('events/first', 'one', 1);
        $second = $client->publishWithOptions('events/second', 'two', 1);

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));

        $repository->pendingOutgoingSnapshotReads = 0;

        $peer->sendPubAck($first->packetIdentifier);
        $client->loopOnce(0.0);

        $this->assertTrue($first->isSettled());
        $this->assertFalse($second->isSettled());

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);
        $this->assertCount(2, $publishes);
        $this->assertSame('events/second', $publishes[1]->decoded['topic']);
        $this->assertSame(0, $repository->pendingOutgoingSnapshotReads);

        $peer->sendPubAck($second->packetIdentifier);
        $client->loopOnce(0.0);

        $this->assertTrue($second->isSettled());
        $this->assertSame(0, $repository->pendingOutgoingSnapshotReads);
        $this->assertSame(0, $repository->countPendingOutgoingMessages());
    }

    public function testQueuedPublishesAreSentInFifoOrderAsCreditsAreReleased(): void
    {
        $peer = new ScriptedPeer();
        $peer->autoAckPublish    = false;
        $peer->connackProperties = ['receiveMaximum' => 2];

        $client = new Mqtt5Client(
            Endpoint::createTcp('localhost', 1883),
            'publish-queue-fifo-client',
            repository: new CountingMemoryRepository(),
            transport: new FakePeerTransport($peer),
            clock: new FakeClock(1_700_000_000.0)
        );

        $client->connect((new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(cleanStart: true)
        ));

        $handles = [
            $client->publishWithOptions('events/one', '1', 1),
            $client->publishWithOptions('events/two', '2', 1),
            $client->publishWithOptions('events/three', '3', 1),
            $client->publishWithOptions('events/four', '4', 1),
        ];

        $this->assertCount(2, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));

        $peer->sendPubAck($handles[1]->packetIdentifier);
        $client->loopOnce(0.0);

        $topics = array_map(
            static fn ($packet): string => $packet->decoded['topic'],
            $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH)
        );
        $this->assertSame(['events/one', 'events/two', 'events/three'], $topics);

        $peer->sendPubAck($handles[0]->packetIdentifier);
        $client->loopOnce(0.0);

        $topics = array_map(
            static fn ($packet): string => $packet->decoded['topic'],
            $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH)
        );
        $this->assertSame(['events/one', 'events/two', 'events/three', 'events/four'], $topics);

        $peer->sendPubAck($handles[2]->packetIdentifier);
        $peer->sendPubAck($handles[3]->packetIdentifier);
        $client->loopOnce(0.0);

        foreach ($handles as $handle) {
            $this->assertTrue($handle->isSettled());
            $this->assertSame(ReasonCode::SUCCESS, $handle->getResult()?->reasonCode);
        }
    }
}
