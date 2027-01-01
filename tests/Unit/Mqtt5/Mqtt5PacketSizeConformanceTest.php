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
        $peer      = new ScriptedPeer();
        $repository = new MemoryRepository();
        $transport = new FakePeerTransport($peer);
        $client    = new Mqtt5Client(
            Endpoint::createTcp('localhost', 1883),
            'packet-size-client',
            repository: $repository,
            transport: $transport,
            clock: new FakeClock(1_700_000_000.0)
        );

        $peer->autoAckPublish     = false;
        $peer->autoAckSubscribe   = false;
        $peer->autoAckUnsubscribe = false;

        switch ($scenario) {
            case 'subscribe':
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
                break;

            case 'unsubscribe':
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
                break;

            case 'pubrel':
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
                break;

            case 'puback':
                $peer->connackProperties = ['maximumPacketSize' => 3];
                $client->connect($this->settings(cleanStart: true));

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
                $this->assertSame(0, $repository->countPendingIncoming());
                $this->assertFalse($client->isConnected());
                break;

            case 'pubrec':
                $peer->connackProperties = ['maximumPacketSize' => 3];
                $client->connect($this->settings(cleanStart: true));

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
                $this->assertSame(0, $repository->countPendingIncoming());
                $this->assertFalse($client->isConnected());
                break;

            case 'pubcomp':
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
                $this->assertSame(0, $repository->countPendingIncoming());
                $this->assertFalse($client->isConnected());
                break;

            case 'disconnect-reason-string':
                $peer->connackProperties = ['maximumPacketSize' => 10];
                $client->connect($this->settings(cleanStart: true, sessionExpiryInterval: 60));

                $writtenBefore = $this->writtenBytes($transport);
                $metadata     = $repository->getSessionMetadata();

                try {
                    $client->disconnectWithOptions(new DisconnectOptions(
                        reasonString: str_repeat('r', 40)
                    ));
                    $this->fail('Expected an oversized DISCONNECT reason string to be rejected.');
                } catch (ProtocolViolationException $e) {
                    $this->assertStringContainsString('maximum packet size', $e->getMessage());
                }

                $this->assertSame($writtenBefore, $this->writtenBytes($transport));
                $this->assertSame([], $peer->receivedPacketsOfType(Mqtt5Wire::DISCONNECT));
                $this->assertTrue($client->isConnected());
                $this->assertEquals($metadata, $repository->getSessionMetadata());
                $this->assertNull($repository->getSessionMetadata()?->sessionExpiresAt);
                break;

            case 'disconnect-user-property':
                $peer->connackProperties = ['maximumPacketSize' => 10];
                $client->connect($this->settings(cleanStart: true, sessionExpiryInterval: 60));

                $writtenBefore = $this->writtenBytes($transport);
                $metadata     = $repository->getSessionMetadata();

                try {
                    $client->disconnectWithOptions(new DisconnectOptions(
                        userProperties: [new UserProperty('k', str_repeat('v', 40))]
                    ));
                    $this->fail('Expected oversized DISCONNECT user properties to be rejected.');
                } catch (ProtocolViolationException $e) {
                    $this->assertStringContainsString('maximum packet size', $e->getMessage());
                }

                $this->assertSame($writtenBefore, $this->writtenBytes($transport));
                $this->assertSame([], $peer->receivedPacketsOfType(Mqtt5Wire::DISCONNECT));
                $this->assertTrue($client->isConnected());
                $this->assertEquals($metadata, $repository->getSessionMetadata());
                $this->assertNull($repository->getSessionMetadata()?->sessionExpiresAt);
                break;

            case 'auth':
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

                $this->assertSame($writtenBefore, $this->writtenBytes($transport));
                $this->assertSame([], $peer->receivedPacketsOfType(Mqtt5Wire::AUTH));
                $this->assertFalse($client->isConnected());
                break;

            default:
                $this->fail(sprintf('Unknown oversized packet scenario [%s].', $scenario));
        }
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
