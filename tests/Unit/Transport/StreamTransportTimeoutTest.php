<?php

declare(strict_types=1);

namespace Tests\Unit\Transport;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\Runtime\SystemClock;
use PhpMqtt\Client\Transport\StreamTransport;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Tests blocking stream reads against silent peers and socket deadlines.
 *
 * @package Tests\Unit\Transport
 */
class StreamTransportTimeoutTest extends TestCase
{
    public function testBlockingReadTimesOutForSilentPeer(): void
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        $this->assertIsResource($pair[0]);
        $this->assertIsResource($pair[1]);

        stream_set_blocking($pair[0], false);

        $transport = new class (Endpoint::createTcp('localhost', 1883), new NullLogger(), new SystemClock()) extends StreamTransport {
            public function attach($socket, ConnectionSettings $settings): void
            {
                $this->socket   = $socket;
                $this->settings = $settings;
            }
        };

        $transport->attach($pair[0], (new ConnectionSettings())->setSocketTimeout(1));

        $startedAt = microtime(true);

        try {
            $transport->read(1);
            $this->fail('Expected a DataTransferException when the peer sends no data.');
        } catch (DataTransferException) {
            $this->assertLessThan(3.0, microtime(true) - $startedAt);
        } finally {
            fclose($pair[0]);
            fclose($pair[1]);
        }
    }
}
