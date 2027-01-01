<?php

declare(strict_types=1);

namespace Tests\Unit\Repositories;

use PhpMqtt\Client\Persistence\OutgoingState;
use PhpMqtt\Client\Persistence\PendingIncomingPublish;
use PhpMqtt\Client\Persistence\PendingPublish;
use PhpMqtt\Client\Persistence\ProtocolFamily;
use PhpMqtt\Client\Persistence\SessionDescriptor;
use PhpMqtt\Client\Persistence\UtcTime;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\Repositories\RedisRepository;
use PHPUnit\Framework\TestCase;
use Tests\Helpers\RedisTestHelpers;

/**
 * Crash-recovery tests for the Redis repository using abrupt subprocess termination (RFC §12.4 X2).
 *
 * A child PHP process performs durable transitions against Redis and terminates abruptly after the
 * transition commits. A fresh repository instance must observe exactly the last committed state.
 *
 * @package Tests\Unit\Repositories
 */
class RedisRepositoryCrashTest extends TestCase
{
    use RedisTestHelpers;

    private const SESSION_ID = 'crash-session@tcp://localhost:1883';

    private string $keyPrefix;

    protected function setUp(): void
    {
        parent::setUp();

        $this->requireRedis();

        if (!function_exists('proc_open')) {
            $this->markTestSkipped('The proc_open function is required for Redis crash-recovery tests.');
        }

        $this->keyPrefix = $this->uniqueRedisPrefix();
    }

    protected function tearDown(): void
    {
        $this->clearRedisPrefix($this->keyPrefix);

        parent::tearDown();
    }

    /**
     * Runs the crash worker subprocess and asserts it terminated abruptly without PHP errors.
     */
    private function runCrashWorker(string $scenario): void
    {
        $command = [
            PHP_BINARY,
            __DIR__ . '/Fixtures/redis_crash_worker.php',
            $this->redisHost(),
            (string) $this->redisPort(),
            $this->keyPrefix,
            self::SESSION_ID,
            $scenario,
        ];

        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        $this->assertIsResource($process, 'Could not start the Redis crash worker subprocess.');

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout   = '';
        $stderr   = '';
        $status   = proc_get_status($process);
        $deadline = microtime(true) + 5.0;

        while (($status['running'] ?? true) === true && microtime(true) < $deadline) {
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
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
        $this->assertTrue(
            ($status['signaled'] ?? false) === true || ($status['exitcode'] ?? 0) === 137,
            sprintf('Expected the crash worker to terminate abruptly, got status %s.', var_export($status, true))
        );
    }

    private function openCrashRepository(): RedisRepository
    {
        return RedisRepository::create(
            connection: $this->createRedisConnection(),
            sessionId: self::SESSION_ID,
            keyPrefix: $this->keyPrefix
        );
    }

    public function testAbruptDeathAfterPendingInsertLeavesQueuedRecordAndAdvancedCursor(): void
    {
        $this->runCrashWorker('after_pending_insert');
        $repository = $this->openCrashRepository();

        $record = $repository->getPendingOutgoing(1);
        $this->assertInstanceOf(PendingPublish::class, $record);
        $this->assertSame(OutgoingState::QUEUED, $record->state);
        $this->assertSame(0, $record->sendAttempts);
        $this->assertNull($record->lastSentAt);
        $this->assertSame('events/crash', $record->topicName);
        $this->assertSame('payload', $record->payload);
        $this->assertSame(1, $record->sequence);

        $next = $repository->createPendingPublish('events/next', 'x', QualityOfService::AT_LEAST_ONCE, false);
        $this->assertSame(2, $next->messageId);
        $this->assertSame(2, $next->sequence);
    }

    public function testAbruptDeathAfterTransmissionCommitLeavesAwaitingAckForDuplicateReplay(): void
    {
        $this->runCrashWorker('after_send');
        $repository = $this->openCrashRepository();
        $record     = $repository->getPendingOutgoing(1);

        $this->assertInstanceOf(PendingPublish::class, $record);
        $this->assertSame(OutgoingState::AWAITING_ACK, $record->state);
        $this->assertSame(1, $record->sendAttempts);
        $this->assertNotNull($record->lastSentAt);
        $this->assertSame(
            UtcTime::fromDateTimeImmutable(new \DateTimeImmutable('2027-01-01T00:00:00.000000+00:00'))->toMicroseconds(),
            $record->lastSentAt !== null ? UtcTime::fromDateTimeImmutable($record->lastSentAt)->toMicroseconds() : null
        );

        $replayed = $repository->recordOutgoingTransmission(1, new \DateTimeImmutable('2027-01-01T00:00:05.000000+00:00'));
        $this->assertSame(OutgoingState::AWAITING_ACK, $replayed?->state);
        $this->assertSame(2, $replayed?->sendAttempts);
    }

    public function testAbruptDeathAfterPubRecCommitLeavesAwaitingPubCompWithPubRecSequence(): void
    {
        $this->runCrashWorker('after_pubrec');
        $repository = $this->openCrashRepository();
        $record     = $repository->getPendingOutgoing(1);

        $this->assertInstanceOf(PendingPublish::class, $record);
        $this->assertSame(OutgoingState::AWAITING_PUBCOMP, $record->state);
        $this->assertSame(2, $record->qualityOfService);
        $this->assertSame(1, $record->sequence);
        $this->assertNotNull($record->pubRecSequence);
        $this->assertSame(1, $record->sendAttempts);

        $pubRel = $repository->recordOutgoingTransmission(1, new \DateTimeImmutable('2027-01-01T00:00:01.000000+00:00'));
        $this->assertSame(OutgoingState::AWAITING_PUBCOMP, $pubRel?->state);
        $this->assertSame(2, $pubRel?->sendAttempts);
        $this->assertSame($record->pubRecSequence, $pubRel?->pubRecSequence);
    }

    public function testAbruptDeathAfterSubscribeCompletionLeavesVerifiedActiveSubscription(): void
    {
        $this->runCrashWorker('complete_subscribe');
        $repository = $this->openCrashRepository();

        $this->assertSame(0, $repository->countPendingOutgoing());
        $subscriptions = $repository->getSubscriptions();
        $this->assertCount(1, $subscriptions);
        $this->assertSame('events/#', $subscriptions[0]->topicFilter);
        $this->assertSame(1, $subscriptions[0]->qualityOfService);
        $this->assertSame(1, $repository->getSubscriptionSourceSequence('events/#'));
    }

    public function testAbruptDeathAfterIncomingInsertKeepsRecordForPubRelDeliveryWindow(): void
    {
        $this->runCrashWorker('after_incoming_insert');
        $repository = $this->openCrashRepository();
        $pending    = $repository->getPendingIncoming(9);

        $this->assertInstanceOf(PendingIncomingPublish::class, $pending);
        $this->assertSame('hello', $pending->message->payload);
        $this->assertSame('events/a', $pending->message->topic);
        $this->assertCount(1, $pending->matchingSubscriptions);
        $this->assertSame('events/#', $pending->matchingSubscriptions[0]->topicFilter);
        $this->assertSame(1, $repository->countPendingIncoming());

        $removed = $repository->removePendingIncoming(9);
        $this->assertNotNull($removed);
        $this->assertNull($repository->removePendingIncoming(9));
        $this->assertSame(0, $repository->countPendingIncoming());
    }

    public function testAbruptDeathAfterIncomingDeletePreventsRedeliveryOnDuplicatePubRel(): void
    {
        $this->runCrashWorker('after_incoming_delete');
        $repository = $this->openCrashRepository();

        $this->assertSame(0, $repository->countPendingIncoming());
        $this->assertNull($repository->getPendingIncoming(9));
        $this->assertNull($repository->removePendingIncoming(9));
    }

    public function testWorkerInitializesDescriptorAsPartOfCrashRecovery(): void
    {
        $this->runCrashWorker('after_pending_insert');
        $repository = $this->openCrashRepository();

        $this->assertEquals(
            new SessionDescriptor(ProtocolFamily::MQTT5, '5.0', 'crash-client', 'tcp://localhost:1883'),
            $repository->getSessionMetadata()?->descriptor
        );
    }
}