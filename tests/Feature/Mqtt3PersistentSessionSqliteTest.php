<?php

declare(strict_types=1);

namespace Tests\Feature;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\Persistence\PendingIncomingPublish;
use PhpMqtt\Client\Persistence\ProtocolFamily;
use PhpMqtt\Client\Persistence\SessionDescriptor;
use PhpMqtt\Client\Persistence\SubscriptionRecord;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\ReceivedMessage;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PhpMqtt\Client\Repositories\SqliteRepository;
use Tests\Helpers\SqliteTestHelpers;
use Tests\TestCase;

/**
 * Broker-backed MQTT 3 persistent-session tests using a file-backed SQLite repository (RFC §12.4 X4).
 *
 * @package Tests\Feature
 */
class Mqtt3PersistentSessionSqliteTest extends TestCase
{
    use SqliteTestHelpers;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('The pdo_sqlite extension is required for SQLite persistent-session tests.');
        }

        $this->directory = $this->createSqliteDirectory('php-mqtt-m3-sqlite-');
    }

    protected function tearDown(): void
    {
        $this->removeSqliteDirectories();

        parent::tearDown();
    }

    private function endpoint(): Endpoint
    {
        return Endpoint::createTcp($this->mqttBrokerHost, $this->mqttBrokerPort);
    }

    private function namespaceFor(string $clientId, Endpoint $endpoint): string
    {
        return $clientId . '@' . $endpoint->getScheme()->value . '://' . $endpoint->getHost() . ':' . $endpoint->getPort();
    }

    private function serverIdentity(Endpoint $endpoint): string
    {
        return $endpoint->getScheme()->value . '://' . $endpoint->getHost() . ':' . $endpoint->getPort();
    }

    /**
     * Polls the condition while ticking the given clients until it becomes true or the timeout elapses.
     *
     * @param callable(): bool $condition
     * @param callable(): void $tick
     */
    private function waitFor(callable $condition, callable $tick, float $timeout = 6.0): void
    {
        $deadline = microtime(true) + $timeout;

        while (microtime(true) < $deadline) {
            if ($condition()) {
                return;
            }

            $tick();
        }

        $this->assertTrue($condition(), 'The expected broker-driven condition was not reached in time.');
    }

    /**
     * Creates a clean-session receiver client subscribed to the given topic.
     *
     * @param callable(string, string): void $callback
     * @return array{0: Mqtt3Client, 1: MemoryRepository}
     */
    private function createReceiver(Endpoint $endpoint, string $topic, callable $callback, int $qos = 2): array
    {
        $repository = new MemoryRepository();
        $client     = new Mqtt3Client($endpoint, $this->uniqueClientId('sqlite-m3-receiver'), Mqtt3ProtocolVersion::MQTT_3_1_1, repository: $repository);

        $client->connect(null, true);
        $client->subscribe($topic, $callback, $qos);

        $this->waitFor(
            static fn (): bool => $repository->countSubscriptions() === 1 && $repository->countPendingOutgoing() === 0,
            static fn () => $client->loopOnce(0.0, true, 5000)
        );

        return [$client, $repository];
    }

    /**
     * Publishes a message with a clean-session client and waits until the QoS flow settled.
     */
    private function publishMessage(Endpoint $endpoint, string $topic, string $message, int $qos = QualityOfService::AT_LEAST_ONCE): void
    {
        $repository = new MemoryRepository();
        $client     = new Mqtt3Client($endpoint, $this->uniqueClientId('sqlite-m3-publisher'), Mqtt3ProtocolVersion::MQTT_3_1_1, repository: $repository);

        $client->connect(null, true);
        $client->publish($topic, $message, $qos);

        $this->waitFor(
            static fn (): bool => $repository->countPendingOutgoing() === 0,
            static fn () => $client->loopOnce(0.0, true, 5000)
        );

        $client->disconnect();
    }

    public function testSessionPresentOneResumesBrokerSubscriptionAndBindsCallbackWithoutSubscribePacket(): void
    {
        $endpoint = $this->endpoint();
        $clientId = $this->uniqueClientId('sqlite-m3-resume');
        $topic    = $this->uniqueTopic('resume');
        $path     = $this->sqlitePath($this->directory, 'resume.sqlite');
        $identity = $this->namespaceFor($clientId, $endpoint);

        $repositoryA = SqliteRepository::createForFile($path, $identity);
        $clientA     = new Mqtt3Client($endpoint, $clientId, Mqtt3ProtocolVersion::MQTT_3_1_1, repository: $repositoryA);

        $clientA->connect();
        $this->assertFalse($clientA->isSessionPresent());

        $clientA->subscribe($topic, static function (): void {
            // Intentionally empty callback for subscription/persistence assertions.
        }, 1);
        $this->waitFor(
            static fn (): bool => $repositoryA->countSubscriptions() === 1 && $repositoryA->countPendingOutgoing() === 0,
            static fn () => $clientA->loopOnce(0.0, true, 5000)
        );
        $clientA->disconnect();
        unset($clientA, $repositoryA);

        $repositoryB = SqliteRepository::createForFile($path, $identity);
        $clientB     = new Mqtt3Client($endpoint, $clientId, Mqtt3ProtocolVersion::MQTT_3_1_1, repository: $repositoryB);

        $clientB->connect();
        $this->assertTrue($clientB->isSessionPresent());
        $this->assertSame(1, $repositoryB->countSubscriptions());

        $delivered = [];
        $clientB->subscribe($topic, static function (string $receivedTopic, string $message) use (&$delivered): void {
            $delivered[] = [$receivedTopic, $message];
        }, 1);

        // The durable active subscription matches the requested filter: no SUBSCRIBE packet was created.
        $this->assertSame(0, $repositoryB->countPendingOutgoing());

        $this->publishMessage($endpoint, $topic, 'hello-resume', 1);

        $this->waitFor(
            function () use (&$delivered): bool {
                return $delivered !== [];
            },
            static fn () => $clientB->loopOnce(0.0, true, 10_000)
        );

        $this->assertSame([[$topic, 'hello-resume']], $delivered);

        $clientB->disconnect();
    }

    public function testSessionPresentOneReplaysPendingQos1AndQos2PublishesFromSqliteFileInOrder(): void
    {
        $endpoint = $this->endpoint();
        $clientId = $this->uniqueClientId('sqlite-m3-replay');
        $topic    = $this->uniqueTopic('replay');
        $path     = $this->sqlitePath($this->directory, 'replay.sqlite');
        $identity = $this->namespaceFor($clientId, $endpoint);

        // Establish a persistent broker session for the client id.
        $seedRepository = SqliteRepository::createForFile($path, $identity);
        $seed           = new Mqtt3Client($endpoint, $clientId, Mqtt3ProtocolVersion::MQTT_3_1_1, repository: $seedRepository);
        $seed->connect();
        $seed->disconnect();
        unset($seed, $seedRepository);

        // Seed pending outgoing flows directly in the SQLite file, as after an abrupt crash.
        $repository = SqliteRepository::createForFile($path, $identity);
        $repository->createPendingPublish($topic, 'first-qos1', QualityOfService::AT_LEAST_ONCE, false);
        $repository->createPendingPublish($topic, 'second-qos2', QualityOfService::EXACTLY_ONCE, false);
        unset($repository);

        $received = [];
        [$receiver] = $this->createReceiver($endpoint, $topic, static function (string $receivedTopic, string $message) use (&$received): void {
            $received[] = [$receivedTopic, $message];
        }, 2);

        $clientRepository = SqliteRepository::createForFile($path, $identity);
        $client           = new Mqtt3Client($endpoint, $clientId, Mqtt3ProtocolVersion::MQTT_3_1_1, repository: $clientRepository);

        $client->connect();
        $this->assertTrue($client->isSessionPresent());

        $this->waitFor(
            function () use ($clientRepository, &$received): bool {
                return $clientRepository->countPendingOutgoing() === 0 && count($received) >= 2;
            },
            static function () use ($client, $receiver): void {
                $client->loopOnce(0.0, true, 5000);
                $receiver->loopOnce(0.0, true, 5000);
            },
            8.0
        );

        $this->assertSame([[$topic, 'first-qos1'], [$topic, 'second-qos2']], $received);
        $this->assertSame(0, $clientRepository->countPendingOutgoing());

        $client->disconnect();
        $receiver->disconnect();
    }

    public function testSessionPresentOneReplaysTransmittedAwaitingAckPubRecAndPubCompStates(): void
    {
        $endpoint = $this->endpoint();
        $clientId = $this->uniqueClientId('sqlite-m3-transmitted');
        $topic    = $this->uniqueTopic('transmitted');
        $path     = $this->sqlitePath($this->directory, 'transmitted.sqlite');
        $identity = $this->namespaceFor($clientId, $endpoint);

        // Establish a persistent broker session for the client id.
        $seedRepository = SqliteRepository::createForFile($path, $identity);
        $seed           = new Mqtt3Client($endpoint, $clientId, Mqtt3ProtocolVersion::MQTT_3_1_1, repository: $seedRepository);
        $seed->connect();
        $seed->disconnect();
        unset($seed, $seedRepository);

        // Seed records in the transmitted states a crashed previous process would leave behind.
        $now        = new \DateTimeImmutable('2027-01-01T00:00:00.000000+00:00');
        $repository = SqliteRepository::createForFile($path, $identity);

        $awaitingAck = $repository->createPendingPublish($topic, 'awaiting-ack', QualityOfService::AT_LEAST_ONCE, false);
        $repository->recordOutgoingTransmission($awaitingAck->messageId, $now);

        $awaitingPubRec = $repository->createPendingPublish($topic, 'awaiting-pubrec', QualityOfService::EXACTLY_ONCE, false);
        $repository->recordOutgoingTransmission($awaitingPubRec->messageId, $now);

        $awaitingPubComp = $repository->createPendingPublish($topic, 'awaiting-pubcomp', QualityOfService::EXACTLY_ONCE, false);
        $repository->recordOutgoingTransmission($awaitingPubComp->messageId, $now);
        $repository->markOutgoingPublishReceived($awaitingPubComp->messageId, $now);

        unset($repository);

        $received = [];
        [$receiver] = $this->createReceiver($endpoint, $topic, static function (string $receivedTopic, string $message) use (&$received): void {
            $received[] = [$receivedTopic, $message];
        }, 2);

        $clientRepository = SqliteRepository::createForFile($path, $identity);
        $client           = new Mqtt3Client($endpoint, $clientId, Mqtt3ProtocolVersion::MQTT_3_1_1, repository: $clientRepository);

        $client->connect();
        $this->assertTrue($client->isSessionPresent());

        $this->waitFor(
            function () use ($clientRepository, &$received): bool {
                return $clientRepository->countPendingOutgoing() === 0 && count($received) >= 2;
            },
            static function () use ($client, $receiver): void {
                $client->loopOnce(0.0, true, 5000);
                $receiver->loopOnce(0.0, true, 5000);
            },
            8.0
        );

        $this->assertSame([[$topic, 'awaiting-ack'], [$topic, 'awaiting-pubrec']], $received);
        $this->assertSame(0, $clientRepository->countPendingOutgoing());

        $client->disconnect();
        $receiver->disconnect();
    }

    public function testSessionPresentZeroReplaysOutgoingClearsPendingIncomingAndResubscribesActiveSubscriptions(): void
    {
        $endpoint = $this->endpoint();
        $clientId = $this->uniqueClientId('sqlite-m3-zero');
        $topic    = $this->uniqueTopic('zero');
        $path     = $this->sqlitePath($this->directory, 'zero.sqlite');
        $identity = $this->namespaceFor($clientId, $endpoint);

        $repository = SqliteRepository::createForFile($path, $identity);
        $repository->initializeSession(new SessionDescriptor(
            ProtocolFamily::MQTT3,
            '3.1.1',
            $clientId,
            $this->serverIdentity($endpoint)
        ));
        $repository->upsertSubscription(new SubscriptionRecord($topic, 1));
        $repository->insertPendingIncoming(new PendingIncomingPublish(
            5,
            new ReceivedMessage($topic, 'stale', QualityOfService::EXACTLY_ONCE, false, false, 5)
        ));
        $repository->createPendingPublish($topic, 'replayed-zero', QualityOfService::AT_LEAST_ONCE, false);
        unset($repository);

        $received = [];
        [$receiver] = $this->createReceiver($endpoint, $topic, static function (string $receivedTopic, string $message) use (&$received): void {
            $received[] = [$receivedTopic, $message];
        }, 1);

        $clientRepository = SqliteRepository::createForFile($path, $identity);
        $client           = new Mqtt3Client($endpoint, $clientId, Mqtt3ProtocolVersion::MQTT_3_1_1, repository: $clientRepository);

        $client->connect();
        $this->assertFalse($client->isSessionPresent());

        $delivered = [];
        $client->subscribe($topic, static function (string $receivedTopic, string $message) use (&$delivered): void {
            $delivered[] = [$receivedTopic, $message];
        }, 1);

        $this->waitFor(
            function () use ($clientRepository, &$received, $topic): bool {
                return $clientRepository->countPendingOutgoing() === 0
                    && in_array([$topic, 'replayed-zero'], $received, true);
            },
            static function () use ($client, $receiver): void {
                $client->loopOnce(0.0, true, 5000);
                $receiver->loopOnce(0.0, true, 5000);
            },
            8.0
        );

        $this->assertSame(0, $clientRepository->countPendingIncoming());
        $this->assertSame(1, $clientRepository->countSubscriptions());
        $this->assertSame([[$topic, 'replayed-zero']], $received);

        // The active subscription was re-subscribed on the broker; new messages arrive through it.
        $this->publishMessage($endpoint, $topic, 'after-resubscribe', 1);

        $this->waitFor(
            function () use (&$delivered): bool {
                return $delivered !== [];
            },
            static fn () => $client->loopOnce(0.0, true, 10_000)
        );

        $this->assertSame([[$topic, 'after-resubscribe']], $delivered);

        $client->disconnect();
        $receiver->disconnect();
    }

    public function testCleanSessionResetsSqliteStateAndDoesNotResumeBrokerSession(): void
    {
        $endpoint = $this->endpoint();
        $clientId = $this->uniqueClientId('sqlite-m3-clean');
        $topic    = $this->uniqueTopic('clean');
        $path     = $this->sqlitePath($this->directory, 'clean.sqlite');
        $identity = $this->namespaceFor($clientId, $endpoint);

        $repositoryA = SqliteRepository::createForFile($path, $identity);
        $clientA     = new Mqtt3Client($endpoint, $clientId, Mqtt3ProtocolVersion::MQTT_3_1_1, repository: $repositoryA);
        $clientA->connect();
        $clientA->subscribe($topic, static function (): void {
            // Intentionally empty callback for subscription/persistence assertions.
        }, 1);
        $this->waitFor(
            static fn (): bool => $repositoryA->countSubscriptions() === 1 && $repositoryA->countPendingOutgoing() === 0,
            static fn () => $clientA->loopOnce(0.0, true, 5000)
        );
        $clientA->disconnect();
        unset($clientA, $repositoryA);

        $repositoryB = SqliteRepository::createForFile($path, $identity);
        $clientB     = new Mqtt3Client($endpoint, $clientId, Mqtt3ProtocolVersion::MQTT_3_1_1, repository: $repositoryB);

        $clientB->connect(new ConnectionSettings(), true);

        $this->assertFalse($clientB->isSessionPresent());
        $this->assertSame(0, $repositoryB->countSubscriptions());
        $this->assertSame(0, $repositoryB->countPendingOutgoing());
        $this->assertNotNull($repositoryB->getSessionMetadata());

        $delivered = [];
        $clientB->subscribe($topic, static function (string $receivedTopic, string $message) use (&$delivered): void {
            $delivered[] = [$receivedTopic, $message];
        }, 1);

        $this->waitFor(
            static fn (): bool => $repositoryB->countSubscriptions() === 1 && $repositoryB->countPendingOutgoing() === 0,
            static fn () => $clientB->loopOnce(0.0, true, 5000)
        );

        $clientB->disconnect();

        // A clean session discards its durable state when it ends.
        $this->assertNull($repositoryB->getSessionMetadata());
        $this->assertSame(0, $repositoryB->countSubscriptions());
        $this->assertSame([], $delivered);
    }
}
