<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\MqttClient;
use PHPUnit\Framework\TestCase;

class SocketReadinessTest extends TestCase
{
    public function testIdleWaitStillRunsKeepAlive(): void
    {
        $client = new class ('localhost') extends MqttClient {
            public $peer;

            protected function establishSocketConnection(): void
            {
                [$this->socket, $this->peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
                stream_set_blocking($this->socket, false);
                stream_set_blocking($this->peer, false);
            }

            protected function performConnectionHandshake(bool $useCleanSession = false): void
            {
            }

            protected function nextPingAt(): float
            {
                return 0;
            }
        };
        $client->connect();
        $client->loopOnce(microtime(true), true, 1000);
        $this->assertSame("\xc0\x00", fread($client->peer, 2));
    }

    public function testLoopReadsDataArrivingAfterTheInitialRead(): void
    {
        $client = new class ('localhost') extends MqttClient {
            public $peer;

            protected function establishSocketConnection(): void
            {
                [$this->socket, $this->peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
                stream_set_blocking($this->socket, false);
            }

            protected function performConnectionHandshake(bool $useCleanSession = false): void
            {
            }

            protected function readAllAvailableDataFromSocket(bool $withAutoReconnectIfConfigured = false): string
            {
                $data = parent::readAllAvailableDataFromSocket($withAutoReconnectIfConfigured);
                if ($data === '') {
                    // Simulate a PINGRESP arriving just as the client starts waiting.
                    fwrite($this->peer, "\xd0\x00");
                }

                return $data;
            }
        };
        $client->connect();
        $client->loopOnce(microtime(true), true, 1000);
        $this->assertSame(2, $client->getReceivedBytes());
    }
}
