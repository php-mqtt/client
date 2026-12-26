<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\MqttClient;
use PHPUnit\Framework\TestCase;

class SocketEofTest extends TestCase
{
    public function testDetectedEofClearsConnectionState(): void
    {
        $client = new class ('localhost') extends MqttClient {
            protected function establishSocketConnection(): void
            {
                $this->socket = fopen('php://temp', 'r+');
                fread($this->socket, 1);
            }

            protected function performConnectionHandshake(bool $useCleanSession = false): void
            {
            }
        };
        $client->connect();
        $this->assertTrue($client->isConnected());
        $this->expectException(\PhpMqtt\Client\Exceptions\DataTransferException::class);

        try {
            $client->loopOnce(microtime(true));
        } finally {
            $this->assertFalse($client->isConnected());
        }
    }
}
