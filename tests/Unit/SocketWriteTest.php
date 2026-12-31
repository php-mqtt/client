<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Transport;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\Logger;
use PhpMqtt\Client\Runtime\ClientRuntime;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;

function fwrite($socket, $data, $length = null)
{
    if ($socket !== SocketWriteTest::$socket) {
        return \fwrite($socket, $data, $length);
    }

    $limit = array_shift(SocketWriteTest::$writes);
    return $limit === false ? false : \fwrite($socket, $data, min($length, $limit ?? $length));
}

function stream_select(&$read, &$write, &$except, $seconds, $microseconds = 0)
{
    if (($write[0] ?? null) === SocketWriteTest::$socket && SocketWriteTest::$socket !== null) {
        return SocketWriteTest::$ready;
    }

    return \stream_select($read, $write, $except, $seconds, $microseconds);
}

class SocketWriteTest extends TestCase
{
    public static $socket;
    public static array $writes;
    public static int $ready;

    protected function tearDown(): void
    {
        if (is_resource(self::$socket)) {
            fclose(self::$socket);
        }
        self::$socket = null;
    }

    private function runtime(array $writes, int $ready = 1): ClientRuntime
    {
        self::$ready  = $ready;
        self::$writes = $writes;
        self::$socket = fopen('php://temp', 'w+');

        $clock  = new FakeClock();
        $logger = new Logger('localhost', 1883, 'test');

        $transport = new class (Endpoint::createTcp('localhost', 1883), $logger, $clock) extends StreamTransport {
            public function connect(ConnectionSettings $settings): void
            {
                $this->settings = $settings;
                $this->socket   = SocketWriteTest::$socket;
            }
        };

        $runtime = new ClientRuntime($transport, $clock, $logger);
        $runtime->setSettings((new ConnectionSettings())->setSocketTimeout(5));
        $runtime->openTransport();
        $runtime->markConnected();

        return $runtime;
    }

    public function testSendOnlyUnwrittenSuffix(): void
    {
        $runtime = $this->runtime([2, 0, 1, 2]);
        $runtime->writeToSocket('abcdef', 5);
        rewind(self::$socket);
        $this->assertSame('abcde', stream_get_contents(self::$socket));
        $this->assertSame(5, $runtime->getSentBytes());
    }

    public function testFailureAfterPartialWrite(): void
    {
        $runtime = $this->runtime([2, false]);
        $this->expectException(DataTransferException::class);
        try {
            $runtime->writeToSocket('abc', 3);
        } finally {
            $this->assertFalse($runtime->isConnected());
        }
    }

    public function testTimeoutWaitingForWritableSocket(): void
    {
        $runtime = $this->runtime([0], 0);
        $this->expectException(DataTransferException::class);
        $runtime->writeToSocket('abc', 3);
    }
}
