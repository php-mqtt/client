<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\DisconnectOptions;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\Persistence\PendingIncomingPublish;
use PhpMqtt\Client\Persistence\PendingPublish;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\ReceivedMessage;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PhpMqtt\Client\SubscribeOptions;
use PhpMqtt\Client\Subscription;
use PhpMqtt\Client\SubscriptionOptions;
use PhpMqtt\Client\UnsubscribeOptions;
use PhpMqtt\Client\UserProperty;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Harness\FakePeerTransport;
use Tests\Harness\Mqtt5Wire;
use Tests\Harness\ScriptedPeer;

/**
 * Tests negotiated Maximum Packet Size enforcement for every outbound packet type.
 *
 * @package Tests\Unit\Mqtt5
 */
class Mqtt5PacketSizeConformanceTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public function oversizedOutboundPacketProvider(): array
    {
        return [
            'SUBSCRIBE' => ['subscribe'],
            'UNSUBSCRIBE' => ['unsubscribe'],
            'PUBREL' => ['pubrel'],
            'PUBACK' => ['puback'],
            'PUBREC' => ['pubrec'],
            'PUBCOMP' => ['pubcomp'],
            'DISCONNECT reason string' => ['disconnect-reason-string'],
            'DISCONNECT user property' => ['disconnect-user-property'],
            'AUTH' => ['auth'],
        ];
    }

    /**
     * @dataProvider oversizedOutboundPacketProvider
     */
    public function testOversizedOutboundPacketIsRejectedWithoutWritingOrLeavingDurableState(string $scenario): void
    {
        $peer       = new ScriptedPeer();
        $repository = new MemoryRepository();
        $transport  = new FakePeerTransport($peer);
        $client     = new Mqtt5Client(
            Endpoint::createTcp('localhost', 1883),
            'packet-size-client',
            repository: $repository,
            transport: $transport,
            clock: new FakeClock(1_700_000_000.0)
        );

        $peer->autoAckPublish     = false;
        $peer->autoAckSubscribe   = false;
        $peer->autoAckUnsubscribe = false;

        match ($scenario) {
            'subscribe' => $this->assertOversizedSubscribeRejected($peer, $client, $repository, $transport),
            'unsubscribe' => $this->assertOversizedUnsubscribeRejected($peer, $client, $repository, $transport),
            'pubrel' => $this->assertOversizedPubRelRejected($peer, $client, $repository, $transport),
            'puback' => $this->assertOversizedPubAckRejected($peer, $client, $repository, $transport),
            'pubrec' => $this->assertOversizedPubRecRejected($peer, $client, $repository, $transport),
            'pubcomp' => $this->assertOversizedPubCompRejected($peer, $client, $repository, $transport),
            'disconnect-reason-string' => $this->assertOversizedDisconnectRejected(
                $peer,
                $client,
                $repository,
                $transport,
                new DisconnectOptions(reasonString: str_repeat('r', 40)),
                'DISCONNECT reason string'
            ),
            'disconnect-user-property' => $this->assertOversizedDisconnectRejected(
                $peer,
                $client,
                $repository,
                $transport,
                new DisconnectOptions(userProperties: [new UserProperty('k', str_repeat('v', 40))]),
                'DISCONNECT user properties'
            ),
            'auth' => $this->assertOversizedAuthRejected($peer, $client, $transport),
            default => $this->fail(sprintf('Unknown oversized packet scenario [%s].', $scenario)),
        };
    }

    private function assertOversizedSubscribeRejected(
        ScriptedPeer $peer,
        Mqtt5Client $client,
        MemoryRepository $repository,
        FakePeerTransport $transport
    ): void
    {
        $peer->connackProperties = ['maximumPacketSize' => 32];
        $client->connect($this->settings(cleanStart: true));

        $writtenBefore = $this->writtenBytes($transport);

        try {
            $client->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions(
                'events/' . str_repeat('s', 80),
                1
            )));
            $this->fail('Expected an oversized SUBSCRIBE packet to be rejected.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('maximum packet size', $e->getMessage());
        }

        $this->assertSame($writtenBefore, $this->writtenBytes($transport));
        $this->assertSame([], $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE));
        $this->assertSame(0, $repository->countPendingOutgoing());
        $this->assertSame(0, $repository->countSubscriptions());
        $this->assertTrue($client->isConnected());
    }

    private function assertOversizedUnsubscribeRejected(
        ScriptedPeer $peer,
        Mqtt5Client $client,
        MemoryRepository $repository,
        FakePeerTransport $transport
    ): void
    {
        $peer->connackProperties = ['maximumPacketSize' => 32];
        $client->connect($this->settings(cleanStart: true));
        $repository->upsertSubscription((new Subscription('events/keep', 0))->toRecord());

        $writtenBefore = $this->writtenBytes($transport);

        try {
            $client->unsubscribeWithOptions(new UnsubscribeOptions(['events/' . str_repeat('u', 80)]));
            $this->fail('Expected an oversized UNSUBSCRIBE packet to be rejected.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('maximum packet size', $e->getMessage());
        }

        $this->assertSame($writtenBefore, $this->writtenBytes($transport));
        $this->assertSame([], $peer->receivedPacketsOfType(Mqtt5Wire::UNSUBSCRIBE));
        $this->assertSame(0, $repository->countPendingOutgoing());
        $this->assertSame(1, $repository->countSubscriptions());
        $this->assertTrue($client->isConnected());
    }

    private function assertOversizedPubRelRejected(
        ScriptedPeer $peer,
        Mqtt5Client $client,
        MemoryRepository $repository,
        FakePeerTransport $transport
    ): void
    {
        $pending = $repository->createPendingPublish(
            'events/qos2',
            'payload',
            QualityOfService::EXACTLY_ONCE,
            false
        );
        $time    = new \DateTimeImmutable('@1700000000');
        $repository->recordOutgoingTransmission($pending->messageId, $time);
        $repository->markOutgoingPublishReceived($pending->messageId, $time);
        $repository->recordOutgoingTransmission($pending->messageId, $time);

        $peer->connackSessionPresent = true;
        $peer->connackProperties     = ['maximumPacketSize' => 3];

        try {
            $client->connect($this->settings(cleanStart: false));
            $this->fail('Expected an oversized PUBREL replay to be rejected.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('maximum packet size', $e->getMessage());
        }

        $connects = $peer->receivedPacketsOfType(Mqtt5Wire::CONNECT);

        $this->assertCount(1, $connects);
        $this->assertSame($connects[0]->raw, implode('', $transport->written));
        $this->assertSame([], $peer->receivedPacketsOfType(Mqtt5Wire::PUBREL));
        $this->assertInstanceOf(PendingPublish::class, $repository->getPendingOutgoing($pending->messageId));
        $this->assertSame(1, $repository->countPendingOutgoing());
    }

    private function assertOversizedPubAckRejected(
        ScriptedPeer $peer,
        Mqtt5Client $client,
        MemoryRepository $repository,
        FakePeerTransport $transport
    ): void
    {
        $peer->connackProperties = ['maximumPacketSize' => 3];
        $client->connect($this->settings(cleanStart: true));
        $deliveries = [];
        $this->trackDeliveries($client, $deliveries);

        $writtenBefore = $this->writtenBytes($transport);

        $peer->sendPublish('events/incoming', 'payload', qos: 1, packetId: 9);

        try {
            $client->loopOnce(0.0);
            $this->fail('Expected an oversized PUBACK to be rejected.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('maximum packet size', $e->getMessage());
        }

        $this->assertSame($writtenBefore, $this->writtenBytes($transport));
        $this->assertSame([], $peer->receivedPacketsOfType(Mqtt5Wire::PUBACK));
        $this->assertSame([], $deliveries);
        $this->assertSame(0, $repository->countPendingIncoming());
        $this->assertFalse($client->isConnected());
    }

    private function assertOversizedPubRecRejected(
        ScriptedPeer $peer,
        Mqtt5Client $client,
        MemoryRepository $repository,
        FakePeerTransport $transport
    ): void
    {
        $peer->connackProperties = ['maximumPacketSize' => 3];
        $client->connect($this->settings(cleanStart: true));
        $deliveries = [];
        $this->trackDeliveries($client, $deliveries);

        $writtenBefore = $this->writtenBytes($transport);

        $peer->sendPublish('events/incoming', 'payload', qos: 2, packetId: 9);

        try {
            $client->loopOnce(0.0);
            $this->fail('Expected an oversized PUBREC to be rejected.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('maximum packet size', $e->getMessage());
        }

        $this->assertSame($writtenBefore, $this->writtenBytes($transport));
        $this->assertSame([], $peer->receivedPacketsOfType(Mqtt5Wire::PUBREC));
        $this->assertSame([], $deliveries);
        $this->assertSame(0, $repository->countPendingIncoming());
        $this->assertFalse($client->isConnected());
    }

    private function assertOversizedPubCompRejected(
        ScriptedPeer $peer,
        Mqtt5Client $client,
        MemoryRepository $repository,
        FakePeerTransport $transport
    ): void
    {
        $repository->insertPendingIncoming(new PendingIncomingPublish(
            messageId: 9,
            message: new ReceivedMessage(
                'events/incoming',
                'payload',
                QualityOfService::EXACTLY_ONCE,
                false,
                false,
                9
            ),
            receivedAt: new \DateTimeImmutable('@1700000000')
        ));

        $peer->connackSessionPresent = true;
        $peer->connackProperties     = ['maximumPacketSize' => 3];
        $client->connect($this->settings(cleanStart: false));
        $deliveries = [];
        $this->trackDeliveries($client, $deliveries);

        $writtenBefore = $this->writtenBytes($transport);

        $peer->sendPubRel(9);

        try {
            $client->loopOnce(0.0);
            $this->fail('Expected an oversized PUBCOMP to be rejected.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('maximum packet size', $e->getMessage());
        }

        $this->assertSame($writtenBefore, $this->writtenBytes($transport));
        $this->assertSame([], $peer->receivedPacketsOfType(Mqtt5Wire::PUBCOMP));
        $this->assertSame([], $deliveries);
        $this->assertInstanceOf(PendingIncomingPublish::class, $repository->getPendingIncoming(9));
        $this->assertSame(1, $repository->countPendingIncoming());
        $this->assertFalse($client->isConnected());
    }

    private function assertOversizedDisconnectRejected(
        ScriptedPeer $peer,
        Mqtt5Client $client,
        MemoryRepository $repository,
        FakePeerTransport $transport,
        DisconnectOptions $options,
        string $description
    ): void
    {
        $peer->connackProperties = ['maximumPacketSize' => 10];
        $client->connect($this->settings(cleanStart: true, sessionExpiryInterval: 60));

        $writtenBefore = $this->writtenBytes($transport);
        $metadata      = $repository->getSessionMetadata();

        try {
            $client->disconnectWithOptions($options);
            $this->fail(sprintf('Expected oversized %s to be rejected.', $description));
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('maximum packet size', $e->getMessage());
        }

        $this->assertSame($writtenBefore, $this->writtenBytes($transport));
        $this->assertSame([], $peer->receivedPacketsOfType(Mqtt5Wire::DISCONNECT));
        $this->assertTrue($client->isConnected());
        $this->assertEquals($metadata, $repository->getSessionMetadata());
        $this->assertNull($repository->getSessionMetadata()?->sessionExpiresAt);
    }

    private function assertOversizedAuthRejected(ScriptedPeer $peer, Mqtt5Client $client, FakePeerTransport $transport): void
    {
        $peer->connackProperties = [
            'maximumPacketSize'    => 10,
            'authenticationMethod' => 'SCRAM-SHA-1',
        ];
        $client->connect((new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(
            cleanStart: true,
            authenticationMethod: 'SCRAM-SHA-1',
            authenticationData: str_repeat('a', 80)
        )));

        $writtenBefore = $this->writtenBytes($transport);

        try {
            $client->reauthenticate();
            $this->fail('Expected an oversized AUTH packet to be rejected.');
        } catch (ProtocolViolationException $e) {
            $this->assertStringContainsString('maximum packet size', $e->getMessage());
        }

        $disconnects = $peer->receivedPacketsOfType(Mqtt5Wire::DISCONNECT);

        $this->assertNotSame($writtenBefore, $this->writtenBytes($transport));
        $this->assertCount(1, $disconnects);
        $this->assertSame(ReasonCode::PROTOCOL_ERROR->value, $disconnects[0]->decoded['reasonCode']);
        $this->assertSame([], $peer->receivedPacketsOfType(Mqtt5Wire::AUTH));
        $this->assertFalse($client->isConnected());
    }

    /**
     * @param array<int, array{0: string, 1: string}> $deliveries
     */
    private function trackDeliveries(Mqtt5Client $client, array &$deliveries): void
    {
        $client->registerMessageReceivedEventHandler(static function (Mqtt5Client $mqtt, string $topic, string $message) use (&$deliveries): void {
            $deliveries[] = [$topic, $message];
        });
    }

    private function settings(bool $cleanStart, int $sessionExpiryInterval = 0): ConnectionSettings
    {
        return (new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(
            cleanStart: $cleanStart,
            sessionExpiryInterval: $sessionExpiryInterval
        ));
    }

    private function writtenBytes(FakePeerTransport $transport): string
    {
        return implode('', $transport->written);
    }
}
