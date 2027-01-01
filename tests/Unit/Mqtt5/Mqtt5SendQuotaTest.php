<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PhpMqtt\Client\SubscribeOptions;
use PhpMqtt\Client\Subscription;
use PhpMqtt\Client\SubscriptionOptions;
use PhpMqtt\Client\UnsubscribeOptions;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Harness\FakePeerTransport;
use Tests\Harness\Mqtt5Wire;
use Tests\Harness\ScriptedPeer;

/**
 * Tests that MQTT 5 control packets are still processed when the client send quota is zero.
 *
 * @package Tests\Unit\Mqtt5
 */
class Mqtt5SendQuotaTest extends TestCase
{
    public function testSendQuotaZeroStillProcessesPubRecPubRelSubscribeUnsubscribeAndDisconnect(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->autoAckPublish    = false;
        $peer->connackProperties = ['receiveMaximum' => 1];

        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $client->connect((new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(cleanStart: true)
        ));

        $repository->upsertSubscription((new Subscription('existing/#', 0))->toRecord());

        // The QoS 2 publish consumes the single available send quota unit.
        $inFlight = $client->publishWithOptions('events/quota', 'payload', 2);

        $this->assertNotNull($inFlight);
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));

        // A further QoS > 0 publish must wait for quota, proving the client is at quota zero.
        $queued = $client->publishWithOptions('events/queued', 'queued', 1);

        $this->assertNotNull($queued);
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));

        // PUBREC is processed at quota zero by sending PUBREL; the quota remains zero until PUBCOMP.
        $peer->sendPubRec($inFlight->packetIdentifier);
        $client->loopOnce(0.0);

        $pubRels = $peer->receivedPacketsOfType(Mqtt5Wire::PUBREL);

        $this->assertCount(1, $pubRels);
        $this->assertSame($inFlight->packetIdentifier, $pubRels[0]->decoded['packetId']);
        $this->assertFalse($inFlight->isSettled());

        // SUBSCRIBE is sent and settled while the send quota is zero.
        $subscribeHandle = $client->subscribeWithOptions(SubscribeOptions::single(
            new SubscriptionOptions('events/subscribed', 1)
        ));

        $this->assertNotNull($subscribeHandle);
        $client->loopOnce(0.0);

        $this->assertTrue($subscribeHandle->isSettled());
        $this->assertSame(ReasonCode::GRANTED_QOS_1, $subscribeHandle->getResult()?->reasonCode);
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE));

        // UNSUBSCRIBE is sent and settled while the send quota is zero.
        $unsubscribeHandle = $client->unsubscribeWithOptions(new UnsubscribeOptions(['existing/#']));

        $this->assertNotNull($unsubscribeHandle);
        $client->loopOnce(0.0);

        $this->assertTrue($unsubscribeHandle->isSettled());
        $this->assertSame(ReasonCode::SUCCESS, $unsubscribeHandle->getResult()?->reasonCode);
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::UNSUBSCRIBE));

        // Inbound QoS 2 PUBLISH and PUBREL are processed at quota zero with PUBREC and PUBCOMP.
        $peer->sendPublish('events/inbound', 'incoming', qos: 2, packetId: 9);
        $client->loopOnce(0.0);

        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBREC));

        $peer->sendPubRel(9);
        $client->loopOnce(0.0);

        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBCOMP));

        // None of these exchanges released send quota, so the queued publish is still waiting.
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));
        $this->assertFalse($queued->isSettled());

        // DISCONNECT is sent and closes the connection at quota zero.
        $client->disconnect();

        $disconnects = $peer->receivedPacketsOfType(Mqtt5Wire::DISCONNECT);

        $this->assertCount(1, $disconnects);
        $this->assertSame(ReasonCode::SUCCESS->value, $disconnects[0]->decoded['reasonCode']);
        $this->assertFalse($client->isConnected());
    }

    /**
     * Inbound DISCONNECT is processed even when the send quota is exhausted and a queued publish is waiting.
     */
    public function testSendQuotaZeroProcessesInboundDisconnectWithoutReleasingQueuedPublish(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->autoAckPublish    = false;
        $peer->connackProperties = ['receiveMaximum' => 1];

        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $client->connect((new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(cleanStart: true)
        ));

        $inFlight = $client->publishWithOptions('events/quota', 'payload', 2);
        $queued   = $client->publishWithOptions('events/queued', 'queued', 1);

        $this->assertNotNull($inFlight);
        $this->assertNotNull($queued);
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));

        $peer->sendDisconnect(ReasonCode::NOT_AUTHORIZED->value, ['reasonString' => 'quota-zero disconnect']);
        $client->loopOnce(0.0);

        $disconnect = $client->getLastServerDisconnect();

        $this->assertNotNull($disconnect);
        $this->assertSame(ReasonCode::NOT_AUTHORIZED, $disconnect->reasonCode);
        $this->assertSame('quota-zero disconnect', $disconnect->reasonString);
        $this->assertFalse($client->isConnected());
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));
        $this->assertFalse($inFlight->isSettled());
        $this->assertFalse($queued->isSettled());
    }

    private function createClient(ScriptedPeer $peer, MemoryRepository $repository): Mqtt5Client
    {
        return new Mqtt5Client(
            Endpoint::createTcp('localhost', 1883),
            'send-quota-client',
            repository: $repository,
            transport: new FakePeerTransport($peer),
            clock: new FakeClock(1_700_000_000.0)
        );
    }
}
