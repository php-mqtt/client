<?php

declare(strict_types=1);

namespace Tests\Unit\Transport;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Runtime\SystemClock;
use PhpMqtt\Client\TlsSettings;
use PhpMqtt\Client\Transport\StreamTransport;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Tests direct TLS hostname verification and the peerName override.
 *
 * @package Tests\Unit\Transport
 */
class DirectTlsPeerNameTest extends TestCase
{
    /** @var array<int, resource> */
    private array $processes = [];

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            @proc_terminate($process);
            @proc_close($process);
        }

        parent::tearDown();
    }

    public function testDirectTlsHostnameMismatchFailsTlsVerification(): void
    {
        if (!extension_loaded('openssl')) {
            $this->markTestSkipped('The openssl extension is required for TLS fixture generation.');
        }

        $port      = $this->startPeer('wrong.example');
        $transport = new StreamTransport(
            Endpoint::createTls(
                '127.0.0.1',
                $port,
                new TlsSettings(allowSelfSigned: true),
            ),
            new NullLogger(),
            new SystemClock(),
        );

        try {
            $transport->connect((new ConnectionSettings())->setConnectTimeout(2)->setSocketTimeout(2));
            $this->fail('Expected the broker certificate hostname mismatch to fail TLS verification.');
        } catch (ConnectingToBrokerFailedException $exception) {
            $this->assertSame(
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_TLS_ERROR,
                $exception->getCode()
            );
            $this->assertStringContainsString('TLS error', $exception->getMessage());
        }

        $this->assertFalse($transport->isConnected());
    }

    public function testDirectTlsHostnameMismatchCanBeOverriddenWithPeerName(): void
    {
        if (!extension_loaded('openssl')) {
            $this->markTestSkipped('The openssl extension is required for TLS fixture generation.');
        }

        $port      = $this->startPeer('wrong.example');
        $transport = new StreamTransport(
            Endpoint::createTls(
                '127.0.0.1',
                $port,
                new TlsSettings(
                    allowSelfSigned: true,
                    peerName: 'wrong.example',
                ),
            ),
            new NullLogger(),
            new SystemClock(),
        );

        $transport->connect((new ConnectionSettings())->setConnectTimeout(2)->setSocketTimeout(2));

        $this->assertTrue($transport->isConnected());

        $transport->close();
    }

    private function startPeer(string $commonName): int
    {
        $command = [PHP_BINARY, __DIR__ . '/Fixtures/tls_peer.php', $commonName];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $this->processes[] = $process;

        $portLine = fgets($pipes[1]);
        $this->assertIsString($portLine);
        $port = (int) trim($portLine);
        $this->assertGreaterThan(0, $port);

        return $port;
    }
}
