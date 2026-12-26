<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\MqttClient;
use PHPUnit\Framework\TestCase;

class PingReconnectTest extends TestCase
{
    public function testNewConnectionDoesNotInheritAnOutstandingPing(): void
    {
        $client = new class ('localhost') extends MqttClient {
            protected function establishSocketConnection(): void
            {
                $this->socket = fopen('php://temp', 'w+');
            }

            protected function performConnectionHandshake(bool $useCleanSession = false): void
            {
            }

            public function checkPing(): void
            {
                $this->handlePingTimeout();
            }
        };
        $client->connect();
        $deadline = new \ReflectionProperty(MqttClient::class, 'pingResponseExpectedUntil');
        if (PHP_VERSION_ID < 80100) {
            $deadline->setAccessible(true);
        }
        $deadline->setValue($client, microtime(true) - 1);

        $client->connect();
        $client->checkPing();
        $this->assertTrue($client->isConnected());
    }
}
