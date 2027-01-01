<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Message;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Fakes\FakeTransport;

/**
 * Tests outbound QoS 2 retries on both sides of PUBREC.
 *
 * @package Tests\Unit
 */
class QoS2RetransmissionTest extends TestCase
{
    public function testRetrySwitchesFromPublishToPubRelAfterPubRec(): void
    {
        $repository = new MemoryRepository();
        $transport  = new FakeTransport();
        $clock      = new FakeClock(1000.0);
        $clockRef   = $clock;
        $client     = new class (Endpoint::createTcp('localhost', 1883), 'test', Mqtt3ProtocolVersion::MQTT_3_1_1, repository: $repository, transport: $transport, clock: $clockRef) extends Mqtt3Client {
            protected function performConnectionHandshake(bool $useCleanSession = false): void
            {
                // Connection handshake is intentionally skipped for this retry test.
            }

            public function receive(Message $message): void
            {
                $this->handleMessage($message);
            }

            public function retry(): void
            {
                $this->resendPendingMessages();
            }
        };
        $client->connect();

        $pending = $repository->createPendingPublish('test', 'temp', 2, false);
        $repository->recordOutgoingTransmission($pending->messageId, new \DateTimeImmutable('@900'));

        $client->retry();
        $client->receive((new Message(MessageType::PUBLISH_RECEIPT))->setMessageId($pending->messageId));

        $clock->advance(30.0);
        $client->retry();

        $this->assertSame(['3c0c000474657374000174656d70', '62020001', '62020001'], array_map('bin2hex', $transport->written));

        $record = $repository->getPendingOutgoing($pending->messageId);
        $this->assertSame(4, $record?->sendAttempts);

        $client->receive((new Message(MessageType::PUBLISH_COMPLETE))->setMessageId($pending->messageId));
        $this->assertSame(0, $repository->countPendingOutgoing());
    }

    public function testRetrySendsPubRelInPubRecReceiptOrder(): void
    {
        $repository = new MemoryRepository();
        $transport  = new FakeTransport();
        $clock      = new FakeClock(1000.0);
        $clockRef   = $clock;
        $client     = new class (Endpoint::createTcp('localhost', 1883), 'test', Mqtt3ProtocolVersion::MQTT_3_1_1, repository: $repository, transport: $transport, clock: $clockRef) extends Mqtt3Client {
            protected function performConnectionHandshake(bool $useCleanSession = false): void
            {
                // Connection handshake is intentionally skipped for this retry test.
            }

            public function retry(): void
            {
                $this->resendPendingMessages();
            }
        };
        $client->connect();

        $first  = $repository->createPendingPublish('test/first', 'one', 2, false);
        $second = $repository->createPendingPublish('test/second', 'two', 2, false);
        $old    = new \DateTimeImmutable('@900');

        foreach ([$first, $second] as $pending) {
            $repository->recordOutgoingTransmission($pending->messageId, $old);
        }

        // PUBREC for the second publish arrives first, then for the first.
        $repository->markOutgoingPublishReceived($second->messageId, $old);
        $repository->markOutgoingPublishReceived($first->messageId, $old);

        $transport->written = [];
        $client->retry();

        $this->assertSame(
            ['6202' . sprintf('%04x', $second->messageId), '6202' . sprintf('%04x', $first->messageId)],
            array_map('bin2hex', $transport->written)
        );
    }
}
