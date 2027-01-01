<?php

declare(strict_types=1);

namespace Tests\Unit\Repositories;

use PDO;
use PhpMqtt\Client\Persistence\OutgoingState;
use PhpMqtt\Client\Persistence\PendingIncomingPublish;
use PhpMqtt\Client\Persistence\PendingPublish;
use PhpMqtt\Client\Persistence\PendingSubscribe;
use PhpMqtt\Client\Persistence\SubscriptionRecord;
use PhpMqtt\Client\Persistence\UtcTime;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\Repositories\SqliteRepository;
use PHPUnit\Framework\TestCase;
use Tests\Helpers\SqliteTestHelpers;

/**
 * Crash-recovery tests for the SQLite repository using abrupt subprocess termination (RFC §12.4 X2).
 *
 * A child PHP process performs durable transitions on a file database and is killed with SIGKILL
 * immediately after the transition commits. A fresh repository instance must observe exactly the
 * last committed state and SQLite must pass its integrity check.
 *
 * @package Tests\Unit\Repositories
 */
class SqliteRepositoryCrashTest extends TestCase
{
    use SqliteTestHelpers;

    private const SESSION_ID = 'crash-session@tcp://localhost:1883';

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('The pdo_sqlite extension is required for SQLite repository tests.');
        }

        if (!function_exists('proc_open')) {
            $this->markTestSkipped('The proc_open function is required for SQLite crash-recovery tests.');
        }

        $this->directory = $this->createSqliteDirectory('php-mqtt-sqlite-crash-');
    }

    protected function tearDown(): void
    {
        $this->removeSqliteDirectories();

        parent::tearDown();
    }

    /**
     * Runs the crash worker subprocess and asserts it terminated abruptly without PHP errors.
     */
    private function runCrashWorker(string $databasePath, string $scenario): void
    {
        $command = [PHP_BINARY, __DIR__ . '/Fixtures/sqlite_crash_worker.php', $databasePath, self::SESSION_ID, $scenario];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        $this->assertIsResource($process, 'Could not start the SQLite crash worker subprocess.');

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout   = '';
        $stderr   = '';
        $status   = proc_get_status($process);
        $deadline = microtime(true) + 5.0;

        while (($status['running'] ?? true) === true && microtime(true) < $deadline) {
            $stdout  .= (string) stream_get_contents($pipes[1]);
            $stderr  .= (string) stream_get_contents($pipes[2]);
            usleep(5000);
            $status = proc_get_status($process);
        }

        if (($status['running'] ?? true) === true) {
            proc_terminate($process, 9);
            $status = proc_get_status($process);
        }

        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $this->assertSame('', $stderr, 'The crash worker must not emit PHP warnings or errors.');
        $this->assertSame('', $stdout);
        $this->assertFalse($status['running'] ?? true, 'The crash worker did not terminate in time.');

        // Either the process died from SIGKILL (posix) or exited with the fallback code 137.
        $this->assertTrue(
            ($status['signaled'] ?? false) === true || ($status['exitcode'] ?? 0) === 137,
            sprintf('Expected the crash worker to terminate abruptly, got status %s.', var_export($status, true))
        );
    }

    private function openCrashRepository(string $databasePath): SqliteRepository
    {
        return SqliteRepository::createForFile($databasePath, self::SESSION_ID);
    }

    private function assertDatabaseIntegrity(string $databasePath): void
    {
        $connection = new PDO('sqlite:' . $databasePath);
        $result     = $connection->query('PRAGMA integrity_check')->fetchColumn();

        $this->assertSame('ok', $result);
    }

    public function testAbruptDeathAfterPendingInsertLeavesQueuedRecordAndAdvancedCursor(): void
    {
        $path = $this->sqlitePath($this->directory, 'crash-pending.sqlite');
        $this->runCrashWorker($path, 'after_pending_insert');
        $this->assertDatabaseIntegrity($path);

        $repository = $this->openCrashRepository($path);

        $record = $repository->getPendingOutgoing(1);
        $this->assertInstanceOf(PendingPublish::class, $record);
        $this->assertSame(OutgoingState::QUEUED, $record->state);
        $this->assertSame(0, $record->sendAttempts);
        $this->assertNull($record->lastSentAt);
        $this->assertSame('events/crash', $record->topicName);
        $this->assertSame('payload', $record->payload);
        $this->assertSame(1, $record->sequence);

        // Cursor and sequence survived the crash: the next allocation continues sequentially.
        $next = $repository->createPendingPublish('events/next', 'x', QualityOfService::AT_LEAST_ONCE, false);
        $this->assertSame(2, $next->messageId);
        $this->assertSame(2, $next->sequence);
    }

    public function testAbruptDeathAfterTransmissionCommitLeavesAwaitingAckForDuplicateReplay(): void
    {
        $path = $this->sqlitePath($this->directory, 'crash-send.sqlite');
        $this->runCrashWorker($path, 'after_send');
        $this->assertDatabaseIntegrity($path);

        $repository = $this->openCrashRepository($path);
        $record     = $repository->getPendingOutgoing(1);

        $this->assertInstanceOf(PendingPublish::class, $record);
        $this->assertSame(OutgoingState::AWAITING_ACK, $record->state);
        $this->assertSame(1, $record->sendAttempts);
        $this->assertNotNull($record->lastSentAt);
        $this->assertSame(
            UtcTime::fromDateTimeImmutable(new \DateTimeImmutable('2027-01-01T00:00:00.000000+00:00'))->toMicroseconds(),
            UtcTime::fromDateTimeImmutable($record->lastSentAt)->toMicroseconds()
        );
        $this->assertSame(1, $record->sequence);

        // Replay uses recordOutgoingTransmission again and increments the attempt counter.
        $replayed = $repository->recordOutgoingTransmission(1, new \DateTimeImmutable('2027-01-01T00:00:05.000000+00:00'));
        $this->assertSame(OutgoingState::AWAITING_ACK, $replayed?->state);
        $this->assertSame(2, $replayed?->sendAttempts);
    }

    public function testAbruptDeathAfterPubRecCommitLeavesAwaitingPubCompWithPubRecSequence(): void
    {
        $path = $this->sqlitePath($this->directory, 'crash-pubrec.sqlite');
        $this->runCrashWorker($path, 'after_pubrec');
        $this->assertDatabaseIntegrity($path);

        $repository = $this->openCrashRepository($path);
        $record     = $repository->getPendingOutgoing(1);

        $this->assertInstanceOf(PendingPublish::class, $record);
        $this->assertSame(OutgoingState::AWAITING_PUBCOMP, $record->state);
        $this->assertSame(2, $record->qualityOfService);
        $this->assertSame(1, $record->sequence);
        $this->assertNotNull($record->pubRecSequence);
        $this->assertSame(1, $record->sendAttempts);

        // PUBREL replay commits another transmission attempt without changing pubRecSequence.
        $pubRel = $repository->recordOutgoingTransmission(1, new \DateTimeImmutable('2027-01-01T00:00:01.000000+00:00'));
        $this->assertSame(OutgoingState::AWAITING_PUBCOMP, $pubRel?->state);
        $this->assertSame(2, $pubRel?->sendAttempts);
        $this->assertSame($record->pubRecSequence, $pubRel?->pubRecSequence);
    }

    public function testAbruptDeathAfterSubscribeCompletionLeavesVerifiedActiveSubscription(): void
    {
        $path = $this->sqlitePath($this->directory, 'crash-subscribe.sqlite');
        $this->runCrashWorker($path, 'complete_subscribe');
        $this->assertDatabaseIntegrity($path);

        $repository = $this->openCrashRepository($path);

        $this->assertSame(0, $repository->countPendingOutgoing());
        $subscriptions = $repository->getSubscriptions();
        $this->assertCount(1, $subscriptions);
        $this->assertSame('events/#', $subscriptions[0]->topicFilter);
        $this->assertSame(1, $subscriptions[0]->qualityOfService);

        // The SUBACK transaction deleted the pending SUBSCRIBE and recorded its request sequence.
        $pendingSequence = 1;
        $this->assertSame($pendingSequence, $repository->getSubscriptionSourceSequence('events/#'));
    }

    public function testAbruptDeathAfterIncomingInsertKeepsRecordForPubRelDeliveryWindow(): void
    {
        $path = $this->sqlitePath($this->directory, 'crash-incoming.sqlite');
        $this->runCrashWorker($path, 'after_incoming_insert');
        $this->assertDatabaseIntegrity($path);

        $repository = $this->openCrashRepository($path);
        $pending    = $repository->getPendingIncoming(9);

        $this->assertInstanceOf(PendingIncomingPublish::class, $pending);
        $this->assertSame('hello', $pending->message->payload);
        $this->assertSame('events/a', $pending->message->topic);
        $this->assertCount(1, $pending->matchingSubscriptions);
        $this->assertSame('events/#', $pending->matchingSubscriptions[0]->topicFilter);
        $this->assertSame(1, $repository->countPendingIncoming());

        // Removing the record after delivery is the documented duplicate-delivery boundary.
        $removed = $repository->removePendingIncoming(9);
        $this->assertNotNull($removed);
        $this->assertNull($repository->removePendingIncoming(9));
        $this->assertSame(0, $repository->countPendingIncoming());
    }

    public function testAbruptDeathAfterIncomingDeletePreventsRedeliveryOnDuplicatePubRel(): void
    {
        $path = $this->sqlitePath($this->directory, 'crash-incoming-delete.sqlite');
        $this->runCrashWorker($path, 'after_incoming_delete');
        $this->assertDatabaseIntegrity($path);

        $repository = $this->openCrashRepository($path);

        $this->assertSame(0, $repository->countPendingIncoming());
        $this->assertNull($repository->getPendingIncoming(9));
        $this->assertNull($repository->removePendingIncoming(9));
    }
}
