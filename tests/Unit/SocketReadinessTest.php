<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Logger;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\Transport\StreamTransport;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;

class SocketReadinessTest extends TestCase
{
    public function testIdleWaitStillRunsKeepAlive(): void
    {
        $clock     = new FakeClock(1000.0);
        $transport = $this->socketPairTransport($clock);
        $client    = new class (Endpoint::createTcp('localhost', 1883), 'test', Mqtt3ProtocolVersion::MQTT_3_1_1, transport: $transport, clock: $clock) extends Mqtt3Client {
            protected function performConnectionHandshake(bool $useCleanSession = false): void
            {
                // The test double skips the network handshake to exercise socket readiness directly.
            }
        };

        $client->connect();
        $client->loopOnce(0.0, true, 1000);

        $this->assertSame("\xc0\x00", fread($transport->peer, 2));
    }

    public function testLoopReadsDataArrivingAfterTheInitialRead(): void
    {
        $clock     = new FakeClock();
        $transport = $this->socketPairTransport($clock);
        $client    = new class (Endpoint::createTcp('localhost', 1883), 'test', Mqtt3ProtocolVersion::MQTT_3_1_1, transport: $transport, clock: $clock) extends Mqtt3Client {
            public $peer;

            protected function performConnectionHandshake(bool $useCleanSession = false): void
            {
                // The test double skips the network handshake to control the peer socket directly.
            }

            protected function readAllAvailableDataFromSocket(bool $withAutoReconnectIfConfigured = false): string
            {
                $data = parent::readAllAvailableDataFromSocket($withAutoReconnectIfConfigured);
                if ($data === '' && $this->peer !== null) {
                    // Simulate a PINGRESP arriving just as the client starts waiting.
                    fwrite($this->peer, "\xd0\x00");
                }

                return $data;
            }
        };
        $client->connect();
        $client->peer = $transport->peer;
        $client->loopOnce(0.0, true, 1000);

        $this->assertSame(2, $client->getReceivedBytes());
    }

    private function socketPairTransport(FakeClock $clock): StreamTransport
    {
        $logger = new Logger('localhost', 1883, 'test');

        return new class (Endpoint::createTcp('localhost', 1883), $logger, $clock) extends StreamTransport {
            /** @var resource|null */
            public $peer;

            public function connect(ConnectionSettings $settings): void
            {
                $this->settings = $settings;
                [$this->socket, $this->peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
                stream_set_blocking($this->socket, false);
                stream_set_blocking($this->peer, false);
            }
        };
    }
}
