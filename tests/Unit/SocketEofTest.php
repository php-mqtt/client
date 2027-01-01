<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\Logger;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\Transport\StreamTransport;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;

class SocketEofTest extends TestCase
{
    public function testDetectedEofClearsConnectionState(): void
    {
        $logger    = new Logger('localhost', 1883, 'test');
        $transport = new class (Endpoint::createTcp('localhost', 1883), $logger, new FakeClock()) extends StreamTransport {
            public function connect(ConnectionSettings $settings): void
            {
                $this->settings = $settings;
                $this->socket   = fopen('php://temp', 'r+');
                fread($this->socket, 1);
            }
        };
        $client = new class (Endpoint::createTcp('localhost', 1883), 'test', Mqtt3ProtocolVersion::MQTT_3_1_1, transport: $transport, clock: new FakeClock()) extends Mqtt3Client {
            protected function performConnectionHandshake(bool $useCleanSession = false): void
            {
                // The test double skips the network handshake to exercise EOF detection directly.
            }
        };

        $client->connect();
        $this->assertTrue($client->isConnected());
        $this->expectException(DataTransferException::class);

        try {
            $client->loopOnce(0.0);
        } finally {
            $this->assertFalse($client->isConnected());
        }
    }
}
