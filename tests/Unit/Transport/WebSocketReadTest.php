<?php

declare(strict_types=1);

namespace Tests\Unit\Transport;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\Runtime\ClientRuntime;
use PhpMqtt\Client\Runtime\SystemClock;
use PhpMqtt\Client\Transport\WebSocketTransport;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Tests inbound WebSocket framing, buffering and control frames.
 *
 * @package Tests\Unit\Transport
 */
class WebSocketReadTest extends TestCase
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

    public function testNonBlockingReadReturnsDecodedFramePayload(): void
    {
        $transport = $this->connectWithServerFrames($this->serverFrame("\x82", 'abc'));

        $this->assertTrue($transport->waitForReadable(1_000_000));
        $this->assertSame('abc', $transport->read(8192, true));
        $this->assertSame('', $transport->read(8192, true));

        $transport->close();
    }

    public function testExcessPayloadIsBufferedForSubsequentReads(): void
    {
        $transport = $this->connectWithServerFrames($this->serverFrame("\x82", 'abcdef'));

        $this->assertTrue($transport->waitForReadable(1_000_000));
        $this->assertSame('ab', $transport->read(2, true));
        $this->assertTrue($transport->waitForReadable(0));
        $this->assertSame('cd', $transport->read(2, true));
        $this->assertSame('ef', $transport->read(2, true));

        $transport->close();
    }

    public function testCoalescedAndSplitFramesProduceTheSameByteStream(): void
    {
        $coalesced = $this->connectWithServerFrames(
            $this->serverFrame("\x82", 'abc') . $this->serverFrame("\x82", 'def')
        );
        $this->assertSame('abcdef', $coalesced->read(6));
        $coalesced->close();

        $split = $this->connectWithServerFrames(
            $this->serverFrame("\x82", 'abc') . $this->serverFrame("\x82", 'def'),
            null,
            true
        );
        $this->assertSame('abcdef', $split->read(6));
        $split->close();
    }

    public function testFragmentedMessageIsReassembledAndPingAnswered(): void
    {
        $responseFile = $this->temporaryFile();
        $input        = $this->serverFrame("\x02", 'hel', false)
            . $this->serverFrame("\x89", 'p')
            . $this->serverFrame("\x80", 'lo', true);
        $transport = $this->connectWithServerFrames($input, $responseFile);

        $this->assertSame('hello', $transport->read(5));
        $transport->close();

        $frames = $this->parseClientFrames($this->waitForFileContents($responseFile));
        $this->assertNotEmpty($frames);
        $this->assertSame(0xA, $frames[0]['opcode']);
        $this->assertSame('p', $frames[0]['payload']);
        $this->assertTrue($frames[0]['masked']);
    }

    public function testPongIsIgnored(): void
    {
        $transport = $this->connectWithServerFrames(
            $this->serverFrame("\x8a", 'ignored') . $this->serverFrame("\x82", 'data')
        );

        $this->assertSame('data', $transport->read(4));
        $transport->close();
    }

    public function testTextFrameFailsWithUnsupportedDataCloseCode(): void
    {
        $responseFile = $this->temporaryFile();
        $transport    = $this->connectWithServerFrames($this->serverFrame("\x81", 'hello'), $responseFile);

        try {
            $transport->read(5);
            $this->fail('Expected text frames to be rejected.');
        } catch (DataTransferException $exception) {
            $this->assertSame(DataTransferException::EXCEPTION_RX_DATA, $exception->getCode());
        }

        $this->assertFalse($transport->isConnected());
        $frames = $this->parseClientFrames($this->waitForFileContents($responseFile));
        $this->assertNotEmpty($frames);
        $this->assertSame(0x8, $frames[0]['opcode']);
        $this->assertSame(1003, unpack('n', $frames[0]['payload'])[1]);
    }

    public function testUnexpectedContinuationFailsWithProtocolCloseCode(): void
    {
        $responseFile = $this->temporaryFile();
        $transport    = $this->connectWithServerFrames($this->serverFrame("\x80", 'bad'), $responseFile);

        try {
            $transport->read(3);
            $this->fail('Expected an unexpected continuation to fail.');
        } catch (DataTransferException $exception) {
            $this->assertSame(DataTransferException::EXCEPTION_RX_DATA, $exception->getCode());
        }

        $this->assertFalse($transport->isConnected());
        $frames = $this->parseClientFrames($this->waitForFileContents($responseFile));
        $this->assertSame(0x8, $frames[0]['opcode']);
        $this->assertSame(1002, unpack('n', $frames[0]['payload'])[1]);
    }

    public function testNewDataFrameDuringFragmentationFails(): void
    {
        $responseFile = $this->temporaryFile();
        $input        = $this->serverFrame("\x02", 'a', false) . $this->serverFrame("\x82", 'b');
        $transport    = $this->connectWithServerFrames($input, $responseFile);

        try {
            $transport->read(2);
            $this->fail('Expected a nested data frame to fail.');
        } catch (DataTransferException $exception) {
            $this->assertSame(DataTransferException::EXCEPTION_RX_DATA, $exception->getCode());
        }

        $frames = $this->parseClientFrames($this->waitForFileContents($responseFile));
        $this->assertSame(1002, unpack('n', $frames[0]['payload'])[1]);
    }

    public function testTextFrameDuringFragmentationFailsWithProtocolCloseCode(): void
    {
        $responseFile = $this->temporaryFile();
        $input        = $this->serverFrame("\x02", 'a', false) . $this->serverFrame("\x81", 'text');
        $transport    = $this->connectWithServerFrames($input, $responseFile);

        try {
            $transport->read(2);
            $this->fail('Expected text during fragmentation to fail as a protocol error.');
        } catch (DataTransferException $exception) {
            $this->assertSame(DataTransferException::EXCEPTION_RX_DATA, $exception->getCode());
        }

        $frames = $this->parseClientFrames($this->waitForFileContents($responseFile));
        $this->assertSame(1002, unpack('n', $frames[0]['payload'])[1]);
    }

    public function testMalformedFrameSendsProtocolCloseAndClosesConnection(): void
    {
        $responseFile = $this->temporaryFile();
        $transport    = $this->connectWithServerFrames("\x82\x81\x00\x00\x00\x00a", $responseFile);

        try {
            $transport->read(1);
            $this->fail('Expected a masked server frame to fail.');
        } catch (DataTransferException $exception) {
            $this->assertSame(DataTransferException::EXCEPTION_RX_DATA, $exception->getCode());
        }

        $this->assertFalse($transport->isConnected());
        $frames = $this->parseClientFrames($this->waitForFileContents($responseFile));
        $this->assertNotEmpty($frames);
        $this->assertSame(0x8, $frames[0]['opcode']);
        $this->assertSame(1002, unpack('n', $frames[0]['payload'])[1]);
    }

    public function testWaitForReadableSurfacesMalformedBufferedFrameWithProtocolClose(): void
    {
        $responseFile = $this->temporaryFile();
        $transport    = $this->connectWithServerFrames('', $responseFile);

        $rawBuffer = new \ReflectionProperty(WebSocketTransport::class, 'rawBuffer');
        $rawBuffer->setValue($transport, "\x82\x81\x00\x00\x00\x00a");

        try {
            $transport->waitForReadable(1_000);
            $this->fail('Expected malformed buffered frame to fail.');
        } catch (DataTransferException $exception) {
            $this->assertSame(DataTransferException::EXCEPTION_RX_DATA, $exception->getCode());
        }

        $this->assertFalse($transport->isConnected());
        $frames = $this->parseClientFrames($this->waitForFileContents($responseFile));
        $this->assertNotEmpty($frames);
        $this->assertSame(0x8, $frames[0]['opcode']);
        $this->assertSame(1002, unpack('n', $frames[0]['payload'])[1]);
    }

    public function testOversizeFrameUsesMessageTooBigCloseCode(): void
    {
        $responseFile = $this->temporaryFile();
        $transport    = $this->connectWithServerFrames(
            "\x82\x7f" . pack('J', 16 * 1024 * 1024 + 1),
            $responseFile
        );

        try {
            $transport->read(1);
            $this->fail('Expected oversize frame to fail.');
        } catch (DataTransferException $exception) {
            $this->assertSame(DataTransferException::EXCEPTION_RX_DATA, $exception->getCode());
        }

        $frames = $this->parseClientFrames($this->waitForFileContents($responseFile));
        $this->assertSame(1009, unpack('n', $frames[0]['payload'])[1]);
    }

    public function testPayloadCoalescedWithCloseFrameIsReturnedBeforeCloseError(): void
    {
        $responseFile = $this->temporaryFile();
        $input        = $this->serverFrame("\x82", 'abc') . $this->serverFrame("\x88", pack('n', 1000));
        $transport    = $this->connectWithServerFrames($input, $responseFile);

        $this->assertSame('abc', $transport->read(3));

        try {
            $transport->read(1);
            $this->fail('Expected the subsequent read to surface the close frame.');
        } catch (DataTransferException $exception) {
            $this->assertSame(DataTransferException::EXCEPTION_RX_DATA, $exception->getCode());
        }

        $frames = $this->parseClientFrames($this->waitForFileContents($responseFile));
        $this->assertNotEmpty($frames);
        $this->assertSame(0x8, $frames[0]['opcode']);
        $this->assertSame(pack('n', 1000), $frames[0]['payload']);
    }

    public function testNonBlockingPayloadCoalescedWithCloseFrameIsReturnedFirst(): void
    {
        $responseFile = $this->temporaryFile();
        $input        = $this->serverFrame("\x82", 'abc') . $this->serverFrame("\x88", pack('n', 1000));
        $transport = $this->connectWithServerFrames($input, $responseFile);

        $this->assertTrue($transport->waitForReadable(1_000_000));
        $this->assertSame('abc', $transport->read(3, true));
        $this->assertSame('', $transport->read(1, true));

        try {
            $transport->read(1, true);
            $this->fail('Expected the following non-blocking read to surface the close frame.');
        } catch (DataTransferException $exception) {
            $this->assertSame(DataTransferException::EXCEPTION_RX_DATA, $exception->getCode());
        }

        $frames = $this->parseClientFrames($this->waitForFileContents($responseFile));
        $this->assertNotEmpty($frames);
        $this->assertSame(0x8, $frames[0]['opcode']);
        $this->assertSame(pack('n', 1000), $frames[0]['payload']);
    }

    public function testBlockingReadReturnsPartialPayloadBeforeCoalescedClose(): void
    {
        $responseFile = $this->temporaryFile();
        $input        = $this->serverFrame("\x82", 'abc') . $this->serverFrame("\x88", pack('n', 1000));
        $transport    = $this->connectWithServerFrames($input, $responseFile);

        $this->assertSame('abc', $transport->read(4));

        try {
            $transport->read(1);
            $this->fail('Expected the next read to surface the deferred close frame.');
        } catch (DataTransferException $exception) {
            $this->assertSame(DataTransferException::EXCEPTION_RX_DATA, $exception->getCode());
        }
    }

    public function testBlockingReadReturnsPartialPayloadBeforeCoalescedMalformedFrame(): void
    {
        $responseFile = $this->temporaryFile();
        $input        = $this->serverFrame("\x82", 'abc') . "\x82\x81\x00\x00\x00\x00a";
        $transport    = $this->connectWithServerFrames($input, $responseFile);

        $this->assertSame('abc', $transport->read(4));

        try {
            $transport->read(1);
            $this->fail('Expected the next read to surface the protocol error.');
        } catch (DataTransferException $exception) {
            $this->assertSame(DataTransferException::EXCEPTION_RX_DATA, $exception->getCode());
        }

        $frames = $this->parseClientFrames($this->waitForFileContents($responseFile));
        $this->assertNotEmpty($frames);
        $this->assertSame(0x8, $frames[0]['opcode']);
        $this->assertSame(1002, unpack('n', $frames[0]['payload'])[1]);
    }

    /**
     * @dataProvider runtimeBoundaryProvider
     */
    public function testRuntimeDrainPreservesPayloadBeforeTerminalFrame(int $size, string $terminalType): void
    {
        $payload  = random_bytes($size);
        $terminal = $terminalType === 'close'
            ? $this->serverFrame("\x88", pack('n', 1000))
            : "\x82\x81\x00\x00\x00\x00a";
        $input = $this->serverFrame("\x82", $payload) . $terminal;

        $responseFile = $this->temporaryFile();
        $transport    = $this->connectWithServerFrames($input, $responseFile);
        $runtime      = new ClientRuntime($transport, new SystemClock(), new NullLogger());

        $result  = '';
        $failure = null;

        for ($i = 0; $i < 500; $i++) {
            try {
                $chunk = $runtime->readAllAvailableDataFromSocket(false);
            } catch (DataTransferException $exception) {
                $failure = $exception;
                break;
            }

            $result .= $chunk;

            if ($chunk === '') {
                usleep(10_000);
            }
        }

        $this->assertSame($payload, $result);
        $this->assertNotNull($failure);
        $this->assertSame(DataTransferException::EXCEPTION_RX_DATA, $failure->getCode());

        $frames = $this->parseClientFrames($this->waitForFileContents($responseFile));
        $this->assertNotEmpty($frames);
        $this->assertSame(0x8, $frames[0]['opcode']);
    }

    /**
     * @return array<string, array{int, string}>
     */
    public function runtimeBoundaryProvider(): array
    {
        return [
            '8192 bytes before close' => [8192, 'close'],
            '8192 bytes before malformed frame' => [8192, 'malformed'],
            '16384 bytes before close' => [16384, 'close'],
            '16384 bytes before malformed frame' => [16384, 'malformed'],
        ];
    }

    public function testBlockingReadReturnsPartialPayloadBeforeEof(): void
    {
        $responseFile = $this->temporaryFile();
        $transport    = $this->connectWithServerFrames(
            $this->serverFrame("\x82", 'abc'),
            $responseFile,
            false,
            true
        );

        $this->assertSame('abc', $transport->read(4));

        try {
            $transport->read(1);
            $this->fail('Expected the next read to surface the EOF failure.');
        } catch (DataTransferException $exception) {
            $this->assertSame(DataTransferException::EXCEPTION_RX_DATA, $exception->getCode());
        }
    }

    /**
     * @dataProvider runtimeEofBoundaryProvider
     */
    public function testRuntimeDrainPreservesPayloadBeforeEof(int $size): void
    {
        $payload = random_bytes($size);
        $transport = $this->connectWithServerFrames(
            $this->serverFrame("\x82", $payload),
            $this->temporaryFile(),
            false,
            true
        );
        $runtime = new ClientRuntime($transport, new SystemClock(), new NullLogger());

        $result  = '';
        $failure = null;

        for ($i = 0; $i < 500; $i++) {
            try {
                $chunk = $runtime->readAllAvailableDataFromSocket(false);
            } catch (DataTransferException $exception) {
                $failure = $exception;
                break;
            }

            $result .= $chunk;

            if ($chunk === '') {
                usleep(10_000);
            }
        }

        $this->assertSame($payload, $result);
        $this->assertNotNull($failure);
        $this->assertSame(DataTransferException::EXCEPTION_RX_DATA, $failure->getCode());
    }

    /**
     * @return array<string, array{int}>
     */
    public function runtimeEofBoundaryProvider(): array
    {
        return [
            '8192 bytes before EOF' => [8192],
            '16384 bytes before EOF' => [16384],
        ];
    }

    public function testBlockingReadReturnsPartialPayloadBeforeTimeout(): void
    {
        $transport = $this->connectWithServerFrames($this->serverFrame("\x82", 'abc'), $this->temporaryFile());

        $this->assertSame('abc', $transport->read(4, false, 0.2));

        try {
            $transport->read(1);
            $this->fail('Expected the next read to surface the deferred timeout.');
        } catch (DataTransferException $exception) {
            $this->assertSame(DataTransferException::EXCEPTION_RX_DATA, $exception->getCode());
            $this->assertStringContainsString('timed out', $exception->getMessage());
        } finally {
            $transport->close();
        }
    }

    public function testDeferredTimeoutClosesConnectionWithPartialFollowingFrame(): void
    {
        $input = $this->serverFrame("\x82", 'abc') . "\x82\x05he";
        $transport = $this->connectWithServerFrames($input, $this->temporaryFile());

        $this->assertSame('abc', $transport->read(4, false, 0.2));

        try {
            $transport->read(1);
            $this->fail('Expected the next read to surface the deferred timeout.');
        } catch (DataTransferException $exception) {
            $this->assertSame(DataTransferException::EXCEPTION_RX_DATA, $exception->getCode());
            $this->assertStringContainsString('timed out', $exception->getMessage());
        }

        $this->assertFalse($transport->isConnected());
    }

    public function testCloseFrameAnswersAndThrows(): void
    {
        $responseFile = $this->temporaryFile();
        $transport    = $this->connectWithServerFrames($this->serverFrame("\x88", pack('n', 1000)), $responseFile);

        try {
            $transport->read(1);
            $this->fail('Expected a close frame to end the connection.');
        } catch (DataTransferException $exception) {
            $this->assertSame(DataTransferException::EXCEPTION_RX_DATA, $exception->getCode());
        }

        $this->assertFalse($transport->isConnected());
        $frames = $this->parseClientFrames($this->waitForFileContents($responseFile));
        $this->assertNotEmpty($frames);
        $this->assertSame(0x8, $frames[0]['opcode']);
        $this->assertSame(pack('n', 1000), $frames[0]['payload']);
    }

    public function testBlockingReadTimesOutOnPartialFrame(): void
    {
        $transport = $this->connectWithServerFrames("\x82\x05he");

        $this->expectException(DataTransferException::class);
        $this->expectExceptionCode(DataTransferException::EXCEPTION_RX_DATA);

        try {
            $transport->read(5, false, 0.2);
        } finally {
            $transport->close();
        }
    }

    public function testWaitForReadableIgnoresPartialBufferedFrame(): void
    {
        $transport = $this->connectWithServerFrames("\x82\x05he");
        $this->assertSame('', $transport->read(5, true));

        $started = microtime(true);
        $this->assertFalse($transport->waitForReadable(50_000));
        $this->assertGreaterThanOrEqual(0.03, microtime(true) - $started);

        $transport->close();
    }

    private function connectWithServerFrames(
        string $rawFrames,
        ?string $responseFile = null,
        bool $split = false,
        bool $closeAfterWrite = false,
    ): WebSocketTransport {
        $requestFile = $this->temporaryFile();
        $inputFile   = $this->temporaryFile();
        file_put_contents($inputFile, $rawFrames);

        $args = [$requestFile, $inputFile, $responseFile ?? $this->temporaryFile()];
        if ($closeAfterWrite) {
            $mode = 'send-and-close';
        } else {
            $mode = $split ? 'send-frames-split' : 'send-frames';
        }
        $command = array_merge([PHP_BINARY, __DIR__ . '/Fixtures/web_socket_peer.php', $mode], $args);
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        $this->processes[] = $process;

        $portLine = fgets($pipes[1]);
        $this->assertIsString($portLine);
        $port = (int) trim($portLine);

        $transport = new WebSocketTransport(
            Endpoint::createWebSocket('127.0.0.1', $port, '/mqtt'),
            new NullLogger(),
            new SystemClock(),
        );
        $transport->connect(new ConnectionSettings());

        return $transport;
    }

    private function serverFrame(string $firstByte, string $payload, ?bool $final = null): string
    {
        $first = ord($firstByte);
        if ($final !== null) {
            $first = $final ? ($first | 0x80) : ($first & 0x7F);
        }

        $length = strlen($payload);
        if ($length < 126) {
            $header = chr($first) . chr($length);
        } elseif ($length <= 65535) {
            $header = chr($first) . "\x7e" . pack('n', $length);
        } else {
            $header = chr($first) . "\x7f" . pack('J', $length);
        }

        return $header . $payload;
    }

    /**
     * @return array<int, array{fin: bool, opcode: int, masked: bool, payload: string}>
     */
    private function parseClientFrames(string $raw): array
    {
        $frames = [];
        $offset = 0;

        while ($offset + 2 <= strlen($raw)) {
            $first  = ord($raw[$offset]);
            $second = ord($raw[$offset + 1]);
            $masked = ($second & 0x80) !== 0;
            $length = $second & 0x7F;
            $pos    = $offset + 2;

            if ($length === 126) {
                $length = unpack('n', substr($raw, $pos, 2))[1];
                $pos   += 2;
            } elseif ($length === 127) {
                $length = unpack('J', substr($raw, $pos, 8))[1];
                $pos   += 8;
            }

            $mask = $masked ? substr($raw, $pos, 4) : '';
            if ($masked) {
                $pos += 4;
            }

            $payload = substr($raw, $pos, $length);
            if ($masked && $mask !== '') {
                $payload = $payload ^ substr(str_repeat($mask, intdiv($length, 4) + 1), 0, $length);
            }

            $frames[] = [
                'fin' => ($first & 0x80) !== 0,
                'opcode' => $first & 0x0F,
                'masked' => $masked,
                'payload' => $payload,
            ];
            $offset = $pos + $length;
        }

        return $frames;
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
