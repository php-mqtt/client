<?php

declare(strict_types=1);

namespace Tests\Unit\Transport;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\Runtime\SystemClock;
use PhpMqtt\Client\Transport\WebSocketTransport;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Tests outbound WebSocket binary framing.
 *
 * @package Tests\Unit\Transport
 */
class WebSocketWriteTest extends TestCase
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

    /**
     * @dataProvider writeDataProvider
     */
    public function testWritesMaskedBinaryFrameAndReturnsPayloadLength(string $data, ?int $length, int $expectedReturn): void
    {
        $requestFile = $this->temporaryFile();
        $resultFile  = $this->temporaryFile();
        $peer        = $this->startPeer('capture-frame', [$requestFile, $resultFile]);
        $transport   = new WebSocketTransport(
            webSocketHost: '127.0.0.1',
            webSocketPort: $peer['port'],
            logger: new NullLogger(),
            clock: new SystemClock(),
            path: '/mqtt',
        );
        $transport->connect(new ConnectionSettings());

        $written = $length === null ? $transport->write($data) : $transport->write($data, $length);

        $this->assertSame($expectedReturn, $written);
        $result = json_decode($this->waitForFileContents($resultFile), true);
        $this->assertIsArray($result);
        $this->assertTrue($result['fin']);
        $this->assertSame(0x2, $result['opcode']);
        $this->assertTrue($result['masked']);
        $this->assertSame(substr($data, 0, $expectedReturn), base64_decode($result['payload_base64'], true));

        $transport->close();
    }

    /**
     * @return array<string, array{string, int|null, int}>
     */
    public function writeDataProvider(): array
    {
        return [
            'plain payload' => ['abc', null, 3],
            'explicit length' => ['abcdef', 3, 3],
            'sixteen bit length' => [str_repeat('x', 126), null, 126],
            'sixty-four bit length' => [str_repeat('y', 65536), null, 65536],
        ];
    }

    public function testWritingWhileDisconnectedThrows(): void
    {
        $transport = new WebSocketTransport(
            webSocketHost: '127.0.0.1',
            webSocketPort: 8083,
            logger: new NullLogger(),
            clock: new SystemClock(),
        );

        $this->expectException(DataTransferException::class);
        $this->expectExceptionCode(DataTransferException::EXCEPTION_TX_DATA);

        $transport->write('abc');
    }

    /**
     * @param string[] $args
     *
     * @return array{port: int, process: resource}
     */
    private function startPeer(string $mode, array $args): array
    {
        $command = array_merge([PHP_BINARY, __DIR__ . '/Fixtures/web_socket_peer.php', $mode], $args);
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $this->processes[] = $process;

        $portLine = fgets($pipes[1]);
        $this->assertIsString($portLine);
        $port = (int) trim($portLine);
        $this->assertGreaterThan(0, $port);

        return ['port' => $port, 'process' => $process];
    }

    private function waitForFileContents(string $file): string
    {
        $deadline = microtime(true) + 2.0;
        do {
            $contents = (string) file_get_contents($file);
            if ($contents !== '') {
                return $contents;
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);

        $this->fail(sprintf('The peer did not write a result to %s in time.', $file));
    }

    private function temporaryFile(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'php-mqtt-ws-');
        $this->assertIsString($file);
        $this->temporaryFiles[] = $file;

        return $file;
    }
}
