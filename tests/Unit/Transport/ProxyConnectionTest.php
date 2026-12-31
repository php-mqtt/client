<?php

declare(strict_types=1);

namespace Tests\Unit\Transport;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\ProxySettings;
use PhpMqtt\Client\Runtime\SystemClock;
use PhpMqtt\Client\Transport\StreamTransport;
use PhpMqtt\Client\Transport\WebSocketTransport;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Fakes\RecordingLogger;

/**
 * Tests HTTP CONNECT proxy tunneling for the stream transport.
 *
 * @package Tests\Unit\Transport
 */
class ProxyConnectionTest extends TestCase
{
    /** @var array<int, resource> */
    private array $processes = [];

    /** @var string[] */
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            @proc_terminate($process);
            @proc_close($process);
        }

        foreach ($this->temporaryFiles as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function testConnectSendsConnectRequestWithBasicAuthAndDoesNotLogCredentials(): void
    {
        $requestFile = $this->temporaryFile();
        $proxyPort   = $this->startPeer('success', $requestFile);
        $logger      = new RecordingLogger();

        $transport = $this->createTransport('broker.example.com', 8883, $logger);
        $transport->connect(
            (new ConnectionSettings())
                ->setConnectTimeout(2)
                ->setSocketTimeout(2)
                ->setProxy(new ProxySettings('127.0.0.1', $proxyPort, 'proxy-user', 'proxy-secret'))
        );

        $this->assertTrue($transport->isConnected());

        $request = (string) file_get_contents($requestFile);
        $this->assertStringStartsWith("CONNECT broker.example.com:8883 HTTP/1.1\r\n", $request);
        $this->assertStringContainsString("Host: broker.example.com:8883\r\n", $request);
        $this->assertStringContainsString(
            'Proxy-Authorization: Basic ' . base64_encode('proxy-user:proxy-secret') . "\r\n",
            $request
        );
        $this->assertStringEndsWith("\r\n\r\n", $request);

        $this->assertStringNotContainsString('proxy-secret', $logger->allText());
        $this->assertStringNotContainsString(base64_encode('proxy-user:proxy-secret'), $logger->allText());

        $transport->close();
    }

    public function testConnectWithoutCredentialsOmitsProxyAuthorization(): void
    {
        $requestFile = $this->temporaryFile();
        $proxyPort   = $this->startPeer('success', $requestFile);

        $transport = $this->createTransport('broker.example.com', 1883, new NullLogger());
        $transport->connect(
            (new ConnectionSettings())
                ->setConnectTimeout(2)
                ->setSocketTimeout(2)
                ->setProxy(new ProxySettings('127.0.0.1', $proxyPort))
        );

        $request = (string) file_get_contents($requestFile);
        $this->assertStringNotContainsString('Proxy-Authorization:', $request);
        $this->assertStringContainsString("Host: broker.example.com:1883\r\n", $request);

        $transport->close();
    }

    /**
     * @dataProvider scopedIpv6BrokerHostProvider
     */
    public function testConnectEncodesScopedIpv6BrokerAuthority(string $host, string $expectedAuthority): void
    {
        $requestFile = $this->temporaryFile();
        $proxyPort   = $this->startPeer('success', $requestFile);

        $transport = $this->createTransport($host, 8883, new NullLogger());
        $transport->connect(
            (new ConnectionSettings())
                ->setConnectTimeout(2)
                ->setSocketTimeout(2)
                ->setProxy(new ProxySettings('127.0.0.1', $proxyPort))
        );

        $request = (string) file_get_contents($requestFile);
        $this->assertStringStartsWith("CONNECT {$expectedAuthority} HTTP/1.1\r\n", $request);
        $this->assertStringContainsString("Host: {$expectedAuthority}\r\n", $request);

        $transport->close();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public function scopedIpv6BrokerHostProvider(): array
    {
        return [
            'unbracketed raw zone' => ['fe80::1%eth0', '[fe80::1%25eth0]:8883'],
            'bracketed raw zone' => ['[fe80::1%eth0]', '[fe80::1%25eth0]:8883'],
            'raw zone starting with 25' => ['fe80::1%25eth0', '[fe80::1%2525eth0]:8883'],
        ];
    }

    public function testConnectBracketsIpv6BrokerAuthority(): void
    {
        $requestFile = $this->temporaryFile();
        $proxyPort   = $this->startPeer('success', $requestFile);

        $transport = $this->createTransport('::1', 1883, new NullLogger());
        $transport->connect(
            (new ConnectionSettings())
                ->setConnectTimeout(2)
                ->setSocketTimeout(2)
                ->setProxy(new ProxySettings('127.0.0.1', $proxyPort))
        );

        $request = (string) file_get_contents($requestFile);
        $this->assertStringStartsWith("CONNECT [::1]:1883 HTTP/1.1\r\n", $request);
        $this->assertStringContainsString("Host: [::1]:1883\r\n", $request);

        $transport->close();
    }

    public function testConnectDoesNotConsumeBytesAfterProxyResponseHeaders(): void
    {
        $requestFile = $this->temporaryFile();
        $proxyPort   = $this->startPeer('success-trailing', $requestFile);

        $transport = $this->createTransport('broker.example.com', 1883, new NullLogger());
        $transport->connect(
            (new ConnectionSettings())
                ->setConnectTimeout(2)
                ->setSocketTimeout(2)
                ->setProxy(new ProxySettings('127.0.0.1', $proxyPort))
        );

        $this->assertSame('EXTRA', $transport->read(5, false, 1.0));

        $transport->close();
    }

    public function testConnectAcceptsAny2xxTunnelStatus(): void
    {
        $requestFile = $this->temporaryFile();
        $proxyPort   = $this->startPeer('status-204', $requestFile);

        $transport = $this->createTransport('broker.example.com', 1883, new NullLogger());
        $transport->connect(
            (new ConnectionSettings())
                ->setConnectTimeout(2)
                ->setSocketTimeout(2)
                ->setProxy(new ProxySettings('127.0.0.1', $proxyPort))
        );

        $this->assertTrue($transport->isConnected());

        $transport->close();
    }

    public function testConnectHandlesFragmentedProxyResponse(): void
    {
        $requestFile = $this->temporaryFile();
        $proxyPort   = $this->startPeer('fragmented-response', $requestFile);

        $transport = $this->createTransport('broker.example.com', 1883, new NullLogger());
        $transport->connect(
            (new ConnectionSettings())
                ->setConnectTimeout(2)
                ->setSocketTimeout(2)
                ->setProxy(new ProxySettings('127.0.0.1', $proxyPort))
        );

        $this->assertTrue($transport->isConnected());

        $transport->close();
    }

    public function testConnectPreservesTrailingBytesFromCoalescedProxyResponse(): void
    {
        $requestFile = $this->temporaryFile();
        $proxyPort   = $this->startPeer('coalesced-response-trailing', $requestFile);

        $transport = $this->createTransport('broker.example.com', 1883, new NullLogger());
        $transport->connect(
            (new ConnectionSettings())
                ->setConnectTimeout(2)
                ->setSocketTimeout(2)
                ->setProxy(new ProxySettings('127.0.0.1', $proxyPort))
        );

        $this->assertSame('EXTRA', $transport->read(5, false, 1.0));

        $transport->close();
    }

    public function testConnectAcceptsExactMaximumProxyHeaderSize(): void
    {
        $requestFile = $this->temporaryFile();
        $proxyPort   = $this->startPeer('exact-max-headers', $requestFile);

        $transport = $this->createTransport('broker.example.com', 1883, new NullLogger());
        $transport->connect(
            (new ConnectionSettings())
                ->setConnectTimeout(2)
                ->setSocketTimeout(2)
                ->setProxy(new ProxySettings('127.0.0.1', $proxyPort))
        );

        $this->assertTrue($transport->isConnected());

        $transport->close();
    }

    public function testConnectRejectsProxyHeadersExceedingMaximumByOneByte(): void
    {
        $requestFile = $this->temporaryFile();
        $proxyPort   = $this->startPeer('oversized-headers-by-one', $requestFile);

        $transport = $this->createTransport('broker.example.com', 1883, new NullLogger());

        try {
            $transport->connect(
                (new ConnectionSettings())
                    ->setConnectTimeout(2)
                    ->setSocketTimeout(2)
                    ->setProxy(new ProxySettings('127.0.0.1', $proxyPort))
            );
            $this->fail('Expected oversized proxy headers to be rejected.');
        } catch (ConnectingToBrokerFailedException $exception) {
            $this->assertSame(
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_PROXY_ERROR,
                $exception->getCode()
            );
            $this->assertStringContainsString('exceed the maximum size', $exception->getMessage());
        }

        $this->assertFalse($transport->isConnected());
    }

    public function testConnectCompletesLargeConnectRequestThroughPartialWrites(): void
    {
        $requestFile = $this->temporaryFile();
        $proxyPort   = $this->startPeer('delayed-read', $requestFile);

        $username  = str_repeat('u', 262_144);
        $password  = str_repeat('p', 262_144);
        $transport = $this->createTransport('broker.example.com', 8883, new NullLogger());

        $transport->connect(
            (new ConnectionSettings())
                ->setConnectTimeout(5)
                ->setSocketTimeout(5)
                ->setProxy(new ProxySettings('127.0.0.1', $proxyPort, $username, $password))
        );

        $expected = "CONNECT broker.example.com:8883 HTTP/1.1\r\n"
            . "Host: broker.example.com:8883\r\n"
            . 'Proxy-Authorization: Basic ' . base64_encode($username . ':' . $password) . "\r\n\r\n";

        $this->assertSame($expected, (string) file_get_contents($requestFile));
        $this->assertTrue($transport->isConnected());

        $transport->close();
    }

    /**
     * @medium
     */
    public function testConnectRetriesInterruptedStreamSelectUntilDeadline(): void
    {
        if (!function_exists('pcntl_async_signals') || !function_exists('pcntl_alarm') || !defined('SIGALRM')) {
            $this->markTestSkipped('The pcntl extension is required to interrupt stream_select().');
        }

        $requestFile = $this->temporaryFile();
        $proxyPort   = $this->startPeer('silent', $requestFile);
        $transport   = $this->createTransport('broker.example.com', 1883, new NullLogger());

        $previousAsyncSignals = pcntl_async_signals(true);
        pcntl_signal(SIGALRM, static function (): void {
        });
        pcntl_alarm(1);

        $startedAt = microtime(true);

        try {
            $transport->connect(
                (new ConnectionSettings())
                    ->setConnectTimeout(2)
                    ->setSocketTimeout(2)
                    ->setProxy(new ProxySettings('127.0.0.1', $proxyPort))
            );
            $this->fail('Expected the silent proxy to time out.');
        } catch (ConnectingToBrokerFailedException $exception) {
            $this->assertSame(
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_PROXY_ERROR,
                $exception->getCode()
            );
            $this->assertStringContainsString('timed out while waiting for the CONNECT response', $exception->getMessage());
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_async_signals($previousAsyncSignals);
        }

        $this->assertGreaterThanOrEqual(1.8, microtime(true) - $startedAt);
        $this->assertFalse($transport->isConnected());
    }

    public function testCompleteProxyResponseFollowedByEofFailsTlsAndCleansUp(): void
    {
        $requestFile = $this->temporaryFile();
        $proxyPort   = $this->startPeer('eof-after-headers', $requestFile);

        $transport = $this->createTransport('broker.example.com', 8883, new NullLogger());

        try {
            $transport->connect(
                (new ConnectionSettings())
                    ->setUseTls(true)
                    ->setTlsSelfSignedAllowed(true)
                    ->setConnectTimeout(2)
                    ->setSocketTimeout(2)
                    ->setProxy(new ProxySettings('127.0.0.1', $proxyPort))
            );
            $this->fail('Expected TLS to fail after the proxy closed the tunnel.');
        } catch (ConnectingToBrokerFailedException $exception) {
            $this->assertSame(
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_TLS_ERROR,
                $exception->getCode()
            );
        }

        $this->assertFalse($transport->isConnected());
    }

    public function testCertificateHostnameMismatchThroughProxyFailsTlsAndCleansUp(): void
    {
        if (!extension_loaded('openssl')) {
            $this->markTestSkipped('The openssl extension is required for TLS fixture generation.');
        }

        $requestFile = $this->temporaryFile();
        $proxyPort   = $this->startPeer('proxy-tls-wrong-host', $requestFile);

        $transport = $this->createTransport('broker.example.com', 8883, new NullLogger());

        try {
            $transport->connect(
                (new ConnectionSettings())
                    ->setUseTls(true)
                    ->setTlsVerifyPeer(true)
                    ->setTlsVerifyPeerName(true)
                    ->setTlsSelfSignedAllowed(true)
                    ->setConnectTimeout(2)
                    ->setSocketTimeout(2)
                    ->setProxy(new ProxySettings('127.0.0.1', $proxyPort))
            );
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

    public function testFailedWebSocketUpgradeThroughProxyAllowsReconnect(): void
    {
        $firstProxyPort = $this->startPeer('websocket-proxy-invalid', $this->temporaryFile());
        $transport      = new WebSocketTransport(
            host: 'broker.example.com',
            port: 1883,
            logger: new NullLogger(),
            clock: new SystemClock(),
            path: '/mqtt',
        );

        $settings = (new ConnectionSettings())
            ->setConnectTimeout(2)
            ->setSocketTimeout(2)
            ->setProxy(new ProxySettings('127.0.0.1', $firstProxyPort));

        try {
            $transport->connect($settings);
            $this->fail('Expected the WebSocket upgrade to fail.');
        } catch (ConnectingToBrokerFailedException $exception) {
            $this->assertStringContainsString('WebSocket handshake failed', $exception->getMessage());
        }

        $this->assertFalse($transport->isConnected());

        $secondProxyPort = $this->startPeer('websocket-proxy-valid', $this->temporaryFile());
        $transport->connect(
            (new ConnectionSettings())
                ->setConnectTimeout(2)
                ->setSocketTimeout(2)
                ->setProxy(new ProxySettings('127.0.0.1', $secondProxyPort))
        );

        $this->assertTrue($transport->isConnected());
        $transport->close();
    }

    /**
     * @dataProvider reconnectFailureProvider
     */
    public function testFailedReconnectClosesPreviousSocketAndMarksDisconnected(string $failureMode): void
    {
        $transport = $this->createTransport('broker.example.com', 1883, new NullLogger());

        $firstProxyPort = $this->startPeer('success', $this->temporaryFile());
        $transport->connect(
            (new ConnectionSettings())
                ->setConnectTimeout(2)
                ->setSocketTimeout(2)
                ->setProxy(new ProxySettings('127.0.0.1', $firstProxyPort))
        );
        $this->assertTrue($transport->isConnected());

        $failingProxyPort = $this->startPeer($failureMode, $this->temporaryFile());

        try {
            $transport->connect(
                (new ConnectionSettings())
                    ->setConnectTimeout(1)
                    ->setSocketTimeout(1)
                    ->setProxy(new ProxySettings('127.0.0.1', $failingProxyPort))
            );
            $this->fail('Expected the reconnect attempt to fail.');
        } catch (ConnectingToBrokerFailedException) {
            // The previous socket must be closed after any failed reconnect.
        }

        $this->assertFalse($transport->isConnected());

        $secondProxyPort = $this->startPeer('success', $this->temporaryFile());
        $transport->connect(
            (new ConnectionSettings())
                ->setConnectTimeout(2)
                ->setSocketTimeout(2)
                ->setProxy(new ProxySettings('127.0.0.1', $secondProxyPort))
        );

        $this->assertTrue($transport->isConnected());
        $transport->close();
    }

    /**
     * @return array<string, array{string}>
     */
    public function reconnectFailureProvider(): array
    {
        return [
            'proxy status failure' => ['status-403'],
            'malformed proxy response' => ['malformed-status'],
            'proxy eof before headers' => ['eof'],
        ];
    }

    /**
     * @dataProvider invalidBrokerHostProvider
     */
    public function testRejectsInvalidBrokerHostBeforeSendingConnectRequest(string $host): void
    {
        $requestFile = $this->temporaryFile();
        $proxyPort   = $this->startPeer('success', $requestFile);

        $transport = $this->createTransport($host, 1883, new NullLogger());

        try {
            $transport->connect(
                (new ConnectionSettings())
                    ->setConnectTimeout(2)
                    ->setSocketTimeout(2)
                    ->setProxy(new ProxySettings('127.0.0.1', $proxyPort))
            );
            $this->fail('Expected an invalid broker host to be rejected.');
        } catch (ConnectingToBrokerFailedException $exception) {
            $this->assertSame(
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_PROXY_ERROR,
                $exception->getCode()
            );
            $this->assertStringContainsString('broker host', $exception->getMessage());
        }

        $this->assertFalse($transport->isConnected());
        $this->assertSame('', (string) file_get_contents($requestFile));
    }

    /**
     * @return array<string, array{string}>
     */
    public function invalidBrokerHostProvider(): array
    {
        return [
            'empty' => [''],
            'whitespace' => ['broker host'],
            'crlf injection' => ["broker\r\nX-Injected: yes"],
            'path delimiter' => ['broker/host'],
            'authority delimiter' => ['broker@host'],
            'host with port' => ['broker.example:123'],
            'malformed brackets' => ['[::1'],
            'non-ipv6 bracketed host' => ['[127.0.0.1]'],
            'stray brackets in hostname' => ['broker]evil['],
            'invalid zone' => ['fe80::1%'],
        ];
    }

    /**
     * @dataProvider invalidBrokerPortProvider
     */
    public function testRejectsInvalidBrokerPortBeforeSendingConnectRequest(int $port): void
    {
        $requestFile = $this->temporaryFile();
        $proxyPort   = $this->startPeer('success', $requestFile);

        $transport = $this->createTransport('broker.example.com', $port, new NullLogger());

        try {
            $transport->connect(
                (new ConnectionSettings())
                    ->setConnectTimeout(2)
                    ->setSocketTimeout(2)
                    ->setProxy(new ProxySettings('127.0.0.1', $proxyPort))
            );
            $this->fail('Expected an invalid broker port to be rejected.');
        } catch (ConnectingToBrokerFailedException $exception) {
            $this->assertSame(
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_PROXY_ERROR,
                $exception->getCode()
            );
            $this->assertStringContainsString('broker port', $exception->getMessage());
        }

        $this->assertFalse($transport->isConnected());
        $this->assertSame('', (string) file_get_contents($requestFile));
    }

    /**
     * @return array<string, array{int}>
     */
    public function invalidBrokerPortProvider(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
            'too large' => [65_536],
        ];
    }

    public function testConnectToUnreachableProxyThrowsSocketError(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        $this->assertIsResource($server);
        $address = stream_socket_get_name($server, false);
        $this->assertIsString($address);
        $proxyPort = (int) substr($address, strrpos($address, ':') + 1);
        fclose($server);

        $transport = $this->createTransport('broker.example.com', 1883, new NullLogger());

        try {
            $transport->connect(
                (new ConnectionSettings())
                    ->setConnectTimeout(1)
                    ->setSocketTimeout(1)
                    ->setProxy(new ProxySettings('127.0.0.1', $proxyPort))
            );
            $this->fail('Expected a socket connection failure exception.');
        } catch (ConnectingToBrokerFailedException $exception) {
            $this->assertSame(
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_SOCKET_ERROR,
                $exception->getCode()
            );
            $this->assertStringContainsString('Proxy socket error', $exception->getMessage());
        }

        $this->assertFalse($transport->isConnected());
    }

    /**
     * @dataProvider proxyFailureProvider
     */
    public function testProxyFailuresThrowProxyConnectionException(string $mode, string $expectedMessage): void
    {
        $requestFile = $this->temporaryFile();
        $proxyPort   = $this->startPeer($mode, $requestFile);
        $logger      = new RecordingLogger();

        $transport = $this->createTransport('broker.example.com', 1883, $logger);

        try {
            $transport->connect(
                (new ConnectionSettings())
                    ->setConnectTimeout(1)
                    ->setSocketTimeout(1)
                    ->setProxy(new ProxySettings('127.0.0.1', $proxyPort, 'proxy-user', 'proxy-secret'))
            );
            $this->fail('Expected a proxy connection failure exception.');
        } catch (ConnectingToBrokerFailedException $exception) {
            $this->assertSame(
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_PROXY_ERROR,
                $exception->getCode()
            );
            $this->assertStringContainsString($expectedMessage, $exception->getMessage());
            $this->assertStringNotContainsString('proxy-secret', $exception->getMessage());
        }

        $this->assertFalse($transport->isConnected());
        $this->assertStringNotContainsString('proxy-secret', $logger->allText());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public function proxyFailureProvider(): array
    {
        return [
            'authentication required' => ['status-407', 'proxy authentication failed (HTTP 407)'],
            'non-success status' => ['status-403', 'HTTP status [403]'],
            'malformed status line' => ['malformed-status', 'malformed HTTP status line'],
            'control character in status line' => ['control-status-line', 'malformed HTTP status line'],
            'malformed header' => ['malformed-header', 'malformed HTTP header'],
            'empty header name' => ['empty-header-name', 'malformed HTTP header'],
            'invalid header name' => ['invalid-header-name', 'malformed HTTP header'],
            'whitespace before header colon' => ['whitespace-header-name', 'malformed HTTP header'],
            'null byte in header value' => ['null-header-value', 'malformed HTTP header'],
            'control character in header value' => ['header-control-value', 'malformed HTTP header'],
            'oversized headers' => ['oversized-headers', 'exceed the maximum size'],
            'eof before headers' => ['eof', 'closed the connection before completing'],
            'silent proxy timeout' => ['silent', 'timed out while waiting for the CONNECT response'],
        ];
    }

    private function createTransport(string $host, int $port, $logger): StreamTransport
    {
        return new StreamTransport($host, $port, $logger, new SystemClock());
    }

    /**
     * @return int
     */
    private function startPeer(string $mode, string $requestFile): int
    {
        $command = [PHP_BINARY, __DIR__ . '/Fixtures/proxy_peer.php', $mode, $requestFile];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $this->processes[] = $process;

        $portLine = fgets($pipes[1]);
        $this->assertIsString($portLine);

        return (int) trim($portLine);
    }

    private function temporaryFile(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'php-mqtt-proxy-');
        $this->assertIsString($file);
        $this->temporaryFiles[] = $file;

        return $file;
    }
}
