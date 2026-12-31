<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Message;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\PublishedMessage;
use PhpMqtt\Client\QualityOfService;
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
        $client     = new class (Endpoint::createTcp('localhost', 1883), 'test', Mqtt3ProtocolVersion::MQTT_3_1_1, repository: $repository, transport: $transport, clock: new FakeClock(1000.0)) extends Mqtt3Client {
            protected function performConnectionHandshake(bool $useCleanSession = false): void
            {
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
        $message = new PublishedMessage(
            messageId: 42,
            topicName: 'test',
            message: 'temp',
            qualityOfService: QualityOfService::EXACTLY_ONCE,
            retain: false
        );
        $repository->addPendingOutgoingMessage($message);
        $message->setLastSentAt(new \DateTime('@0'));
        $client->retry();
        $client->receive((new Message(MessageType::PUBLISH_RECEIPT))->setMessageId(42));
        $message->setLastSentAt(new \DateTime('@0'));
        $client->retry();

        $this->assertSame(['3c0c000474657374002a74656d70', '6202002a', '6202002a'], array_map('bin2hex', $transport->written));
        $this->assertSame(3, $message->getSendingAttempts());
        $client->receive((new Message(MessageType::PUBLISH_COMPLETE))->setMessageId(42));
        $this->assertSame(0, $repository->countPendingOutgoingMessages());
    }
}
