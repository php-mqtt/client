<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Fakes\FakeTransport;

class PingReconnectTest extends TestCase
{
    public function testNewConnectionDoesNotInheritAnOutstandingPing(): void
    {
        $clock     = new FakeClock(1000.0);
        $transport = new FakeTransport();
        $client    = new class (Endpoint::createTcp('localhost', 1883), 'test', Mqtt3ProtocolVersion::MQTT_3_1_1, transport: $transport, clock: $clock) extends Mqtt3Client {
            protected function performConnectionHandshake(bool $useCleanSession = false): void
            {
                // The test double skips the network handshake to exercise ping state directly.
            }

            public function expectPingResponse(): void
            {
                $this->getRuntime()->getPingTimer()->expectPingResponse();
            }

            public function checkPing(): void
            {
                $this->handlePingTimeout();
            }
        };

        $client->connect();
        $client->expectPingResponse();
        $clock->advance(20);
        $client->connect();
        $client->checkPing();

        $this->assertTrue($client->isConnected());
    }
}
