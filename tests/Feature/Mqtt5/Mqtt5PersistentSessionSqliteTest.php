<?php

declare(strict_types=1);

namespace Tests\Feature\Mqtt5;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\DisconnectOptions;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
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
 * Broker-backed MQTT 5 persistent-session tests using a file-backed SQLite repository (RFC §12.4 X5).
 *
 * @package Tests\Feature\Mqtt5
 */
class Mqtt5PersistentSessionSqliteTest extends TestCase
{
    use SqliteTestHelpers;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('The pdo_sqlite extension is required for SQLite persistent-session tests.');
        }

        $this->directory = $this->createSqliteDirectory('php-mqtt-m5-sqlite-');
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

    private function settings(bool $cleanStart, int $sessionExpiryInterval = 120): ConnectionSettings
    {
        return (new ConnectionSettings())->setMqtt5Options(
            new Mqtt5ConnectionOptions(cleanStart: $cleanStart, sessionExpiryInterval: $sessionExpiryInterval)
        );
    }

    /**
     * Polls the condition while ticking until it becomes true or the timeout elapses.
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
     * Creates a clean-start MQTT 5 receiver client subscribed to the given topic.
     *
     * @param callable(string, string): void $callback
     * @return array{0: Mqtt5Client, 1: MemoryRepository}
     */
    private function createReceiver(Endpoint $endpoint, string $topic, callable $callback, int $qos = 2): array
    {
        $repository = new MemoryRepository();
        $client     = new Mqtt5Client($endpoint, $this->uniqueClientId('sqlite-m5-receiver'), repository: $repository);

        $client->connect($this->settings(true));
        $client->subscribe($topic, $callback, $qos);

        $this->waitFor(
            static fn (): bool => $repository->countSubscriptions() === 1 && $repository->countPendingOutgoing() === 0,
            static fn () => $client->loopOnce(0.0, true, 5000)
        );

        return [$client, $repository];
    }

    /**
     * Publishes a message with a clean-start client and waits until the acknowledgement settled.
     */
    private function publishMessage(Endpoint $endpoint, string $topic, string $message, int $qos = QualityOfService::AT_LEAST_ONCE): void
    {
        $client = new Mqtt5Client($endpoint, $this->uniqueClientId('sqlite-m5-publisher'));
        $client->connect($this->settings(true));

        $handle = $client->publishWithOptions($topic, $message, $qos);
        $this->assertNotNull($handle);

        $this->waitFor(
            static fn (): bool => $handle->isSettled(),
            static fn () => $client->loopOnce(0.0, true, 5000)
        );

        $client->disconnect();
    }

    public function testSessionPresentOneResumesBrokerSubscriptionAndBindsCallbackWithoutSubscribePacket(): void
    {
        $endpoint = $this->endpoint();
        $clientId = $this->uniqueClientId('sqlite-m5-resume');
        $topic    = $this->uniqueTopic('resume');
        $path     = $this->sqlitePath($this->directory, 'resume.sqlite');
        $identity = $this->namespaceFor($clientId, $endpoint);

        $repositoryA = SqliteRepository::createForFile($path, $identity);
        $clientA     = new Mqtt5Client($endpoint, $clientId, repository: $repositoryA);

        $clientA->connect($this->settings(true));
        $this->assertFalse($clientA->getConnectionInfo()?->sessionPresent);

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
        $clientB     = new Mqtt5Client($endpoint, $clientId, repository: $repositoryB);

        $clientB->connect($this->settings(false));
        $this->assertTrue($clientB->getConnectionInfo()?->sessionPresent);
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
        $clientId = $this->uniqueClientId('sqlite-m5-replay');
        $topic    = $this->uniqueTopic('replay');
        $path     = $this->sqlitePath($this->directory, 'replay.sqlite');
        $identity = $this->namespaceFor($clientId, $endpoint);

        // Establish a persistent broker session for the client id.
        $seedRepository = SqliteRepository::createForFile($path, $identity);
        $seed           = new Mqtt5Client($endpoint, $clientId, repository: $seedRepository);
        $seed->connect($this->settings(true));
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
        $client           = new Mqtt5Client($endpoint, $clientId, repository: $clientRepository);

        $client->connect($this->settings(false));
        $this->assertTrue($client->getConnectionInfo()?->sessionPresent);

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
        $clientId = $this->uniqueClientId('sqlite-m5-transmitted');
        $topic    = $this->uniqueTopic('transmitted');
        $path     = $this->sqlitePath($this->directory, 'transmitted.sqlite');
        $identity = $this->namespaceFor($clientId, $endpoint);

        // Establish a persistent broker session for the client id.
        $seedRepository = SqliteRepository::createForFile($path, $identity);
        $seed           = new Mqtt5Client($endpoint, $clientId, repository: $seedRepository);
        $seed->connect($this->settings(true));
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
        $client           = new Mqtt5Client($endpoint, $clientId, repository: $clientRepository);

        $client->connect($this->settings(false));
        $this->assertTrue($client->getConnectionInfo()?->sessionPresent);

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

    public function testSessionPresentZeroDiscardsWireStateRetainsSubscriptionsAndResubscribes(): void
    {
        $endpoint = $this->endpoint();
        $clientId = $this->uniqueClientId('sqlite-m5-zero');
        $topic    = $this->uniqueTopic('zero');
        $path     = $this->sqlitePath($this->directory, 'zero.sqlite');
        $identity = $this->namespaceFor($clientId, $endpoint);

        $repository = SqliteRepository::createForFile($path, $identity);
        $repository->initializeSession(new SessionDescriptor(
            ProtocolFamily::MQTT5,
            '5.0',
            $clientId,
            $this->serverIdentity($endpoint)
        ));
        $repository->upsertSubscription(new SubscriptionRecord($topic, 1));
        $repository->insertPendingIncoming(new PendingIncomingPublish(
            5,
            new ReceivedMessage($topic, 'stale', QualityOfService::EXACTLY_ONCE, false, false, 5)
        ));
        $repository->createPendingPublish($topic, 'discarded-zero', QualityOfService::AT_LEAST_ONCE, false);
        unset($repository);

        $clientRepository = SqliteRepository::createForFile($path, $identity);
        $client           = new Mqtt5Client($endpoint, $clientId, repository: $clientRepository);

        $client->connect($this->settings(false));
        $this->assertFalse($client->getConnectionInfo()?->sessionPresent);

        $delivered = [];
        $client->subscribe($topic, static function (string $receivedTopic, string $message) use (&$delivered): void {
            $delivered[] = [$receivedTopic, $message];
        }, 1);

        $this->waitFor(
            static fn (): bool => $clientRepository->countPendingOutgoing() === 0,
            static fn () => $client->loopOnce(0.0, true, 5000)
        );

        $this->assertSame(0, $clientRepository->countPendingOutgoing());
        $this->assertSame(0, $clientRepository->countPendingIncoming());
        $this->assertSame(1, $clientRepository->countSubscriptions());

        // The retained local subscription was re-subscribed on the broker.
        $this->publishMessage($endpoint, $topic, 'after-zero', 1);

        $this->waitFor(
            function () use (&$delivered): bool {
                return $delivered !== [];
            },
            static fn () => $client->loopOnce(0.0, true, 10_000)
        );

        $this->assertSame([[$topic, 'after-zero']], $delivered);

        $client->disconnect();
    }

    public function testCleanStartResetsSqliteStateAndStartsANewBrokerSession(): void
    {
        $endpoint = $this->endpoint();
        $clientId = $this->uniqueClientId('sqlite-m5-clean');
        $topic    = $this->uniqueTopic('clean');
        $path     = $this->sqlitePath($this->directory, 'clean.sqlite');
        $identity = $this->namespaceFor($clientId, $endpoint);

        $repositoryA = SqliteRepository::createForFile($path, $identity);
        $clientA     = new Mqtt5Client($endpoint, $clientId, repository: $repositoryA);
        $clientA->connect($this->settings(true));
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
        $clientB     = new Mqtt5Client($endpoint, $clientId, repository: $repositoryB);

        $clientB->connect($this->settings(true));

        $this->assertFalse($clientB->getConnectionInfo()?->sessionPresent);
        $this->assertSame(0, $repositoryB->countSubscriptions());
        $this->assertSame(0, $repositoryB->countPendingOutgoing());
        $this->assertNotNull($repositoryB->getSessionMetadata());

        $clientB->disconnect();
    }

    public function testDisconnectWithZeroSessionExpiryDiscardsWireStateAndRestartResubscribesRetainedSubscriptions(): void
    {
        $endpoint = $this->endpoint();
        $clientId = $this->uniqueClientId('sqlite-m5-expiry');
        $topic    = $this->uniqueTopic('expiry');
        $path     = $this->sqlitePath($this->directory, 'expiry.sqlite');
        $identity = $this->namespaceFor($clientId, $endpoint);

        $repositoryA = SqliteRepository::createForFile($path, $identity);
        $clientA     = new Mqtt5Client($endpoint, $clientId, repository: $repositoryA);
        $clientA->connect($this->settings(true, 120));
        $clientA->subscribe($topic, static function (): void {
            // Intentionally empty callback for subscription/persistence assertions.
        }, 1);
        $this->waitFor(
            static fn (): bool => $repositoryA->countSubscriptions() === 1 && $repositoryA->countPendingOutgoing() === 0,
            static fn () => $clientA->loopOnce(0.0, true, 5000)
        );

        // A pending outgoing record exists when the session is ended through DISCONNECT expiry 0.
        $repositoryA->createPendingPublish($topic, 'discard-on-disconnect', QualityOfService::AT_LEAST_ONCE, false);

        $clientA->disconnectWithOptions(new DisconnectOptions(sessionExpiryInterval: 0));

        $this->assertSame(0, $repositoryA->countPendingOutgoing());
        $this->assertSame(1, $repositoryA->countSubscriptions());
        $this->assertSame(0, $repositoryA->getSessionMetadata()?->sessionExpiryInterval);
        unset($clientA, $repositoryA);

        $repositoryB = SqliteRepository::createForFile($path, $identity);
        $clientB     = new Mqtt5Client($endpoint, $clientId, repository: $repositoryB);

        // The ended local session forces a clean start while keeping local subscriptions for re-subscription.
        $clientB->connect($this->settings(false, 120));
        $this->assertFalse($clientB->getConnectionInfo()?->sessionPresent);

        $delivered = [];
        $clientB->subscribe($topic, static function (string $receivedTopic, string $message) use (&$delivered): void {
            $delivered[] = [$receivedTopic, $message];
        }, 1);

        $this->waitFor(
            static fn (): bool => $repositoryB->countPendingOutgoing() === 0,
            static fn () => $clientB->loopOnce(0.0, true, 5000)
        );

        $this->assertSame(0, $repositoryB->countPendingOutgoing());
        $this->assertSame(1, $repositoryB->countSubscriptions());

        $this->publishMessage($endpoint, $topic, 'after-expiry', 1);

        $this->waitFor(
            function () use (&$delivered): bool {
                return $delivered !== [];
            },
            static fn () => $clientB->loopOnce(0.0, true, 10_000)
        );

        $this->assertSame([[$topic, 'after-expiry']], $delivered);

        $clientB->disconnect();
    }
}
