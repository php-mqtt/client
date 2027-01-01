<?php

declare(strict_types=1);

namespace Tests\Unit\Repositories;

use PDO;
use PhpMqtt\Client\Exceptions\RepositoryException;
use PhpMqtt\Client\Exceptions\RepositoryLockedException;
use PhpMqtt\Client\Exceptions\RepositorySchemaMismatchException;
use PhpMqtt\Client\Persistence\OutgoingState;
use PhpMqtt\Client\Persistence\PendingIncomingPublish;
use PhpMqtt\Client\Persistence\PendingPublish;
use PhpMqtt\Client\Persistence\PendingSubscribe;
use PhpMqtt\Client\Persistence\PendingUnsubscribe;
use PhpMqtt\Client\Persistence\ProtocolFamily;
use PhpMqtt\Client\Persistence\SessionDescriptor;
use PhpMqtt\Client\Persistence\SubscriptionRecord;
use PhpMqtt\Client\Persistence\UtcTime;
use PhpMqtt\Client\PayloadFormatIndicator;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\PublishProperties;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\ReceivedMessage;
use PhpMqtt\Client\Repositories\SqliteRepository;
use PhpMqtt\Client\RetainHandling;
use PhpMqtt\Client\UserProperty;
use PHPUnit\Framework\TestCase;
use Tests\Helpers\SqliteTestHelpers;

/**
 * File-backed SQLite repository tests covering schema versioning, restart persistence, corruption
 * detection, concurrency/lock handling, session namespaces and transactional rollback.
 *
 * @package Tests\Unit\Repositories
 */
class SqliteRepositoryPersistenceTest extends TestCase
{
    use SqliteTestHelpers;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('The pdo_sqlite extension is required for SQLite repository tests.');
        }

        $this->directory = $this->createSqliteDirectory();
    }

    protected function tearDown(): void
    {
        $this->removeSqliteDirectories();

        parent::tearDown();
    }

    private function descriptor(string $clientId = 'sqlite-contract-client', string $server = 'tcp://localhost:1883'): SessionDescriptor
    {
        return new SessionDescriptor(ProtocolFamily::MQTT5, '5.0', $clientId, $server);
    }

    private function openRaw(string $path): PDO
    {
        $connection = new PDO('sqlite:' . $path);
        $connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        return $connection;
    }

    private function utc(float|int $timestamp): \DateTimeImmutable
    {
        return UtcTime::fromUnixTimestamp($timestamp)->toDateTimeImmutable();
    }

    /**
     * Creates a seeded database with pending outgoing/incoming records and subscriptions for corruption tests.
     *
     * @return array{path: string, publish: int, subscribe: int, unsubscribe: int, incoming: int}
     */
    private function seededDatabase(string $name): array
    {
        $path     = $this->sqlitePath($this->directory, $name);
        $database = SqliteRepository::createForFile($path, 'corrupt-session');

        $database->initializeSession($this->descriptor());
        $database->saveSessionMetadata(
            $database->getSessionMetadata()->withSessionExpiry(60, $this->utc(500.25))
        );

        $publish     = $database->createPendingPublish('events/q1', 'payload', QualityOfService::AT_LEAST_ONCE, false);
        $subscribe   = $database->createPendingSubscribe([
            new SubscriptionRecord('sensor/#', 1),
            new SubscriptionRecord('sensor/+/temp', 2, 5, [new UserProperty('region', 'eu')], true, true, RetainHandling::SEND_IF_NEW),
        ]);
        $unsubscribe = $database->createPendingUnsubscribe(['old/#'], [new UserProperty('reason', 'cleanup')]);

        $properties = new PublishProperties(
            payloadFormatIndicator: PayloadFormatIndicator::UTF8,
            messageExpiryInterval: 30,
            contentType: 'text/plain',
            responseTopic: 'responses/r',
            correlationData: "\x00\xffbinary",
            userProperties: [new UserProperty('k', 'v')],
            topicAlias: 2,
            subscriptionIdentifiers: [5]
        );

        $database->insertPendingIncoming(new PendingIncomingPublish(
            messageId: 9,
            message: new ReceivedMessage('sensor/a/temp', "\x00\xffpayload", QualityOfService::EXACTLY_ONCE, false, true, 9, $properties),
            expiresAt: $this->utc(600.000009),
            matchingSubscriptions: [new SubscriptionRecord('sensor/#', 2), new SubscriptionRecord('sensor/+/temp', 2)],
            receivedAt: $this->utc(599.000001)
        ));

        $database->upsertSubscription(new SubscriptionRecord('active/#', 1, null, [new UserProperty('owner', 'test')]));

        unset($database);

        return [
            'path'        => $path,
            'publish'     => $publish->messageId,
            'subscribe'   => $subscribe->messageId,
            'unsubscribe' => $unsubscribe->messageId,
            'incoming'    => 9,
        ];
    }

    public function testFreshFileDatabaseCreatesVersionOneSchemaWithWalMode(): void
    {
        $path     = $this->sqlitePath($this->directory, 'fresh.sqlite');
        $database = SqliteRepository::createForFile($path, 'fresh-session');

        $this->assertSame('wal', $database->getJournalMode());
        $this->assertSame('fresh-session', $database->getSessionId());

        $raw = $this->openRaw($path);

        $this->assertSame('1', (string) $raw->query("SELECT value FROM schema_meta WHERE key = 'schema_version'")->fetchColumn());
        $this->assertStringContainsString('SqliteRepository', (string) $raw->query("SELECT value FROM schema_meta WHERE key = 'created_with'")->fetchColumn());
        $this->assertSame('wal', strtolower((string) $raw->query('PRAGMA journal_mode')->fetchColumn()));

        $tables = $raw->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);

        foreach (['schema_meta', 'sessions', 'pending_outgoing', 'pending_outgoing_subscriptions', 'subscriptions', 'pending_incoming', 'pending_incoming_subscriptions'] as $table) {
            $this->assertContains($table, $tables);
        }

        unset($raw, $database);
    }

    public function testInMemoryDatabaseUsesMemoryJournalAndKeepsSchemaVersion(): void
    {
        $database = SqliteRepository::createForFile(':memory:', 'memory-session');

        $this->assertSame('memory', $database->getJournalMode());
        $this->assertNull($database->getSessionMetadata());
        $this->assertSame(0, $database->countPendingOutgoing());
    }

    public function testReopenRestoresAllDurableStateBinaryPayloadsAndCursor(): void
    {
        $path = $this->sqlitePath($this->directory, 'reopen.sqlite');

        $first = SqliteRepository::createForFile($path, 'restart-session');
        $first->initializeSession($this->descriptor());
        $first->saveSessionMetadata($first->getSessionMetadata()->withSessionExpiry(120, $this->utc(1000.5)));

        $binaryPayload     = "\x00\xff\xfeinvalid-utf8\x80\x81\x00";
        $binaryCorrelation = "\x00\x01\xfe\xffcorrelation\x00";
        $options           = new PublishOptions(
            payloadFormatIndicator: PayloadFormatIndicator::UTF8,
            messageExpiryInterval: 120,
            contentType: 'application/octet-stream',
            responseTopic: 'responses/topic',
            correlationData: $binaryCorrelation,
            userProperties: [new UserProperty('trace', 'abc'), new UserProperty('trace', 'def')],
            topicAlias: 3
        );

        $qos2Publish = $first->createPendingPublish(
            topicName: 'sensors/temp',
            payload: $binaryPayload,
            qualityOfService: QualityOfService::EXACTLY_ONCE,
            retain: true,
            publishOptions: $options,
            expiresAt: $this->utc(200.000007)
        );
        $first->recordOutgoingTransmission($qos2Publish->messageId, $this->utc(100.000001));
        $received = $first->markOutgoingPublishReceived($qos2Publish->messageId, $this->utc(101.000002));

        $this->assertSame(OutgoingState::AWAITING_PUBCOMP, $received?->state);

        $qos1Publish = $first->createPendingPublish('sensors/humidity', '', QualityOfService::AT_LEAST_ONCE, false);
        $first->recordOutgoingTransmission($qos1Publish->messageId, $this->utc(102.000003));

        $subscribe = $first->createPendingSubscribe([
            new SubscriptionRecord('sensors/+/temp', 2, 42, [new UserProperty('region', 'eu')], true, true, RetainHandling::SEND_IF_NEW),
        ]);

        $unsubscribe = $first->createPendingUnsubscribe(['a/#', 'b/#'], [new UserProperty('trace', 'unsub')]);

        $first->insertPendingIncoming(new PendingIncomingPublish(
            messageId: 17,
            message: new ReceivedMessage('sensors/a/temp', $binaryPayload, QualityOfService::EXACTLY_ONCE, true, false, 17, new PublishProperties(
                payloadFormatIndicator: PayloadFormatIndicator::UTF8,
                messageExpiryInterval: 30
            )),
            expiresAt: $this->utc(300.000009),
            matchingSubscriptions: [new SubscriptionRecord('sensors/#', 2)],
            receivedAt: $this->utc(299.000001)
        ));

        $first->upsertSubscription(new SubscriptionRecord('a/#', 0));
        $first->upsertSubscription(new SubscriptionRecord('b/#', 1));
        $first->setSubscriptionProvisional('b/#', true);

        $expectedOutgoing   = $first->getPendingOutgoingMessages();
        $expectedIncoming   = $first->getPendingIncoming(17);
        $expectedSubs       = $first->getSubscriptions();
        $expectedMetadata   = $first->getSessionMetadata();
        $expectedSourceB    = $first->getSubscriptionSourceSequence('b/#');

        unset($first);

        $raw = $this->openRaw($path);
        $this->assertSame('blob', $raw->query("SELECT typeof(payload) FROM pending_incoming WHERE packet_id = 17")->fetchColumn());
        $this->assertSame('blob', $raw->query("SELECT typeof(correlation_data) FROM pending_outgoing WHERE packet_id = {$qos2Publish->messageId}")->fetchColumn());
        unset($raw);

        $second = SqliteRepository::createForFile($path, 'restart-session');

        $this->assertEquals($expectedMetadata, $second->getSessionMetadata());
        $this->assertEquals($expectedOutgoing, $second->getPendingOutgoingMessages());
        $this->assertEquals($expectedIncoming, $second->getPendingIncoming(17));
        $this->assertEquals($expectedSubs, $second->getSubscriptions());
        $this->assertSame($expectedSourceB, $second->getSubscriptionSourceSequence('b/#'));
        $this->assertTrue($second->isSubscriptionProvisional('b/#'));
        $this->assertFalse($second->isSubscriptionProvisional('a/#'));

        $reloadedPublish = $second->getPendingOutgoing($qos2Publish->messageId);
        $this->assertInstanceOf(PendingPublish::class, $reloadedPublish);
        $this->assertSame($binaryPayload, $reloadedPublish->payload);
        $this->assertSame($binaryCorrelation, $reloadedPublish->publishOptions?->correlationData);
        $this->assertEquals($options, $reloadedPublish->publishOptions);
        $this->assertSame(200_000_007, $reloadedPublish->expiresAt !== null ? UtcTime::fromDateTimeImmutable($reloadedPublish->expiresAt)->toMicroseconds() : null);
        $this->assertSame($received?->pubRecSequence, $reloadedPublish->pubRecSequence);

        $this->assertSame('', $second->getPendingOutgoing($qos1Publish->messageId)?->payload);
        $this->assertInstanceOf(PendingSubscribe::class, $second->getPendingOutgoing($subscribe->messageId));
        $this->assertInstanceOf(PendingUnsubscribe::class, $second->getPendingOutgoing($unsubscribe->messageId));

        // The packet identifier cursor and sequence continue across process restarts.
        $nextPublish = $second->createPendingPublish('after/restart', 'x', QualityOfService::AT_LEAST_ONCE, false);
        $this->assertSame(5, $nextPublish->messageId);
        $this->assertGreaterThan(max(array_map(static fn ($record): int => $record->sequence, $expectedOutgoing)) + 2, $nextPublish->sequence);
        $this->assertSame($nextPublish->sequence + 1, $second->createPendingPublish('after/restart-2', 'y', QualityOfService::AT_LEAST_ONCE, false)->sequence);
    }

    public function testSessionNamespacesIsolateStateInOneDatabaseFile(): void
    {
        $path = $this->sqlitePath($this->directory, 'namespaces.sqlite');

        $connectionA = $this->openRaw($path);
        $connectionB = $this->openRaw($path);
        $repositoryA = SqliteRepository::create($connectionA, 'client-a@tcp://broker-a:1883');
        $repositoryB = SqliteRepository::create($connectionB, 'client-b@tcp://broker-b:1883');

        $repositoryA->initializeSession($this->descriptor('client-a', 'tcp://broker-a:1883'));
        $repositoryB->initializeSession($this->descriptor('client-b', 'tcp://broker-b:1883'));

        $this->assertEquals($this->descriptor('client-a', 'tcp://broker-a:1883'), $repositoryA->getSessionMetadata()?->descriptor);
        $this->assertEquals($this->descriptor('client-b', 'tcp://broker-b:1883'), $repositoryB->getSessionMetadata()?->descriptor);

        $first  = $repositoryA->createPendingPublish('a/one', '1', QualityOfService::AT_LEAST_ONCE, false);
        $second = $repositoryB->createPendingPublish('b/one', '2', QualityOfService::AT_LEAST_ONCE, false);

        $this->assertSame(1, $first->messageId);
        $this->assertSame(1, $second->messageId);
        $this->assertSame(1, $repositoryA->countPendingOutgoing());
        $this->assertSame(1, $repositoryB->countPendingOutgoing());
        $this->assertSame('a/one', $repositoryA->getPendingOutgoing(1)?->topicName ?? null);

        $repositoryA->upsertSubscription(new SubscriptionRecord('a/#', 1));
        $repositoryB->upsertSubscription(new SubscriptionRecord('b/#', 2));
        $this->assertSame(['a/#'], array_map(static fn (SubscriptionRecord $record): string => $record->topicFilter, $repositoryA->getSubscriptions()));
        $this->assertSame(['b/#'], array_map(static fn (SubscriptionRecord $record): string => $record->topicFilter, $repositoryB->getSubscriptions()));

        $repositoryA->insertPendingIncoming(new PendingIncomingPublish(5, new ReceivedMessage('a/one', 'in', QualityOfService::EXACTLY_ONCE, false, false, 5)));
        $this->assertSame(1, $repositoryA->countPendingIncoming());
        $this->assertSame(0, $repositoryB->countPendingIncoming());
        $this->assertNull($repositoryB->getPendingIncoming(5));

        // Resetting one namespace leaves the other namespace untouched in the same database file.
        $repositoryA->reset();

        $this->assertNull($repositoryA->getSessionMetadata());
        $this->assertSame(0, $repositoryA->countPendingOutgoing());
        $this->assertSame(0, $repositoryA->countSubscriptions());
        $this->assertEquals($this->descriptor('client-b', 'tcp://broker-b:1883'), $repositoryB->getSessionMetadata()?->descriptor);
        $this->assertSame(1, $repositoryB->countPendingOutgoing());
        $this->assertSame(1, $repositoryB->countSubscriptions());

        // Two connections bound to the same namespace observe each other's committed state.
        $repositoryASecond = SqliteRepository::create($this->openRaw($path), 'client-a@tcp://broker-a:1883');
        $repositoryASecond->initializeSession($this->descriptor('client-a', 'tcp://broker-a:1883'));
        $created = $repositoryASecond->createPendingPublish('a/two', '3', QualityOfService::AT_MOST_ONCE, false);
        $this->assertSame(1, $created->messageId);
        $this->assertSame(1, $repositoryA->countPendingOutgoing());
        $this->assertNotNull($repositoryA->getPendingOutgoing(1));
        $this->assertSame(2, $repositoryA->createPendingPublish('a/three', '4', QualityOfService::AT_LEAST_ONCE, false)->messageId);
    }

    public function testNewerSchemaVersionIsRejectedWithoutModifyingData(): void
    {
        $path     = $this->sqlitePath($this->directory, 'newer.sqlite');
        $database = SqliteRepository::createForFile($path, 'schema-session');
        $database->createPendingPublish('keep/me', 'payload', QualityOfService::AT_LEAST_ONCE, false);
        unset($database);

        $raw = $this->openRaw($path);
        $raw->exec("UPDATE schema_meta SET value = '99' WHERE key = 'schema_version'");
        unset($raw);

        try {
            SqliteRepository::createForFile($path, 'schema-session');
            $this->fail('Expected a schema mismatch exception.');
        } catch (RepositorySchemaMismatchException $exception) {
            $this->assertStringContainsString('99', $exception->getMessage());
        }

        $raw = $this->openRaw($path);
        $this->assertSame('99', (string) $raw->query("SELECT value FROM schema_meta WHERE key = 'schema_version'")->fetchColumn());
        $this->assertSame(1, (int) $raw->query('SELECT COUNT(*) FROM pending_outgoing')->fetchColumn());
        unset($raw);
    }

    public function testOlderOrMissingSchemaVersionIsMigratedForward(): void
    {
        // A database prepared with an explicit older version (0) and no tables is migrated to version 1.
        $path = $this->sqlitePath($this->directory, 'older.sqlite');
        $raw  = $this->openRaw($path);
        $raw->exec('CREATE TABLE schema_meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
        $raw->exec("INSERT INTO schema_meta (key, value) VALUES ('schema_version', '0')");
        unset($raw);

        $database = SqliteRepository::createForFile($path, 'migrated-session');
        $database->createPendingPublish('after/migration', 'payload', QualityOfService::AT_LEAST_ONCE, false);

        $raw = $this->openRaw($path);
        $this->assertSame('1', (string) $raw->query("SELECT value FROM schema_meta WHERE key = 'schema_version'")->fetchColumn());
        $this->assertSame(1, (int) $raw->query('SELECT COUNT(*) FROM pending_outgoing')->fetchColumn());
        unset($raw);

        // A malformed schema version is reported as corrupt metadata rather than silently reset.
        $corruptPath = $this->sqlitePath($this->directory, 'corrupt-schema.sqlite');
        $raw         = $this->openRaw($corruptPath);
        $raw->exec('CREATE TABLE schema_meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
        $raw->exec("INSERT INTO schema_meta (key, value) VALUES ('schema_version', 'not-a-version')");
        unset($raw);

        $this->expectException(RepositoryException::class);
        SqliteRepository::createForFile($corruptPath, 'corrupt-schema');
    }

    public function testRequiredTableMissingForCurrentSchemaIsRejected(): void
    {
        $path     = $this->sqlitePath($this->directory, 'missing-table.sqlite');
        $database = SqliteRepository::createForFile($path, 'schema-session');
        unset($database);

        $raw = $this->openRaw($path);
        $raw->exec('DROP TABLE subscriptions');
        unset($raw);

        $this->expectException(RepositoryException::class);
        $this->expectExceptionMessage('subscriptions');
        SqliteRepository::createForFile($path, 'schema-session');
    }

    /**
     * @return array<string, array{0: string, 1: callable(PDO, array{publish: int, subscribe: int, unsubscribe: int, incoming: int}): string}>
     */
    public function corruptRowProvider(): array
    {
        return [
            'invalid pending kind' => [
                "UPDATE pending_outgoing SET kind = 'bogus' WHERE kind = 'publish'",
                static fn (PDO $pdo): int => 1,
            ],
            'invalid pending state' => [
                "UPDATE pending_outgoing SET state = 'bogus' WHERE kind = 'unsubscribe'",
                static fn (PDO $pdo): int => 3,
            ],
            'qos 1 publish in pubcomp state' => [
                "UPDATE pending_outgoing SET state = 'awaiting_pubcomp' WHERE kind = 'publish'",
                static fn (PDO $pdo): int => 1,
            ],
            'publish without topic' => [
                "UPDATE pending_outgoing SET topic_name = NULL WHERE kind = 'publish'",
                static fn (PDO $pdo): int => 1,
            ],
            'invalid retain flag' => [
                "UPDATE pending_outgoing SET retain = 2 WHERE kind = 'publish'",
                static fn (PDO $pdo): int => 1,
            ],
            'invalid publish format indicator' => [
                "UPDATE pending_outgoing SET payload_format_indicator = 7, has_publish_options = 1 WHERE kind = 'publish'",
                static fn (PDO $pdo): int => 1,
            ],
            'invalid unsubscribe filters JSON' => [
                "UPDATE pending_outgoing SET unsubscribe_filters_json = 'not-json' WHERE kind = 'unsubscribe'",
                static fn (PDO $pdo): int => 3,
            ],
            'gapped pending subscription positions' => [
                "UPDATE pending_outgoing_subscriptions SET position = 5 WHERE position = 1",
                static fn (PDO $pdo): int => 2,
            ],
            'invalid active subscription retain handling' => [
                'UPDATE subscriptions SET retain_handling = 99',
                null,
            ],
            'malformed active subscription user properties' => [
                "UPDATE subscriptions SET user_properties_json = '{broken'",
                null,
            ],
            'invalid incoming subscription identifiers' => [
                "UPDATE pending_incoming SET subscription_identifiers_json = '{\"a\": 1}' WHERE packet_id = 9",
                static fn (PDO $pdo): int => 9,
            ],
            'invalid incoming payload format indicator' => [
                "UPDATE pending_incoming SET payload_format_indicator = 7 WHERE packet_id = 9",
                static fn (PDO $pdo): int => 9,
            ],
            'invalid incoming quality of service' => [
                "UPDATE pending_incoming SET quality_of_service = 5 WHERE packet_id = 9",
                static fn (PDO $pdo): int => 9,
            ],
            'invalid session protocol family' => [
                "UPDATE sessions SET protocol_family = 'bogus'",
                null,
            ],
        ];
    }

    /**
     * @dataProvider corruptRowProvider
     * @param callable(PDO): int|null $incomingSelector Returns the pending incoming packet id to read, or null for other getters.
     */
    public function testCorruptRowsThrowRepositoryException(string $corruption, ?callable $incomingSelector): void
    {
        $seeded = $this->seededDatabase('corrupt-' . bin2hex(random_bytes(4)) . '.sqlite');
        $path   = $seeded['path'];

        $raw = $this->openRaw($path);
        $raw->exec($corruption);
        unset($raw);

        $database = SqliteRepository::createForFile($path, 'corrupt-session');

        try {
            if (str_contains($corruption, 'subscriptions SET retain_handling') || str_contains($corruption, 'subscriptions SET user_properties_json')) {
                $database->getSubscriptions();
            } elseif (str_contains($corruption, 'pending_incoming')) {
                $database->getPendingIncoming(9);
            } elseif (str_contains($corruption, 'sessions SET')) {
                $database->getSessionMetadata();
            } elseif (str_contains($corruption, 'pending_outgoing_subscriptions')) {
                $database->getPendingOutgoing(2);
            } elseif (str_contains($corruption, "kind = 'unsubscribe'")) {
                $database->getPendingOutgoing(3);
            } else {
                $database->getPendingOutgoing(1);
            }

            $this->fail('Expected a RepositoryException for corrupt row: ' . $corruption);
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('Corrupt SQLite repository', $exception->getMessage());
        }
    }

    public function testBusyTimeoutRaisesRepositoryLockedExceptionAndLeavesStateUntouched(): void
    {
        $path     = $this->sqlitePath($this->directory, 'busy.sqlite');
        $database = SqliteRepository::createForFile($path, 'busy-session', 80);

        $blocker = $this->openRaw($path);
        $blocker->exec('BEGIN IMMEDIATE');

        $started = microtime(true);

        try {
            $database->createPendingPublish('blocked/topic', 'payload', QualityOfService::AT_LEAST_ONCE, false);
            $this->fail('Expected a locked repository exception while another writer holds the lock.');
        } catch (RepositoryLockedException) {
            $elapsed = microtime(true) - $started;

            $this->assertGreaterThanOrEqual(0.05, $elapsed);
            $this->assertLessThan(3.0, $elapsed);
        }

        $blocker->exec('ROLLBACK');
        unset($blocker);

        // The failed allocation left no partial cursor or pending record behind.
        $this->assertSame(0, $database->countPendingOutgoing());
        $record = $database->createPendingPublish('unblocked/topic', 'payload', QualityOfService::AT_LEAST_ONCE, false);
        $this->assertSame(1, $record->messageId);
        $this->assertSame(1, $record->sequence);
    }

    public function testInjectedSqliteFailureRollsBackAtomicTransitions(): void
    {
        $path     = $this->sqlitePath($this->directory, 'atomic.sqlite');
        $database = SqliteRepository::createForFile($path, 'atomic-session');
        $database->upsertSubscription(new SubscriptionRecord('a/#', 1));
        $database->upsertSubscription(new SubscriptionRecord('b/#', 1));

        $subscribe   = $database->createPendingSubscribe([new SubscriptionRecord('c/#', 1)]);
        $unsubscribe = $database->createPendingUnsubscribe(['a/#', 'b/#']);
        $incoming    = new PendingIncomingPublish(4, new ReceivedMessage('a/b', 'in', QualityOfService::EXACTLY_ONCE, false, false, 4));
        $database->insertPendingIncoming($incoming);

        $raw = $this->openRaw($path);
        $raw->exec("CREATE TRIGGER fail_subscription_insert BEFORE INSERT ON subscriptions BEGIN SELECT RAISE(ABORT, 'injected subscription failure'); END");
        unset($raw);

        try {
            $database->completeSubscribe($subscribe->messageId, [new SubscriptionRecord('c/#', 1)]);
            $this->fail('Expected the injected subscription failure.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('injected subscription failure', $exception->getMessage());
        }

        // The pending SUBSCRIBE is still present and no new active subscription leaked.
        $this->assertNotNull($database->getPendingOutgoing($subscribe->messageId));
        $this->assertSame(['a/#', 'b/#'], array_map(static fn (SubscriptionRecord $r): string => $r->topicFilter, $database->getSubscriptions()));

        $raw = $this->openRaw($path);
        $raw->exec('DROP TRIGGER fail_subscription_insert');
        $raw->exec("CREATE TRIGGER fail_pending_delete BEFORE DELETE ON pending_outgoing BEGIN SELECT RAISE(ABORT, 'injected delete failure'); END");
        unset($raw);

        try {
            $database->discardSessionState(true);
            $this->fail('Expected the injected delete failure.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('injected delete failure', $exception->getMessage());
        }

        // The complete discard was rolled back: pending outgoing and incoming still exist.
        $this->assertSame(2, $database->countPendingOutgoing());
        $this->assertSame(1, $database->countPendingIncoming());

        $raw = $this->openRaw($path);
        $raw->exec('DROP TRIGGER fail_pending_delete');
        $raw->exec("CREATE TRIGGER fail_publish_insert BEFORE INSERT ON pending_outgoing WHEN NEW.topic_name = 'fail' BEGIN SELECT RAISE(ABORT, 'injected publish failure'); END");
        unset($raw);

        try {
            $database->createPendingPublish('fail', 'payload', QualityOfService::AT_LEAST_ONCE, false);
            $this->fail('Expected the injected publish failure.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('injected publish failure', $exception->getMessage());
        }

        $this->assertSame(2, $database->countPendingOutgoing());

        $raw = $this->openRaw($path);
        $raw->exec('DROP TRIGGER fail_publish_insert');
        unset($raw);

        // Failed allocation did not consume a packet identifier or sequence.
        $created = $database->createPendingPublish('ok', 'payload', QualityOfService::AT_LEAST_ONCE, false);
        $this->assertSame(3, $created->messageId);
        $this->assertSame($unsubscribe->sequence + 1, $created->sequence);
    }

    public function testInvalidValuesAreRejectedBeforeTheyCanCreatePoisonRows(): void
    {
        $database = SqliteRepository::createForFile(':memory:', 'validation-session');

        try {
            $database->createPendingPublish('bad/qos', 'payload', 99, false);
            $this->fail('Expected an invalid PUBLISH QoS to be rejected.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $database->createPendingSubscribe([new SubscriptionRecord('bad/#', 3)]);
            $this->fail('Expected an invalid SUBSCRIBE QoS to be rejected.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $database->upsertSubscription(new SubscriptionRecord('bad/#', 4));
            $this->fail('Expected an invalid active subscription QoS to be rejected.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $database->upsertSubscription(new SubscriptionRecord('valid/#', 1));
        $pendingSubscribe = $database->createPendingSubscribe([new SubscriptionRecord('valid/#', 1)]);

        try {
            $database->completeSubscribe($pendingSubscribe->messageId, [new SubscriptionRecord('valid/#', 5)]);
            $this->fail('Expected an invalid accepted subscription QoS to be rejected.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        // The failed completion rolled back and the pending SUBSCRIBE remains readable.
        $this->assertNotNull($database->getPendingOutgoing($pendingSubscribe->messageId));

        try {
            $database->insertPendingIncoming(new PendingIncomingPublish(
                4,
                new ReceivedMessage('valid/a', 'in', QualityOfService::EXACTLY_ONCE, false, false, 4),
                new \DateTimeImmutable(),
                [new SubscriptionRecord('valid/#', 8)]
            ));
            $this->fail('Expected an invalid incoming subscription snapshot QoS to be rejected.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(1, $database->countPendingOutgoing());
        $this->assertSame(0, $database->countPendingIncoming());
        $this->assertSame(['valid/#'], array_map(static fn (SubscriptionRecord $record): string => $record->topicFilter, $database->getSubscriptions()));

        $pending = $database->getPendingOutgoing($pendingSubscribe->messageId);
        $this->assertInstanceOf(PendingSubscribe::class, $pending);
        $this->assertCount(1, $pending->subscriptions);
    }

    public function testIncompleteOrPreexistingSchemaIsRejectedAtConstruction(): void
    {
        $path     = $this->sqlitePath($this->directory, 'incomplete.sqlite');
        $database = SqliteRepository::createForFile($path, 'incomplete-session');
        $database->createPendingPublish('a/b', 'payload', QualityOfService::AT_LEAST_ONCE, false);
        unset($database);

        $raw = $this->openRaw($path);
        $raw->exec('ALTER TABLE pending_outgoing RENAME COLUMN last_sent_at TO last_sent_at_renamed');
        unset($raw);

        try {
            $repository = SqliteRepository::createForFile($path, 'incomplete-session');
            $this->assertInstanceOf(SqliteRepository::class, $repository);
            $this->fail('Expected a missing required column to be rejected at construction.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('required column', $exception->getMessage());
        }

        $memory = $this->openRaw(':memory:');
        $memory->exec('CREATE TABLE sessions (session_id TEXT PRIMARY KEY)');

        try {
            $repository = new SqliteRepository($memory, 'preexisting-session');
            $this->assertInstanceOf(SqliteRepository::class, $repository);
            $this->fail('Expected pre-existing tables without a schema version to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('already contains tables', $exception->getMessage());
        }
    }

    public function testInvalidConfigurationIsRejected(): void
    {
        $connection = $this->openRaw(':memory:');

        try {
            $repository = new SqliteRepository($connection, '   ');
            $this->assertInstanceOf(SqliteRepository::class, $repository);
            $this->fail('Expected an invalid session namespace to be rejected.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $repository = new SqliteRepository($connection, 'session', -1);
            $this->assertInstanceOf(SqliteRepository::class, $repository);
            $this->fail('Expected a negative busy timeout to be rejected.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $repository = new SqliteRepository($connection, 'session', 100, 'SOMETIMES');
            $this->assertInstanceOf(SqliteRepository::class, $repository);
            $this->fail('Expected an unsupported synchronous mode to be rejected.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $repository = SqliteRepository::createForFile('', 'session');
            $this->assertInstanceOf(SqliteRepository::class, $repository);
            $this->fail('Expected an empty database path to be rejected.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }
}
