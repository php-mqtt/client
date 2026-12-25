<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

use PhpMqtt\Client\Exceptions\DataTransferException;
use PHPUnit\Framework\TestCase;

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

    private function client(array $writes, int $ready = 1): MqttClient
    {
        self::$ready  = $ready;
        self::$writes = $writes;
        self::$socket = fopen('php://temp', 'w+');
        $client = new class ('localhost') extends MqttClient {
            protected function establishSocketConnection(): void
            {
                $this->socket = SocketWriteTest::$socket;
            }

            protected function performConnectionHandshake(bool $useCleanSession = false): void
            {
            }

            public function send(string $data, int $length): void
            {
                $this->writeToSocket($data, $length);
            }
        };
        $client->connect();

        return $client;
    }

    public function testSendOnlyUnwrittenSuffix(): void
    {
        $client = $this->client([2, 0, 1, 2]);
        $client->send('abcdef', 5);
        rewind(self::$socket);
        $this->assertSame('abcde', stream_get_contents(self::$socket));
        $this->assertSame(5, $client->getSentBytes());
    }

    public function testFailureAfterPartialWrite(): void
    {
        $client = $this->client([2, false]);
        $this->expectException(DataTransferException::class);
        try {
            $client->send('abc', 3);
        } finally {
            $this->assertFalse($client->isConnected());
        }
    }

    public function testTimeoutWaitingForWritableSocket(): void
    {
        $client = $this->client([0], 0);
        $this->expectException(DataTransferException::class);
        $client->send('abc', 3);
    }
}
