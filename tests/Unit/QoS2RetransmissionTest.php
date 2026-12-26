<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\Message;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\MqttClient;
use PhpMqtt\Client\PublishedMessage;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PHPUnit\Framework\TestCase;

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
        $client     = new class ('localhost', 1883, 'test', MqttClient::MQTT_3_1_1, $repository) extends MqttClient {
            public array $packets = [];

            protected function establishSocketConnection(): void
            {
                $this->socket = fopen('php://temp', 'w+');
            }

            protected function performConnectionHandshake(bool $useCleanSession = false): void
            {
            }

            protected function writeToSocket(string $data, ?int $length = null): void
            {
                $this->packets[] = bin2hex($data);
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
        $message = new PublishedMessage(42, 'test', 'temp', 2, false);
        $repository->addPendingOutgoingMessage($message);
        $message->setLastSentAt(new \DateTime('@0'));
        $client->retry();
        $client->receive((new Message(MessageType::PUBLISH_RECEIPT()))->setMessageId(42));
        $message->setLastSentAt(new \DateTime('@0'));
        $client->retry();

        $this->assertSame(['3c0c000474657374002a74656d70', '6202002a', '6202002a'], $client->packets);
        $this->assertSame(3, $message->getSendingAttempts());
        $client->receive((new Message(MessageType::PUBLISH_COMPLETE()))->setMessageId(42));
        $this->assertSame(0, $repository->countPendingOutgoingMessages());
    }
}
