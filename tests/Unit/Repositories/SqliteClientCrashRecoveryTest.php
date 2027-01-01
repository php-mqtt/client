<?php

declare(strict_types=1);

namespace Tests\Unit\Repositories;

use PhpMqtt\Client\Persistence\OutgoingState;
use PhpMqtt\Client\Persistence\PendingIncomingPublish;
use PhpMqtt\Client\Persistence\PendingPublish;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\Repositories\SqliteRepository;
use PHPUnit\Framework\TestCase;
use Tests\Helpers\SqliteTestHelpers;

/**
 * Client-level crash-recovery tests over a real loopback socket and a subprocess client (RFC §12.4 X2).
 *
 * The parent process runs a minimal fake MQTT 3 broker on a localhost socket and kills the child
 * client after observing real wire packets. A fresh repository/client instance must recover the
 * documented durable state and replay the expected packet types with the correct DUP flag.
 *
 * @package Tests\Unit\Repositories
 */
class SqliteClientCrashRecoveryTest extends TestCase
{
    use SqliteTestHelpers;

    private const SESSION_ID = 'sqlite-client-crash-session';

    private string $directory;

    /** @var array<int, resource> */
    private array $workerPipes = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('The pdo_sqlite extension is required for SQLite client crash tests.');
        }

        if (!function_exists('proc_open')) {
            $this->markTestSkipped('The proc_open function is required for SQLite client crash tests.');
        }

        $this->directory = $this->createSqliteDirectory('php-mqtt-sqlite-client-crash-');
    }

    protected function tearDown(): void
    {
        $this->removeSqliteDirectories();

        parent::tearDown();
    }

    /**
     * Starts a loopback fake broker and returns [server, host, port].
     *
     * @return array{0: resource, 1: string, 2: int}
     */
    private function startBroker(): array
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

        $this->assertIsResource($server, sprintf('Could not start fake broker: %s', $errstr));

        $address = stream_socket_get_name($server, false);
        $this->assertIsString($address);

        [$host, $port] = explode(':', $address);

        return [$server, $host, (int) $port];
    }

    /**
     * Spawns the client crash worker and returns [process, pipes].
     *
     * @param string[] $arguments
     * @return array{0: resource, 1: array<int, resource>}
     */
    private function startWorker(array $arguments): array
    {
        $command = array_merge(
            [PHP_BINARY, __DIR__ . '/Fixtures/sqlite_client_crash_worker.php'],
            $arguments
        );

        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        $this->assertIsResource($process, 'Could not start the SQLite client crash worker.');

        fclose($pipes[0]);

        $this->workerPipes = $pipes;

        return [$process, $pipes];
    }

    /**
     * Accepts one worker connection and completes an MQTT 3 CONNECT/CONNACK exchange.
     *
     * @param resource $server
     * @return resource
     */
    private function acceptClient($server, bool $sessionPresent)
    {
        $connection = stream_socket_accept($server, 10.0);

        $this->assertIsResource($connection, 'The client worker did not connect to the fake broker.');

        stream_set_blocking($connection, true);
        stream_set_timeout($connection, 5);

        $connect = $this->readPacket($connection);
        $this->assertSame(1, $connect['type'], 'The first client packet must be CONNECT.');

        $this->writeAll($connection, "\x20\x02" . ($sessionPresent ? "\x01" : "\x00") . "\x00");

        return $connection;
    }

    /**
     * Reads one MQTT packet from the socket and returns its type, flags and body.
     *
     * @param resource $connection
     * @return array{type: int, flags: int, body: string}
     */
    private function readPacket($connection): array
    {
        $first = ord($this->readExact($connection, 1));

        $remaining    = 0;
        $multiplier   = 1;
        $lengthBytes  = '';

        do {
            $byte        = ord($this->readExact($connection, 1));
            $lengthBytes .= chr($byte);
            $remaining  += ($byte & 127) * $multiplier;
            $multiplier *= 128;
        } while (($byte & 128) !== 0);

        $body = $remaining > 0 ? $this->readExact($connection, $remaining) : '';

        return [
            'type'  => $first >> 4,
            'flags' => $first & 0x0F,
            'body'  => $body,
        ];
    }

    /**
     * Reads exactly the requested number of bytes from a blocking socket.
     *
     * @param resource $connection
     */
    private function readExact($connection, int $length): string
    {
        $data = '';

        while (strlen($data) < $length) {
            $chunk = fread($connection, $length - strlen($data));

            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($connection);

                $this->assertFalse((bool) ($meta['timed_out'] ?? false), 'Timed out waiting for client bytes.');

                $stderr = isset($this->workerPipes[2]) ? stream_get_contents($this->workerPipes[2]) : '';

                $this->assertFalse(feof($connection), 'The client closed the connection before completing the packet. Worker stderr: ' . (string) $stderr);

                usleep(1000);
                continue;
            }

            $data .= $chunk;
        }

        return $data;
    }

    /**
     * Writes all given bytes to a socket.
     *
     * @param resource $connection
     */
    private function writeAll($connection, string $data): void
    {
        $written = 0;
        $length  = strlen($data);

        while ($written < $length) {
            $result = fwrite($connection, substr($data, $written));

            $this->assertIsInt($result, 'Could not write to the client connection.');

            $written += $result;
        }
    }

    /**
     * Encodes an MQTT remaining length.
     */
    private function encodeRemainingLength(int $length): string
    {
        $encoded = '';

        do {
            $byte     = $length % 128;
            $length   = intdiv($length, 128);
            $encoded .= chr($length > 0 ? $byte | 128 : $byte);
        } while ($length > 0);

        return $encoded;
    }

    /**
     * Builds a PUBLISH packet body for the fake broker.
     */
    private function publishPacket(int $qualityOfService, bool $duplicate, string $topic, int $packetId, string $payload): string
    {
        $flags = ($qualityOfService << 1) | ($duplicate ? 0x08 : 0x00);
        $body  = pack('n', strlen($topic)) . $topic . pack('n', $packetId) . $payload;

        return chr(0x30 | $flags) . $this->encodeRemainingLength(strlen($body)) . $body;
    }

    /**
     * Waits for a worker to terminate, killing it after the timeout.
     *
     * @param resource $process
     * @param array<int, resource> $pipes
     * @return array<string, mixed>
     */
    private function waitForExit($process, array $pipes, float $timeout = 5.0): array
    {
        $deadline = microtime(true) + $timeout;
        $status   = proc_get_status($process);

        while (($status['running'] ?? true) === true && microtime(true) < $deadline) {
            usleep(5000);
            $status = proc_get_status($process);
        }

        if (($status['running'] ?? true) === true) {
            proc_terminate($process, 9);
            $status = proc_get_status($process);
        }

        $stderr = stream_get_contents($pipes[2]);
        $stdout = stream_get_contents($pipes[1]);

        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $this->assertSame('', $stderr, 'The client crash worker must not emit PHP warnings or errors.');
        $this->assertSame('', $stdout, 'The client crash worker must not emit stdout output.');

        return $status;
    }

    /**
     * Builds the worker argument list.
     *
     * @return string[]
     */
    private function workerArguments(string $databasePath, string $clientId, string $host, int $port, string $scenario, string $topic, ?string $outputFile = null): array
    {
        $arguments = [$databasePath, self::SESSION_ID, $clientId, $host, (string) $port, $scenario, $topic];

        if ($outputFile !== null) {
            $arguments[] = $outputFile;
        }

        return $arguments;
    }

    public function testClientCrashAfterQos1PublishLeavesAwaitingAckAndReplaysWithDuplicateFlag(): void
    {
        $path     = $this->sqlitePath($this->directory, 'client-publish.sqlite');
        $topic    = 'crash/client/publish';
        $clientId = 'crash-publish-client';
        [$server, $host, $port] = $this->startBroker();

        [$process, $pipes] = $this->startWorker($this->workerArguments($path, $clientId, $host, $port, 'mqtt3_publish_qos1', $topic));
        $connection        = $this->acceptClient($server, false);

        $publish = $this->readPacket($connection);

        $this->assertSame(3, $publish['type'], 'The client must write a PUBLISH packet after recording its transmission.');
        $this->assertSame(1, ($publish['flags'] >> 1) & 0x03, 'The crash publish must use QoS 1.');
        $this->assertSame(0, ($publish['flags'] >> 3) & 0x01, 'The initial PUBLISH must not set DUP.');
        $this->assertSame($this->publishBody($topic, 1, 'crashed-after-send'), $publish['body']);

        // Kill the client after the PUBLISH bytes reached the fake broker and before any PUBACK.
        proc_terminate($process, 9);
        $status = $this->waitForExit($process, $pipes);

        $this->assertTrue(
            ($status['signaled'] ?? false) === true || ($status['exitcode'] ?? 0) === 137,
            'Expected the client worker to be killed abruptly after writing PUBLISH.'
        );

        fclose($connection);

        $repository = SqliteRepository::createForFile($path, self::SESSION_ID);
        $record     = $repository->getPendingOutgoing(1);

        $this->assertInstanceOf(PendingPublish::class, $record);
        $this->assertSame(OutgoingState::AWAITING_ACK, $record->state);
        $this->assertSame(1, $record->sendAttempts);
        $this->assertSame($topic, $record->topicName);
        $this->assertSame('crashed-after-send', $record->payload);
        unset($repository);

        // Start a fresh client process against the same SQLite file and fake broker session.
        [$replayProcess, $replayPipes] = $this->startWorker($this->workerArguments($path, $clientId, $host, $port, 'mqtt3_publish_qos1_replay', $topic));
        $replayConnection              = $this->acceptClient($server, true);

        $replay = $this->readPacket($replayConnection);

        $this->assertSame(3, $replay['type'], 'The restarted client must replay the pending PUBLISH.');
        $this->assertSame(1, ($replay['flags'] >> 1) & 0x03);
        $this->assertSame(1, ($replay['flags'] >> 3) & 0x01, 'The replayed PUBLISH must set DUP=1.');
        $this->assertSame($this->publishBody($topic, 1, 'crashed-after-send'), $replay['body'], 'The same packet ID, topic and payload must be replayed.');

        $this->writeAll($replayConnection, "\x40\x02\x00\x01");
        $replayStatus = $this->waitForExit($replayProcess, $replayPipes);

        $this->assertSame(0, $replayStatus['exitcode'] ?? 0, 'The restarted client must settle the PUBLISH after PUBACK.');
        fclose($replayConnection);
        fclose($server);

        $repository = SqliteRepository::createForFile($path, self::SESSION_ID);
        $this->assertSame(0, $repository->countPendingOutgoing());
    }

    public function testClientCrashAfterCallbackDeliveryBeforeDeleteKeepsPendingIncomingForDuplicateDelivery(): void
    {
        $path     = $this->sqlitePath($this->directory, 'client-incoming.sqlite');
        $topic    = 'crash/client/incoming';
        $clientId = 'crash-incoming-client';
        [$server, $host, $port] = $this->startBroker();

        [$process, $pipes] = $this->startWorker($this->workerArguments($path, $clientId, $host, $port, 'mqtt3_incoming_qos2_callback_kill', $topic));
        $connection        = $this->acceptClient($server, false);

        $subscribe = $this->readPacket($connection);
        $this->assertSame(8, $subscribe['type'], 'The client must send SUBSCRIBE.');
        $this->writeAll($connection, "\x90\x03" . substr($subscribe['body'], 0, 2) . "\x02");

        $this->writeAll($connection, $this->publishPacket(2, false, $topic, 7, 'callback-crash'));
        $publishReceived = $this->readPacket($connection);
        $this->assertSame(5, $publishReceived['type'], 'The client must send PUBREC for incoming QoS 2.');
        $this->assertSame("\x00\x07", $publishReceived['body']);

        $this->writeAll($connection, "\x62\x02\x00\x07");

        // The callback kills the worker during PUBREL delivery, before removePendingIncoming runs.
        $status = $this->waitForExit($process, $pipes);
        $this->assertTrue(
            ($status['signaled'] ?? false) === true || ($status['exitcode'] ?? 0) === 137,
            'Expected the client worker to die inside the callback.'
        );
        fclose($connection);

        $repository = SqliteRepository::createForFile($path, self::SESSION_ID);
        $pending    = $repository->getPendingIncoming(7);

        $this->assertInstanceOf(PendingIncomingPublish::class, $pending);
        $this->assertSame('callback-crash', $pending->message->payload);
        $this->assertCount(1, $pending->matchingSubscriptions);
        $this->assertSame(1, $repository->countPendingIncoming());
        unset($repository);

        // A restarted client receives the duplicate PUBLISH, then PUBREL, and delivers exactly once more.
        // The active subscription is already durable and verified by Session Present=1, so subscribe()
        // binds the callback without sending another SUBSCRIBE packet.
        $outputFile = $this->directory . '/callback-output.txt';
        [$replayProcess, $replayPipes] = $this->startWorker($this->workerArguments($path, $clientId, $host, $port, 'mqtt3_incoming_qos2_callback_record', $topic, $outputFile));
        $replayConnection              = $this->acceptClient($server, true);

        $this->writeAll($replayConnection, $this->publishPacket(2, true, $topic, 7, 'callback-crash'));
        $replayPubRec = $this->readPacket($replayConnection);
        $this->assertSame(5, $replayPubRec['type']);
        $this->assertSame("\x00\x07", $replayPubRec['body']);

        $this->writeAll($replayConnection, "\x62\x02\x00\x07");
        $pubComp = $this->readPacket($replayConnection);
        $this->assertSame(7, $pubComp['type'], 'The restarted client must finish with PUBCOMP.');
        $this->assertSame("\x00\x07", $pubComp['body']);

        $replayStatus = $this->waitForExit($replayProcess, $replayPipes);
        $this->assertSame(0, $replayStatus['exitcode'] ?? 0, 'The restarted client must settle after PUBCOMP.');
        fclose($replayConnection);
        fclose($server);

        $this->assertSame('callback-crash', file_get_contents($outputFile));

        $repository = SqliteRepository::createForFile($path, self::SESSION_ID);
        $this->assertSame(0, $repository->countPendingIncoming());
        $this->assertNull($repository->getPendingIncoming(7));
    }

    public function testClientKilledAfterIncomingDeleteBeforePubCompLeavesNoPendingIncoming(): void
    {
        $path     = $this->sqlitePath($this->directory, 'client-after-delete.sqlite');
        $topic    = 'crash/client/after-delete';
        $clientId = 'crash-after-delete-client';
        [$server, $host, $port] = $this->startBroker();

        [$process, $pipes] = $this->startWorker($this->workerArguments($path, $clientId, $host, $port, 'mqtt3_incoming_qos2_after_delete_before_pubcomp', $topic));
        $connection        = $this->acceptClient($server, false);

        $subscribe = $this->readPacket($connection);
        $this->assertSame(8, $subscribe['type']);
        $this->writeAll($connection, "\x90\x03" . substr($subscribe['body'], 0, 2) . "\x02");

        $this->writeAll($connection, $this->publishPacket(2, false, $topic, 9, 'delete-crash'));
        $publishReceived = $this->readPacket($connection);
        $this->assertSame(5, $publishReceived['type']);
        $this->assertSame("\x00\x09", $publishReceived['body']);

        $this->writeAll($connection, "\x62\x02\x00\x09");

        $status = $this->waitForExit($process, $pipes);
        $this->assertTrue(
            ($status['signaled'] ?? false) === true || ($status['exitcode'] ?? 0) === 137,
            'Expected the client worker to die before writing PUBCOMP.'
        );

        stream_set_blocking($connection, false);
        $leftover = stream_get_contents($connection);
        fclose($connection);
        fclose($server);

        $this->assertFalse(str_contains((string) $leftover, "\x70"), 'PUBCOMP must not have been written after the crash window.');

        $repository = SqliteRepository::createForFile($path, self::SESSION_ID);
        $this->assertSame(0, $repository->countPendingIncoming());
        $this->assertNull($repository->getPendingIncoming(9));
    }

    private function publishBody(string $topic, int $packetId, string $payload): string
    {
        return pack('n', strlen($topic)) . $topic . pack('n', $packetId) . $payload;
    }
}
