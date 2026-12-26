<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\MqttClient;
use PHPUnit\Framework\TestCase;

/**
 * Tests the CONNECT deadline against a silent or partially responding TCP peer.
 *
 * @package Tests\Unit
 */
class HandshakeTimeoutTest extends TestCase
{
    public function incompleteResponses(): array
    {
        return [
            'silent peer' => [''],
            'incomplete CONNACK' => ["\x20\x02\x00"],
        ];
    }

    /**
     * @dataProvider incompleteResponses
     */
    public function testConnectionTimeoutAppliesToTheWholeConnack(string $response): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $socket = stream_socket_client('tcp://' . stream_socket_get_name($server, false));
        $peer   = stream_socket_accept($server);
        fclose($server);
        stream_set_blocking($socket, false);

        $client = new class ($socket) extends MqttClient {
            public function __construct(private $connection)
            {
                parent::__construct('localhost');
            }

            protected function establishSocketConnection(): void
            {
                $this->socket = $this->connection;
            }
        };

        if ($response !== '') {
            fwrite($peer, $response);
        }

        $this->expectException(ConnectingToBrokerFailedException::class);
        $this->expectExceptionCode(ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_BROKER_UNAVAILABLE);
        try {
            $client->connect((new ConnectionSettings())->setConnectTimeout(1));
        } finally {
            fclose($peer);
            $this->assertFalse($client->isConnected());
        }
    }
}
