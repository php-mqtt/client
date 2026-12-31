<?php

declare(strict_types=1);

namespace Tests\Unit\Transport;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Runtime\SystemClock;
use PhpMqtt\Client\Transport\WebSocketTransport;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Fakes\RecordingLogger;

/**
 * Tests the HTTP Upgrade handshake of the WebSocket transport.
 *
 * @package Tests\Unit\Transport
 */
class WebSocketHandshakeTest extends TestCase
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

    public function testValidHandshakeOpensTheTransport(): void
    {
        $requestFile = $this->temporaryFile();
        $peer        = $this->startPeer('valid', $requestFile);
        $transport   = new WebSocketTransport(
            host: '127.0.0.1',
            port: $peer['port'],
            logger: new NullLogger(),
            clock: new SystemClock(),
            path: '/mqtt',
        );

        $transport->connect(new ConnectionSettings());

        $this->assertTrue($transport->isConnected());

        $request = (string) file_get_contents($requestFile);
        $this->assertStringStartsWith("GET /mqtt HTTP/1.1\r\n", $request);
        $this->assertStringContainsString('Host: 127.0.0.1:' . $peer['port'] . "\r\n", $request);
        $this->assertStringContainsString("Upgrade: websocket\r\n", $request);
        $this->assertStringContainsString("Connection: Upgrade\r\n", $request);
        $this->assertStringContainsString("Sec-WebSocket-Version: 13\r\n", $request);
        $this->assertStringContainsString("Sec-WebSocket-Protocol: mqtt\r\n", $request);
        $this->assertStringEndsWith("\r\n\r\n", $request);
        $this->assertSame(1, substr_count($request, "\r\n\r\n"));

        $transport->close();
    }

    public function testHostHeaderEncodesScopedIpv6(): void
    {
        $hosts = [
            'fe80::1%eth0' => '[fe80::1%25eth0]:1883',
            '[fe80::1%eth0]' => '[fe80::1%25eth0]:1883',
            'fe80::1%25eth0' => '[fe80::1%2525eth0]:1883',
        ];

        foreach ($hosts as $host => $expectedHostHeader) {
            $transport = new WebSocketTransport(
                host: $host,
                port: 1883,
                logger: new NullLogger(),
                clock: new SystemClock(),
                path: '/mqtt',
            );

            $method = new \ReflectionMethod($transport, 'buildHostHeader');
            $method->setAccessible(true);

            $this->assertSame($expectedHostHeader, $method->invoke($transport));
        }
    }

    public function testCustomHeadersAreWrittenVerbatimOnceAfterManagedHeaders(): void
    {
        $requestFile = $this->temporaryFile();
        $peer        = $this->startPeer('valid', $requestFile);
        $transport   = new WebSocketTransport(
            host: '127.0.0.1',
            port: $peer['port'],
            logger: new NullLogger(),
            clock: new SystemClock(),
            path: '/mqtt',
            headers: [
                'Origin' => 'https://app.example.com',
                'Authorization' => 'Bearer test-token',
                'X-Tenant' => 'acme',
            ],
        );

        $transport->connect(new ConnectionSettings());

        $request = (string) file_get_contents($requestFile);
        foreach ([
            "Origin: https://app.example.com\r\n",
            "Authorization: Bearer test-token\r\n",
            "X-Tenant: acme\r\n",
        ] as $line) {
            $this->assertSame(1, substr_count($request, $line), 'Header line must occur exactly once.');
            $this->assertGreaterThan(strpos($request, "Sec-WebSocket-Protocol: mqtt\r\n"), strpos($request, $line));
        }
        $this->assertStringEndsWith("\r\n\r\n", $request);
        $this->assertSame(1, substr_count($request, "\r\n\r\n"));

        $transport->close();
    }

    public function testDefaultHeadersDoNotAddCustomFields(): void
    {
        $requestFile = $this->temporaryFile();
        $peer        = $this->startPeer('valid', $requestFile);
        $transport   = new WebSocketTransport(
            host: '127.0.0.1',
            port: $peer['port'],
            logger: new NullLogger(),
            clock: new SystemClock(),
            path: '/mqtt',
        );

        $transport->connect(new ConnectionSettings());

        $request = (string) file_get_contents($requestFile);
        $this->assertDoesNotMatchRegularExpression('/^(?:Authorization|Origin|Cookie|X-[^:]+):/mi', $request);

        $transport->close();
    }

    /**
     * @dataProvider invalidHandshakeProvider
     */
    public function testInvalidHandshakeFailsSafely(string $mode): void
    {
        $requestFile = $this->temporaryFile();
        $peer        = $this->startPeer($mode, $requestFile);
        $logger      = new RecordingLogger();
        $transport   = new WebSocketTransport(
            host: '127.0.0.1',
            port: $peer['port'],
            logger: $logger,
            clock: new SystemClock(),
            path: '/mqtt',
            headers: ['Authorization' => 'Bearer secret-token'],
        );

        try {
            $transport->connect((new ConnectionSettings())->setConnectTimeout(1)->setSocketTimeout(1));
            $this->fail('Expected a connection failure exception.');
        } catch (ConnectingToBrokerFailedException $exception) {
            $this->assertSame(ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_SOCKET_ERROR, $exception->getCode());
            $this->assertStringNotContainsString('secret-token', $exception->getMessage());
        }

        $this->assertFalse($transport->isConnected());
        $request = (string) file_get_contents($requestFile);
        $this->assertStringNotContainsString('secret-token', $logger->allText());
        if (preg_match('/^Sec-WebSocket-Key:\s*(.+)$/mi', $request, $matches) === 1) {
            $this->assertStringNotContainsString(trim($matches[1]), $logger->allText());
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public function invalidHandshakeProvider(): array
    {
        return [
            'bad accept' => ['bad-accept'],
            'missing subprotocol' => ['missing-subprotocol'],
            'uppercase subprotocol' => ['uppercase-subprotocol'],
            'unoffered extension' => ['extension'],
            'http error' => ['http-error'],
            'missing upgrade' => ['missing-upgrade'],
            'bad connection' => ['bad-connection'],
            'oversized headers' => ['oversized-headers'],
        ];
    }

    public function testHandshakeTimesOut(): void
    {
        $requestFile = $this->temporaryFile();
        $peer        = $this->startPeer('silent', $requestFile);
        $transport   = new WebSocketTransport(
            host: '127.0.0.1',
            port: $peer['port'],
            logger: new NullLogger(),
            clock: new SystemClock(),
            path: '/mqtt',
        );

        $this->expectException(ConnectingToBrokerFailedException::class);
        $this->expectExceptionCode(ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_SOCKET_ERROR);

        $transport->connect((new ConnectionSettings())->setConnectTimeout(1)->setSocketTimeout(1));
    }

    public function testAcceptCalculationMatchesRfcVector(): void
    {
        $method = new \ReflectionMethod(WebSocketTransport::class, 'calculateAccept');
        $actual = $method->invoke(new WebSocketTransport(
            host: 'localhost',
            port: 8083,
            logger: new NullLogger(),
            clock: new SystemClock(),
        ), 'dGhlIHNhbXBsZSBub25jZQ==');

        $this->assertSame('s3pPLMBiTxaQ9kYGzzhZRbK+xOo=', $actual);
    }

    public function testHandshakeAcceptsIpv6HostHeader(): void
    {
        $host = '::1';
        if (@stream_socket_server('tcp://[::1]:0', $errorCode, $errorMessage) === false) {
            $this->markTestSkipped('IPv6 loopback is unavailable.');
        }

        $transport = new WebSocketTransport(
            host: $host,
            port: 8083,
            logger: new NullLogger(),
            clock: new SystemClock(),
        );

        $method = new \ReflectionMethod(WebSocketTransport::class, 'buildHostHeader');
        $this->assertSame('[::1]:8083', $method->invoke($transport));
    }

    /**
     * @return array{port: int, process: resource, requestFile: string}
     */
    private function startPeer(string $mode, string $requestFile): array
    {
        $command = [PHP_BINARY, __DIR__ . '/Fixtures/web_socket_peer.php', $mode, $requestFile];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $this->processes[] = $process;

        $portLine = fgets($pipes[1]);
        $this->assertIsString($portLine);
        $port = (int) trim($portLine);
        $this->assertGreaterThan(0, $port);

        return ['port' => $port, 'process' => $process, 'requestFile' => $requestFile];
    }

    private function temporaryFile(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'php-mqtt-ws-');
        $this->assertIsString($file);
        $this->temporaryFiles[] = $file;

        return $file;
    }
}
