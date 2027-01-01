<?php

declare(strict_types=1);

namespace Tests\Unit\Repositories;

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
use PhpMqtt\Client\Persistence\SessionMetadata;
use PhpMqtt\Client\Persistence\SubscriptionRecord;
use PhpMqtt\Client\Persistence\UtcTime;
use PhpMqtt\Client\PayloadFormatIndicator;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\PublishProperties;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\ReceivedMessage;
use PhpMqtt\Client\Repositories\RedisRepository;
use PhpMqtt\Client\RetainHandling;
use PhpMqtt\Client\UserProperty;
use PHPUnit\Framework\TestCase;
use Tests\Helpers\ConflictingRedis;
use Tests\Helpers\FailingRedis;
use Tests\Helpers\RedisTestHelpers;

/**
 * Redis repository tests covering schema versioning, restart persistence, per-collection layout,
 * corruption detection, contention, failure injection and session namespace isolation.
 *
 * @package Tests\Unit\Repositories
 */
class RedisRepositoryPersistenceTest extends TestCase
{
    use RedisTestHelpers;

    private string $keyPrefix;

    protected function setUp(): void
    {
        parent::setUp();

        $this->requireRedis();

        $this->keyPrefix = $this->uniqueRedisPrefix();
    }

    protected function tearDown(): void
    {
        $this->clearRedisPrefix($this->keyPrefix);

        parent::tearDown();
    }

    private function descriptor(string $clientId = 'redis-contract-client', string $server = 'tcp://localhost:1883'): SessionDescriptor
    {
        return new SessionDescriptor(ProtocolFamily::MQTT5, '5.0', $clientId, $server);
    }

    private function utc(float|int $timestamp): \DateTimeImmutable
    {
        return UtcTime::fromUnixTimestamp($timestamp)->toDateTimeImmutable();
    }

    private function createRepository(string $sessionId = 'persistence-session', ?object $connection = null): RedisRepository
    {
        return RedisRepository::create(
            connection: $connection ?? $this->createRedisConnection(),
            sessionId: $sessionId,
            keyPrefix: $this->keyPrefix
        );
    }

    /**
     * Finds the physical Redis keys belonging to one session inside this test's prefix.
     *
     * @return array<string, string>
     */
    private function sessionKeys(?object $connection = null): array
    {
        $connection = $connection ?? $this->createRedisConnection();
        $keys       = [];
        $schemaKey  = $this->keyPrefix . 'schema';

        if ($connection->exists($schemaKey) > 0) {
            $keys['schema'] = $schemaKey;
        }

        $iterator = null;
        $pattern  = str_replace(['\\', '*', '?', '[', ']'], ['\\\\', '\\*', '\\?', '\\[', '\\]'], $this->keyPrefix . '{') . '*';

        do {
            $found = $connection->scan($iterator, $pattern, 1000);

            if (!is_array($found)) {
                continue;
            }

            foreach ($found as $key) {
                $key    = (string) $key;
                $suffix = substr($key, strlen($this->keyPrefix));

                if (preg_match('/^\{[0-9a-f]{64}\}:(meta|state|outgoing|incoming|subscriptions|sequences)$/', $suffix, $matches) === 1) {
                    $keys[$matches[1]] = $key;
                }
            }
        } while (is_int($iterator) && $iterator > 0);

        return $keys;
    }

    /**
     * Creates a seeded repository and returns its session keys for corruption tests.
     *
     * @return array{repository: RedisRepository, connection: \Redis, keys: array<string, string>}
     */
    private function seededRepository(): array
    {
        $connection = $this->createRedisConnection();
        $repository = $this->createRepository('corrupt-session', $connection);

        $repository->initializeSession($this->descriptor());
        $repository->saveSessionMetadata(
            $repository->getSessionMetadata()->withSessionExpiry(60, $this->utc(500.25))
        );

        $repository->createPendingPublish('events/q1', 'payload', QualityOfService::AT_LEAST_ONCE, false);
        $repository->createPendingSubscribe([
            new SubscriptionRecord('sensor/#', 1),
            new SubscriptionRecord('sensor/+/temp', 2, 5, [new UserProperty('region', 'eu')], true, true, RetainHandling::SEND_IF_NEW),
        ]);
        $repository->createPendingUnsubscribe(['old/#'], [new UserProperty('reason', 'cleanup')]);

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

        $repository->insertPendingIncoming(new PendingIncomingPublish(
            messageId: 9,
            message: new ReceivedMessage('sensor/a/temp', "\x00\xffpayload", QualityOfService::EXACTLY_ONCE, false, true, 9, $properties),
            expiresAt: $this->utc(600.000009),
            matchingSubscriptions: [new SubscriptionRecord('sensor/#', 2), new SubscriptionRecord('sensor/+/temp', 2)],
            receivedAt: $this->utc(599.000001)
        ));

        $repository->upsertSubscription(new SubscriptionRecord('active/#', 1, null, [new UserProperty('owner', 'test')]));

        return [
            'repository' => $repository,
            'connection' => $connection,
            'keys'       => $this->sessionKeys($connection),
        ];
    }

    public function testFreshRepositoryCreatesSchemaVersionOne(): void
    {
        $repository = $this->createRepository('fresh-session');
        $connection = $this->createRedisConnection();

        $this->assertSame('fresh-session', $repository->getSessionId());
        $this->assertSame($this->keyPrefix, $repository->getKeyPrefix());

        $raw = $connection->get($this->keyPrefix . 'schema');
        $this->assertIsString($raw);

        $schema = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $schema['version']);
        $this->assertStringContainsString('RedisRepository', $schema['created_with']);
        $this->assertNull($repository->getSessionMetadata());
        $this->assertSame(0, $repository->countPendingOutgoing());
    }

    public function testNewerSchemaVersionIsRejectedWithoutModifyingData(): void
    {
        $repository = $this->createRepository('schema-session');
        $repository->createPendingPublish('keep/me', 'payload', QualityOfService::AT_LEAST_ONCE, false);

        $connection = $this->createRedisConnection();
        $schemaKey  = $this->keyPrefix . 'schema';
        $connection->set($schemaKey, json_encode(['version' => 99, 'created_with' => 'future'], JSON_THROW_ON_ERROR));

        try {
            $this->createRepository('schema-session');
            $this->fail('Expected a schema mismatch exception.');
        } catch (RepositorySchemaMismatchException $exception) {
            $this->assertStringContainsString('99', $exception->getMessage());
        }

        $this->assertStringContainsString('99', (string) $connection->get($schemaKey));

        $keys = $this->sessionKeys($connection);
        $this->assertTrue($connection->hExists($keys['outgoing'], '1'));

        $connection->set($schemaKey, json_encode(['version' => 1, 'created_with' => 'php-mqtt/client RedisRepository'], JSON_THROW_ON_ERROR));
        $this->assertSame(1, $this->createRepository('schema-session')->countPendingOutgoing());
    }

    public function testOlderOrMissingSchemaVersionIsMigratedForward(): void
    {
        $connection = $this->createRedisConnection();
        $schemaKey  = $this->keyPrefix . 'schema';

        $connection->set($schemaKey, json_encode(['version' => 0], JSON_THROW_ON_ERROR));

        $repository = $this->createRepository('migrated-session');
        $repository->createPendingPublish('after/migration', 'payload', QualityOfService::AT_LEAST_ONCE, false);

        $schema = json_decode((string) $connection->get($schemaKey), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $schema['version']);

        $corruptPrefix = $this->uniqueRedisPrefix();
        $connection->set($corruptPrefix . 'schema', 'not-json');

        try {
            RedisRepository::create(
                connection: $connection,
                sessionId: 'corrupt-schema',
                keyPrefix: $corruptPrefix
            );
            $this->fail('Expected malformed schema metadata to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('schema metadata', $exception->getMessage());
        } finally {
            $this->clearRedisPrefix($corruptPrefix);
        }
    }

    public function testNewerSchemaVersionWithAdditiveFieldsReportsSchemaMismatch(): void
    {
        $connection = $this->createRedisConnection();
        $schemaKey  = $this->keyPrefix . 'schema';

        $connection->set(
            $schemaKey,
            json_encode(['version' => 99, 'created_with' => 'future', 'extra_field' => true], JSON_THROW_ON_ERROR)
        );

        try {
            $this->createRepository('newer-additive-schema');
            $this->fail('Expected a schema mismatch exception for a newer additive schema.');
        } catch (RepositorySchemaMismatchException $exception) {
            $this->assertStringContainsString('99', $exception->getMessage());
        }
    }

    public function testMissingSchemaMetadataWithExistingSessionDataIsRejected(): void
    {
        $repository = $this->createRepository('missing-schema-session');
        $repository->createPendingPublish('keep/me', 'payload', QualityOfService::AT_LEAST_ONCE, false);

        $connection = $this->createRedisConnection();
        $connection->del($this->keyPrefix . 'schema');

        try {
            $this->createRepository('missing-schema-session');
            $this->fail('Expected missing schema metadata alongside session data to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('schema metadata is missing', $exception->getMessage());
        }

        $keys = $this->sessionKeys($connection);
        $this->assertTrue($connection->hExists($keys['outgoing'], '1'));
    }

    public function testInvalidSchemaMetadataValuesAreRejected(): void
    {
        $connection = $this->createRedisConnection();
        $schemaKey  = $this->keyPrefix . 'schema';

        $connection->set($schemaKey, json_encode(['version' => '-1', 'created_with' => 'x'], JSON_THROW_ON_ERROR));

        try {
            $this->createRepository('invalid-schema');
            $this->fail('Expected malformed schema version to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('schema metadata', $exception->getMessage());
        }

        $connection->set($schemaKey, json_encode(['version' => 1, 'created_with' => ''], JSON_THROW_ON_ERROR));

        try {
            $this->createRepository('invalid-schema');
            $this->fail('Expected empty created_with to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('created_with', $exception->getMessage());
        }

        $connection->del($schemaKey);
        $connection->hSet($schemaKey, 'version', '1');

        try {
            $this->createRepository('invalid-schema');
            $this->fail('Expected wrong Redis key type for schema metadata to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('Corrupt Redis repository data', $exception->getMessage());
        }
    }

    public function testReopenRestoresAllDurableStateBinaryPayloadsAndCursor(): void
    {
        $first = $this->createRepository('restart-session');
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

        $accepted = $first->createPendingSubscribe([new SubscriptionRecord('c/#', 1)]);
        $first->completeSubscribe($accepted->messageId, [new SubscriptionRecord('c/#', 1)]);

        $expectedOutgoing = $first->getPendingOutgoingMessages();
        $expectedIncoming = $first->getPendingIncoming(17);
        $expectedSubs     = $first->getSubscriptions();
        $expectedMetadata = $first->getSessionMetadata();
        $expectedSourceC  = $first->getSubscriptionSourceSequence('c/#');

        unset($first);

        $second = $this->createRepository('restart-session');

        $this->assertEquals($expectedMetadata, $second->getSessionMetadata());
        $this->assertEquals($expectedOutgoing, $second->getPendingOutgoingMessages());
        $this->assertEquals($expectedIncoming, $second->getPendingIncoming(17));
        $this->assertEquals($expectedSubs, $second->getSubscriptions());
        $this->assertSame($expectedSourceC, $second->getSubscriptionSourceSequence('c/#'));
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

        $nextPublish = $second->createPendingPublish('after/restart', 'x', QualityOfService::AT_LEAST_ONCE, false);
        $this->assertSame(6, $nextPublish->messageId);
        $this->assertGreaterThan(max(array_map(static fn ($record): int => $record->sequence, $expectedOutgoing)) + 2, $nextPublish->sequence);
        $this->assertSame($nextPublish->sequence + 1, $second->createPendingPublish('after/restart-2', 'y', QualityOfService::AT_LEAST_ONCE, false)->sequence);
    }

    public function testSessionNamespacesAndKeyPrefixesIsolateStateOnOneRedisDatabase(): void
    {
        $repositoryA = $this->createRepository('client-a@tcp://broker-a:1883');
        $repositoryB = $this->createRepository('client-b@tcp://broker-b:1883');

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

        $repositoryA->reset();
        $this->assertNull($repositoryA->getSessionMetadata());
        $this->assertSame(0, $repositoryA->countPendingOutgoing());
        $this->assertSame(0, $repositoryA->countSubscriptions());
        $this->assertEquals($this->descriptor('client-b', 'tcp://broker-b:1883'), $repositoryB->getSessionMetadata()?->descriptor);
        $this->assertSame(1, $repositoryB->countPendingOutgoing());
        $this->assertSame(1, $repositoryB->countSubscriptions());

        $repositoryASecond = $this->createRepository('client-a@tcp://broker-a:1883');
        $repositoryASecond->initializeSession($this->descriptor('client-a', 'tcp://broker-a:1883'));
        $created = $repositoryASecond->createPendingPublish('a/two', '3', QualityOfService::AT_MOST_ONCE, false);
        $this->assertSame(1, $created->messageId);

        // The same session namespace under another key prefix is an independent repository.
        $otherPrefix     = $this->keyPrefix . 'other:';
        $repositoryOther = RedisRepository::create(
            connection: $this->createRedisConnection(),
            sessionId: 'client-a@tcp://broker-a:1883',
            keyPrefix: $otherPrefix
        );
        try {
            $this->assertSame(1, $repositoryOther->createPendingPublish('a/other', '4', QualityOfService::AT_LEAST_ONCE, false)->messageId);
            $this->assertSame(1, $repositoryOther->countPendingOutgoing());
            $this->assertSame(1, $repositoryASecond->countPendingOutgoing());
            $this->assertNull($repositoryASecond->getSessionMetadata()?->sessionExpiresAt);
        } finally {
            $this->clearRedisPrefix($otherPrefix);
        }
    }

    /**
     * @return array<string, array{0: callable(\Redis, array<string, string>): void, 1: callable(RedisRepository): mixed}>
     */
    public function corruptRowProvider(): array
    {
        return array_merge($this->corruptOutgoingRecordProvider(), $this->corruptSubscriptionAndStateProvider());
    }

    /**
     * @return array<string, array{0: callable(\Redis, array<string, string>): void, 1: callable(RedisRepository): mixed}>
     */
    private function corruptOutgoingRecordProvider(): array
    {
        return [
            'invalid pending kind' => [
                static function (\Redis $redis, array $keys): void {
                    $json         = json_decode((string) $redis->hGet($keys['outgoing'], '1'), true, 512, JSON_THROW_ON_ERROR);
                    $json['kind'] = 'bogus';
                    $redis->hSet($keys['outgoing'], '1', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingOutgoing(1),
            ],
            'invalid pending state' => [
                static function (\Redis $redis, array $keys): void {
                    $json          = json_decode((string) $redis->hGet($keys['outgoing'], '3'), true, 512, JSON_THROW_ON_ERROR);
                    $json['state'] = 'bogus';
                    $redis->hSet($keys['outgoing'], '3', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingOutgoing(3),
            ],
            'qos 1 publish in pubcomp state' => [
                static function (\Redis $redis, array $keys): void {
                    $json          = json_decode((string) $redis->hGet($keys['outgoing'], '1'), true, 512, JSON_THROW_ON_ERROR);
                    $json['state'] = 'awaiting_pubcomp';
                    $redis->hSet($keys['outgoing'], '1', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingOutgoing(1),
            ],
            'invalid publish payload base64' => [
                static function (\Redis $redis, array $keys): void {
                    $json            = json_decode((string) $redis->hGet($keys['outgoing'], '1'), true, 512, JSON_THROW_ON_ERROR);
                    $json['payload'] = '!!!not-base64!!!';
                    $redis->hSet($keys['outgoing'], '1', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingOutgoing(1),
            ],
            'missing publish option field' => [
                static function (\Redis $redis, array $keys): void {
                    $json                   = json_decode((string) $redis->hGet($keys['outgoing'], '1'), true, 512, JSON_THROW_ON_ERROR);
                    $json['publishOptions'] = ['topicAlias' => 1];
                    $redis->hSet($keys['outgoing'], '1', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingOutgoing(1),
            ],
            'unexpected field on pending record' => [
                static function (\Redis $redis, array $keys): void {
                    $json               = json_decode((string) $redis->hGet($keys['outgoing'], '1'), true, 512, JSON_THROW_ON_ERROR);
                    $json['unexpected'] = true;
                    $redis->hSet($keys['outgoing'], '1', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingOutgoing(1),
            ],
            'corrupt pending outgoing sequence above safe integer' => [
                static function (\Redis $redis, array $keys): void {
                    $json             = json_decode((string) $redis->hGet($keys['outgoing'], '1'), true, 512, JSON_THROW_ON_ERROR);
                    $json['sequence'] = 9007199254740992;
                    $redis->hSet($keys['outgoing'], '1', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingOutgoing(1),
            ],
            'duplicate pending outgoing sequences' => [
                static function (\Redis $redis, array $keys): void {
                    $json             = json_decode((string) $redis->hGet($keys['outgoing'], '3'), true, 512, JSON_THROW_ON_ERROR);
                    $json['sequence'] = 1;
                    $redis->hSet($keys['outgoing'], '3', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingOutgoingMessages(),
            ],
            'non numeric pending hash field' => [
                static function (\Redis $redis, array $keys): void {
                    $redis->hSet($keys['outgoing'], 'not-a-packet-id', '{}');
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingOutgoingMessages(),
            ],
            'pending outgoing wrong key type' => [
                static function (\Redis $redis, array $keys): void {
                    $redis->del($keys['outgoing']);
                    $redis->set($keys['outgoing'], 'not-a-hash');
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingOutgoing(1),
            ],
        ];
    }

    /**
     * @return array<string, array{0: callable(\Redis, array<string, string>): void, 1: callable(RedisRepository): mixed}>
     */
    private function corruptSubscriptionAndStateProvider(): array
    {
        return [
            'invalid active subscription retain handling' => [
                static function (\Redis $redis, array $keys): void {
                    $field                  = 'active/#';
                    $json                   = json_decode((string) $redis->hGet($keys['subscriptions'], $field), true, 512, JSON_THROW_ON_ERROR);
                    $json['retainHandling'] = 99;
                    $redis->hSet($keys['subscriptions'], $field, json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getSubscriptions(),
            ],
            'malformed active subscription JSON' => [
                static function (\Redis $redis, array $keys): void {
                    $redis->hSet($keys['subscriptions'], 'active/#', '{broken');
                },
                static fn (RedisRepository $repository): mixed => $repository->getSubscriptions(),
            ],
            'corrupt active subscription sequence above safe integer' => [
                static function (\Redis $redis, array $keys): void {
                    $field            = 'active/#';
                    $json             = json_decode((string) $redis->hGet($keys['subscriptions'], $field), true, 512, JSON_THROW_ON_ERROR);
                    $json['sequence'] = 9007199254740992;
                    $redis->hSet($keys['subscriptions'], $field, json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getSubscriptions(),
            ],
            'subscriptions wrong key type' => [
                static function (\Redis $redis, array $keys): void {
                    $redis->del($keys['subscriptions']);
                    $redis->set($keys['subscriptions'], 'not-a-hash');
                },
                static fn (RedisRepository $repository): mixed => $repository->getSubscriptions(),
            ],
            'invalid incoming subscription identifiers' => [
                static function (\Redis $redis, array $keys): void {
                    $json                                                     = json_decode((string) $redis->hGet($keys['incoming'], '9'), true, 512, JSON_THROW_ON_ERROR);
                    $json['message']['properties']['subscriptionIdentifiers'] = ['a' => 1];
                    $redis->hSet($keys['incoming'], '9', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingIncoming(9),
            ],
            'invalid incoming payload format indicator' => [
                static function (\Redis $redis, array $keys): void {
                    $json                                                    = json_decode((string) $redis->hGet($keys['incoming'], '9'), true, 512, JSON_THROW_ON_ERROR);
                    $json['message']['properties']['payloadFormatIndicator'] = 7;
                    $redis->hSet($keys['incoming'], '9', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingIncoming(9),
            ],
            'invalid incoming payload base64' => [
                static function (\Redis $redis, array $keys): void {
                    $json                       = json_decode((string) $redis->hGet($keys['incoming'], '9'), true, 512, JSON_THROW_ON_ERROR);
                    $json['message']['payload'] = '!!!';
                    $redis->hSet($keys['incoming'], '9', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingIncoming(9),
            ],
            'invalid incoming quality of service' => [
                static function (\Redis $redis, array $keys): void {
                    $json                                = json_decode((string) $redis->hGet($keys['incoming'], '9'), true, 512, JSON_THROW_ON_ERROR);
                    $json['message']['qualityOfService'] = 5;
                    $redis->hSet($keys['incoming'], '9', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingIncoming(9),
            ],
            'invalid session protocol family' => [
                static function (\Redis $redis, array $keys): void {
                    $json                   = json_decode((string) $redis->get($keys['meta']), true, 512, JSON_THROW_ON_ERROR);
                    $json['protocolFamily'] = 'bogus';
                    $redis->set($keys['meta'], json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getSessionMetadata(),
            ],
            'empty session metadata field' => [
                static function (\Redis $redis, array $keys): void {
                    $redis->set($keys['meta'], '');
                },
                static fn (RedisRepository $repository): mixed => $repository->getSessionMetadata(),
            ],
            'invalid pending packet id cursor' => [
                static function (\Redis $redis, array $keys): void {
                    $redis->hSet($keys['state'], 'packet_id_cursor', 'not-an-integer');
                },
                static fn (RedisRepository $repository): mixed => $repository->upsertSubscription(new SubscriptionRecord('x/#', 1)),
            ],
            'state wrong key type' => [
                static function (\Redis $redis, array $keys): void {
                    $redis->del($keys['state']);
                    $redis->set($keys['state'], 'not-a-hash');
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingOutgoingMessages(),
            ],
        ];
    }

    /**
     * @dataProvider corruptRowProvider
     * @param callable(\Redis, array<string, string>): void $mutate
     * @param callable(RedisRepository): mixed $read
     */
    public function testCorruptDataThrowsRepositoryException(callable $mutate, callable $read): void
    {
        $seeded = $this->seededRepository();
        $mutate($seeded['connection'], $seeded['keys']);

        $repository = $this->createRepository('corrupt-session', $seeded['connection']);

        try {
            $read($repository);
            $this->fail('Expected a RepositoryException for corrupt Redis repository data.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('Corrupt Redis repository', $exception->getMessage());
        }
    }

    public function testContentionRetriesAndEventuallySucceeds(): void
    {
        $connection  = $this->createRedisConnection();
        $conflicting = new ConflictingRedis();
        $conflicting->connect($this->redisHost(), $this->redisPort(), 1.0);

        $repository = RedisRepository::create(
            connection: $conflicting,
            sessionId: 'contention-session',
            keyPrefix: $this->keyPrefix,
            watchRetries: 2,
            retryDelayMs: 0
        );

        $repository->initializeSession($this->descriptor());
        $repository->createPendingPublish('events/contention', 'payload', QualityOfService::AT_LEAST_ONCE, false);

        $keys     = $this->sessionKeys($connection);
        $stateKey = $keys['state'] ?? null;
        $this->assertIsString($stateKey);

        $conflicting->beforeExec = static function () use ($connection, $stateKey): void {
            $other = new \Redis();
            $other->connect($connection->getHost(), $connection->getPort(), 1.0);
            $other->hSet($stateKey, 'next_sequence', '5');
        };

        $repository->upsertSubscription(new SubscriptionRecord('contention/#', 1));

        $this->assertSame(1, $repository->countSubscriptions());
        $this->assertSame('contention/#', $repository->getSubscriptions()[0]->topicFilter);
        $this->assertSame('6', $connection->hGet($stateKey, 'next_sequence'));
    }

    public function testContentionExhaustionThrowsRepositoryLockedExceptionAndLeavesStateUnchanged(): void
    {
        $connection  = $this->createRedisConnection();
        $conflicting = new ConflictingRedis();
        $conflicting->connect($this->redisHost(), $this->redisPort(), 1.0);

        $repository = RedisRepository::create(
            connection: $conflicting,
            sessionId: 'locked-session',
            keyPrefix: $this->keyPrefix,
            watchRetries: 0,
            retryDelayMs: 0
        );

        $repository->initializeSession($this->descriptor());
        $repository->createPendingPublish('events/locked', 'payload', QualityOfService::AT_LEAST_ONCE, false);

        $keys     = $this->sessionKeys($connection);
        $stateKey = $keys['state'] ?? null;
        $this->assertIsString($stateKey);

        $conflicting->beforeExec = static function () use ($connection, $stateKey): void {
            $other = new \Redis();
            $other->connect($connection->getHost(), $connection->getPort(), 1.0);
            $other->hSet($stateKey, 'next_sequence', '2');
        };

        try {
            $repository->upsertSubscription(new SubscriptionRecord('locked/#', 1));
            $this->fail('Expected a locked repository exception after watch retry exhaustion.');
        } catch (RepositoryLockedException) {
            $this->assertSame(0, $repository->countSubscriptions());
            $this->assertSame(1, $repository->countPendingOutgoing());
            $this->assertSame('2', $connection->hGet($stateKey, 'next_sequence'));
        }
    }

    public function testInjectedFailureBeforeCommitLeavesNoPartialState(): void
    {
        $failing = new FailingRedis();
        $failing->connect($this->redisHost(), $this->redisPort(), 1.0);

        $repository = RedisRepository::create(
            connection: $failing,
            sessionId: 'failure-session',
            keyPrefix: $this->keyPrefix,
            watchRetries: 1,
            retryDelayMs: 0
        );

        $repository->upsertSubscription(new SubscriptionRecord('a/#', 1));
        $subscribe   = $repository->createPendingSubscribe([new SubscriptionRecord('c/#', 1)]);
        $unsubscribe = $repository->createPendingUnsubscribe(['a/#']);
        $publish     = $repository->createPendingPublish('events/fail', 'payload', QualityOfService::AT_LEAST_ONCE, false);
        $repository->insertPendingIncoming(new PendingIncomingPublish(4, new ReceivedMessage('a/b', 'in', QualityOfService::EXACTLY_ONCE, false, false, 4)));

        $failing->failOn            = 'exec';
        $failing->failuresRemaining = 1;

        try {
            $repository->completeSubscribe($subscribe->messageId, [new SubscriptionRecord('c/#', 1)]);
            $this->fail('Expected the injected EXEC failure.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('Injected Redis failure during EXEC', $exception->getMessage());
        }

        $this->assertNotNull($repository->getPendingOutgoing($subscribe->messageId));
        $this->assertSame(['a/#'], array_map(static fn (SubscriptionRecord $r): string => $r->topicFilter, $repository->getSubscriptions()));

        $failing->failOn            = 'execCommandError';
        $failing->failuresRemaining = 1;

        try {
            $repository->discardSessionState(true);
            $this->fail('Expected the injected EXEC command failure.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('transaction command failed', $exception->getMessage());
        }

        $this->assertSame(3, $repository->countPendingOutgoing());
        $this->assertSame(1, $repository->countPendingIncoming());
        $this->assertSame(1, $repository->countSubscriptions());

        $failing->failOn            = 'exec';
        $failing->failuresRemaining = 1;

        try {
            $repository->recordOutgoingTransmission($publish->messageId, $this->utc(20));
            $this->fail('Expected the injected EXEC failure during transmission commit.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('Injected Redis failure during EXEC', $exception->getMessage());
        }

        $unchanged = $repository->getPendingOutgoing($publish->messageId);
        $this->assertSame(OutgoingState::QUEUED, $unchanged?->state);
        $this->assertSame(0, $unchanged?->sendAttempts);
        $this->assertNull($unchanged?->lastSentAt);

        $failing->failOn            = 'evalSha';
        $failing->failuresRemaining = 1;

        try {
            $repository->createPendingPublish('events/lua-fail', 'payload', QualityOfService::AT_LEAST_ONCE, false);
            $this->fail('Expected the injected EVALSHA failure.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('Injected Redis failure during EVALSHA', $exception->getMessage());
        }

        $this->assertSame(3, $repository->countPendingOutgoing());

        $next = $repository->createPendingPublish('events/after-failure', 'payload', QualityOfService::AT_LEAST_ONCE, false);
        $this->assertSame(4, $next->messageId);
        $this->assertGreaterThan($unsubscribe->sequence, $next->sequence);

        $this->assertNotNull($repository->removePendingOutgoing($unsubscribe->messageId));
        $this->assertNotNull($publish);
    }

    public function testInvalidValuesAreRejectedBeforeTheyCanCreatePoisonRows(): void
    {
        $repository = $this->createRepository('validation-session');

        try {
            $repository->createPendingPublish('bad/qos', 'payload', 99, false);
            $this->fail('Expected an invalid PUBLISH QoS to be rejected.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $repository->createPendingSubscribe([new SubscriptionRecord('bad/#', 3)]);
            $this->fail('Expected an invalid SUBSCRIBE QoS to be rejected.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $repository->upsertSubscription(new SubscriptionRecord('bad/#', 4));
            $this->fail('Expected an invalid active subscription QoS to be rejected.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $repository->upsertSubscription(new SubscriptionRecord('valid/#', 1));
        $pendingSubscribe = $repository->createPendingSubscribe([new SubscriptionRecord('valid/#', 1)]);

        try {
            $repository->completeSubscribe($pendingSubscribe->messageId, [new SubscriptionRecord('valid/#', 5)]);
            $this->fail('Expected an invalid accepted subscription QoS to be rejected.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->assertNotNull($repository->getPendingOutgoing($pendingSubscribe->messageId));

        try {
            $repository->insertPendingIncoming(new PendingIncomingPublish(
                4,
                new ReceivedMessage('valid/a', 'in', QualityOfService::EXACTLY_ONCE, false, false, 4),
                new \DateTimeImmutable(),
                [new SubscriptionRecord('valid/#', 8)]
            ));
            $this->fail('Expected an invalid incoming subscription snapshot QoS to be rejected.');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(1, $repository->countPendingOutgoing());
        $this->assertSame(0, $repository->countPendingIncoming());
        $this->assertSame(['valid/#'], array_map(static fn (SubscriptionRecord $record): string => $record->topicFilter, $repository->getSubscriptions()));
    }

    public function testInvalidPersistedCountersRejectAllocationWithoutMutation(): void
    {
        $repository = $this->createRepository('invalid-counters-session');
        $repository->createPendingPublish('existing/topic', 'payload', QualityOfService::AT_LEAST_ONCE, false);

        $connection = $this->createRedisConnection();
        $keys       = $this->sessionKeys($connection);
        $stateKey   = $keys['state'] ?? null;
        $this->assertIsString($stateKey);

        $originalCursor = $connection->hGet($stateKey, 'packet_id_cursor');
        $originalNext   = $connection->hGet($stateKey, 'next_sequence');
        $this->assertSame('1', $originalCursor);
        $this->assertSame('1', $originalNext);

        $invalidCounters = [
            'packet_id_cursor' => ['-1', 'not-an-integer', '65536', '9007199254740992'],
            'next_sequence'    => ['-1', 'not-an-integer', '9007199254740992'],
        ];
        $allocations     = [
            static fn (RedisRepository $repo): mixed => $repo->createPendingPublish('events/a', 'p', QualityOfService::AT_LEAST_ONCE, false),
            static fn (RedisRepository $repo): mixed => $repo->createPendingSubscribe([new SubscriptionRecord('events/#', 1)]),
            static fn (RedisRepository $repo): mixed => $repo->createPendingUnsubscribe(['events/#']),
        ];

        foreach ($invalidCounters as $counterField => $invalidValues) {
            foreach ($invalidValues as $invalidValue) {
                $connection->hSet($stateKey, 'packet_id_cursor', $originalCursor);
                $connection->hSet($stateKey, 'next_sequence', $originalNext);
                $connection->hSet($stateKey, $counterField, $invalidValue);

                foreach ($allocations as $allocate) {
                    try {
                        $allocate($repository);
                        $this->fail(sprintf('Expected invalid counter [%s] value [%s] to be rejected.', $counterField, $invalidValue));
                    } catch (RepositoryException $exception) {
                        $this->assertStringContainsString('counters are', $exception->getMessage());
                    }

                    $rawRecord = $connection->hGet($keys['outgoing'], '1');
                    $this->assertIsString($rawRecord);
                    $this->assertStringContainsString('"sequence":1', $rawRecord);
                    $this->assertTrue($connection->hExists($keys['outgoing'], '1'));
                    $this->assertFalse($connection->hExists($keys['outgoing'], '2'));
                    $this->assertSame(1, $repository->countPendingOutgoing());
                }
            }
        }

        $connection->hSet($stateKey, 'packet_id_cursor', $originalCursor);
        $connection->hSet($stateKey, 'next_sequence', $originalNext);

        $next = $repository->createPendingPublish('after/repair', 'payload', QualityOfService::AT_LEAST_ONCE, false);
        $this->assertSame(2, $next->messageId);
        $this->assertSame(2, $next->sequence);
    }

    public function testMissingStateFieldsAreRejectedWithoutReset(): void
    {
        $repository = $this->createRepository('missing-counters-session');
        $repository->createPendingPublish('first/topic', 'one', QualityOfService::AT_LEAST_ONCE, false);
        $repository->createPendingPublish('second/topic', 'two', QualityOfService::AT_LEAST_ONCE, false);

        $connection = $this->createRedisConnection();
        $keys       = $this->sessionKeys($connection);
        $stateKey   = $keys['state'] ?? null;
        $this->assertIsString($stateKey);
        $this->assertSame('2', $connection->hGet($stateKey, 'packet_id_cursor'));
        $this->assertSame('2', $connection->hGet($stateKey, 'next_sequence'));

        foreach (['next_sequence', 'packet_id_cursor'] as $removedField) {
            $otherField = $removedField === 'next_sequence' ? 'packet_id_cursor' : 'next_sequence';
            $otherValue = $connection->hGet($stateKey, $otherField);

            $connection->hDel($stateKey, $removedField);

            foreach ([
                static fn (RedisRepository $repo): mixed => $repo->getPendingOutgoingMessages(),
                static fn (RedisRepository $repo): mixed => $repo->createPendingPublish('blocked/topic', 'x', QualityOfService::AT_LEAST_ONCE, false),
                static fn (RedisRepository $repo): mixed => $repo->removePendingOutgoing(1),
            ] as $operation) {
                try {
                    $operation($repository);
                    $this->fail(sprintf('Expected missing repository counter [%s] to be rejected.', $removedField));
                } catch (RepositoryException $exception) {
                    $this->assertStringContainsString('counters are', $exception->getMessage());
                }
            }

            $this->assertSame($otherValue, $connection->hGet($stateKey, $otherField));
            $this->assertFalse($connection->hExists($stateKey, $removedField));

            $connection->hSet($stateKey, $removedField, '2');
        }

        $next = $repository->createPendingPublish('after/restore', 'x', QualityOfService::AT_LEAST_ONCE, false);
        $this->assertSame(3, $next->messageId);
        $this->assertSame(3, $next->sequence);
    }

    public function testLargeSequenceCountersUseFixedPointFormatting(): void
    {
        $repository = $this->createRepository('large-sequence-session');
        $repository->createPendingPublish('initial/topic', 'payload', QualityOfService::AT_LEAST_ONCE, false);

        $connection = $this->createRedisConnection();
        $keys       = $this->sessionKeys($connection);
        $stateKey   = $keys['state'] ?? null;
        $this->assertIsString($stateKey);

        $connection->hSet($stateKey, 'next_sequence', '100000000000000');

        $record = $repository->createPendingPublish('large/topic', 'payload', QualityOfService::AT_LEAST_ONCE, false);
        $this->assertSame(100000000000001, $record->sequence);
        $this->assertSame('100000000000001', $connection->hGet($stateKey, 'next_sequence'));
        $this->assertSame(100000000000001, $repository->getPendingOutgoing($record->messageId)?->sequence);

        $next = $repository->createPendingPublish('large/topic-2', 'payload', QualityOfService::AT_LEAST_ONCE, false);
        $this->assertSame(100000000000002, $next->sequence);
        $this->assertSame('100000000000002', $connection->hGet($stateKey, 'next_sequence'));
        $this->assertSame(100000000000002, $repository->getPendingOutgoing($next->messageId)?->sequence);
    }

    public function testMaximumSafeSequenceRejectsPubRecSequenceAdvance(): void
    {
        $maximum = (string) 9007199254740991;

        $repository = $this->createRepository('max-sequence-pubrec');
        $publish    = $repository->createPendingPublish('events/qos2', 'payload', QualityOfService::EXACTLY_ONCE, false);
        $repository->recordOutgoingTransmission($publish->messageId, $this->utc(20));

        $connection = $this->createRedisConnection();
        $keys       = $this->sessionKeys($connection);
        $stateKey   = $keys['state'] ?? null;
        $this->assertIsString($stateKey);
        $connection->hSet($stateKey, 'next_sequence', $maximum);

        try {
            $repository->markOutgoingPublishReceived($publish->messageId, $this->utc(21));
            $this->fail('Expected PUBREC sequence overflow to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('sequence counter is out of range', $exception->getMessage());
        }

        $this->assertSame(OutgoingState::AWAITING_PUBREC, $repository->getPendingOutgoing($publish->messageId)?->state);
        $this->assertSame($maximum, $connection->hGet($stateKey, 'next_sequence'));
    }

    public function testMaximumSafeSequenceRejectsSubAckSequenceAdvance(): void
    {
        $maximum = (string) 9007199254740991;

        $repository = $this->createRepository('max-sequence-suback');
        $subscribe  = $repository->createPendingSubscribe([new SubscriptionRecord('events/#', 1)]);

        $connection = $this->createRedisConnection();
        $keys       = $this->sessionKeys($connection);
        $stateKey   = $keys['state'] ?? null;
        $this->assertIsString($stateKey);
        $connection->hSet($stateKey, 'next_sequence', $maximum);

        try {
            $repository->completeSubscribe($subscribe->messageId, [new SubscriptionRecord('events/#', 1)]);
            $this->fail('Expected SUBACK sequence overflow to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('sequence counter is out of range', $exception->getMessage());
        }

        $this->assertNotNull($repository->getPendingOutgoing($subscribe->messageId));
        $this->assertSame(0, $repository->countSubscriptions());
        $this->assertSame($maximum, $connection->hGet($stateKey, 'next_sequence'));
    }

    public function testMaximumSafeSequenceRejectsSubscriptionUpsertAndAllocation(): void
    {
        $maximum = (string) 9007199254740991;

        $repository = $this->createRepository('max-sequence-upsert-and-allocation');
        $repository->createPendingPublish('events/seed', 'payload', QualityOfService::AT_LEAST_ONCE, false);

        $connection = $this->createRedisConnection();
        $keys       = $this->sessionKeys($connection);
        $stateKey   = $keys['state'] ?? null;
        $this->assertIsString($stateKey);
        $connection->hSet($stateKey, 'next_sequence', $maximum);

        try {
            $repository->upsertSubscription(new SubscriptionRecord('events/#', 1));
            $this->fail('Expected subscription sequence overflow to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('sequence counter is out of range', $exception->getMessage());
        }

        $this->assertSame(0, $repository->countSubscriptions());
        $this->assertSame(1, $repository->countPendingOutgoing());
        $this->assertSame($maximum, $connection->hGet($stateKey, 'next_sequence'));

        foreach ([
            static fn (RedisRepository $repo): mixed => $repo->createPendingPublish('overflow/a', 'x', QualityOfService::AT_LEAST_ONCE, false),
            static fn (RedisRepository $repo): mixed => $repo->createPendingSubscribe([new SubscriptionRecord('overflow/#', 1)]),
            static fn (RedisRepository $repo): mixed => $repo->createPendingUnsubscribe(['overflow/#']),
        ] as $allocate) {
            try {
                $allocate($repository);
                $this->fail('Expected allocation at the maximum safe sequence to be rejected.');
            } catch (RepositoryException $exception) {
                $this->assertStringContainsString('counters', $exception->getMessage());
            }

            $this->assertSame(1, $repository->countPendingOutgoing());
            $this->assertSame($maximum, $connection->hGet($stateKey, 'next_sequence'));
        }
    }

    public function testKeyPrefixWithRedisGlobMetacharactersIsHandledLiterally(): void
    {
        $specialPrefix   = 'php-mqtt:test:' . bin2hex(random_bytes(8)) . ':g?[b]:';
        $previous        = $this->keyPrefix;
        $this->keyPrefix = $specialPrefix;

        try {
            $repository = $this->createRepository('glob-prefix-session');
            $repository->createPendingPublish('glob/topic', 'payload', QualityOfService::AT_LEAST_ONCE, false);

            $connection = $this->createRedisConnection();
            $connection->del($specialPrefix . 'schema');

            try {
                $this->createRepository('glob-prefix-session');
                $this->fail('Expected missing schema metadata with a glob-metacharacter prefix to be rejected.');
            } catch (RepositoryException $exception) {
                $this->assertStringContainsString('schema metadata is missing', $exception->getMessage());
            }
        } finally {
            $this->clearRedisPrefix($specialPrefix);
            $this->keyPrefix = $previous;
        }
    }

    public function testStaleSequenceCounterCannotReuseAnAllocatedSequence(): void
    {
        $repository = $this->createRepository('stale-sequence-session');
        $repository->createPendingPublish('events/one', 'payload', QualityOfService::AT_LEAST_ONCE, false);

        $connection = $this->createRedisConnection();
        $keys       = $this->sessionKeys($connection);
        $stateKey   = $keys['state'] ?? null;
        $this->assertIsString($stateKey);

        $connection->hSet($stateKey, 'next_sequence', '0');

        try {
            $repository->createPendingPublish('events/two', 'payload', QualityOfService::AT_LEAST_ONCE, false);
            $this->fail('Expected a stale sequence counter to be rejected before duplicate sequence insertion.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('counters are', $exception->getMessage());
        }

        $this->assertSame(1, $repository->countPendingOutgoing());
        $this->assertSame(1, $connection->zCard($keys['sequences']));

        try {
            $repository->upsertSubscription(new SubscriptionRecord('events/#', 1));
            $this->fail('Expected subscription advancement with a stale sequence counter to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('stale', $exception->getMessage());
        }

        $this->assertSame(0, $repository->countSubscriptions());
        $this->assertSame(1, $connection->zCard($keys['sequences']));

        $connection->hSet($stateKey, 'next_sequence', '1');
        $repository->upsertSubscription(new SubscriptionRecord('events/#', 1));
        $this->assertSame(1, $repository->countSubscriptions());
        $this->assertSame(2, $connection->zCard($keys['sequences']));
    }

    public function testStaleSequenceCounterBelowLiveHighWaterIsRejected(): void
    {
        $repository = $this->createRepository('stale-gap-sequence-session');
        $first      = $repository->createPendingPublish('events/one', 'one', QualityOfService::AT_LEAST_ONCE, false);
        $second     = $repository->createPendingPublish('events/two', 'two', QualityOfService::AT_LEAST_ONCE, false);
        $third      = $repository->createPendingPublish('events/three', 'three', QualityOfService::AT_LEAST_ONCE, false);

        $connection = $this->createRedisConnection();
        $keys       = $this->sessionKeys($connection);
        $stateKey   = $keys['state'] ?? null;
        $this->assertIsString($stateKey);

        $repository->removePendingOutgoing($second->messageId);
        $this->assertSame([$first->sequence, $third->sequence], array_map(static fn ($record): int => $record->sequence, $repository->getPendingOutgoingMessages()));

        // Candidate sequence 2 is unused, but is below the live high-water mark 3.
        $connection->hSet($stateKey, 'next_sequence', '1');

        try {
            $repository->createPendingPublish('events/stale', 'x', QualityOfService::AT_LEAST_ONCE, false);
            $this->fail('Expected a stale counter below the live high-water mark to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('counters are', $exception->getMessage());
        }

        $this->assertSame(2, $repository->countPendingOutgoing());
        $this->assertSame(2, $connection->zCard($keys['sequences']));

        try {
            $repository->upsertSubscription(new SubscriptionRecord('events/#', 1));
            $this->fail('Expected subscription advancement with a stale counter to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('stale', $exception->getMessage());
        }

        $this->assertSame(0, $repository->countSubscriptions());

        $connection->hSet($stateKey, 'next_sequence', '3');
        $next = $repository->createPendingPublish('events/after', 'x', QualityOfService::AT_LEAST_ONCE, false);
        $this->assertSame(4, $next->sequence);
        $this->assertSame(3, $connection->zCard($keys['sequences']));
    }

    public function testDuplicateSequencesAreRejectedOnCollectionReads(): void
    {
        $repository = $this->createRepository('duplicate-sequence-session');
        $repository->createPendingPublish('events/one', 'first', QualityOfService::AT_LEAST_ONCE, false);
        $repository->createPendingPublish('events/two', 'second', QualityOfService::AT_LEAST_ONCE, false);

        $connection       = $this->createRedisConnection();
        $keys             = $this->sessionKeys($connection);
        $json             = json_decode((string) $connection->hGet($keys['outgoing'], '2'), true, 512, JSON_THROW_ON_ERROR);
        $json['sequence'] = 1;
        $connection->hSet($keys['outgoing'], '2', json_encode($json, JSON_THROW_ON_ERROR));

        try {
            $repository->getPendingOutgoingMessages();
            $this->fail('Expected duplicate outgoing sequences to be rejected on read.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('duplicate pending outgoing sequence', $exception->getMessage());
        }
    }

    public function testDuplicatePubRecSequencesAreRejectedOnCollectionReads(): void
    {
        $repository = $this->createRepository('duplicate-pubrec-session');
        $first      = $repository->createPendingPublish('events/one', 'first', QualityOfService::EXACTLY_ONCE, false);
        $second     = $repository->createPendingPublish('events/two', 'second', QualityOfService::EXACTLY_ONCE, false);
        $repository->recordOutgoingTransmission($first->messageId, $this->utc(10));
        $repository->recordOutgoingTransmission($second->messageId, $this->utc(11));
        $repository->markOutgoingPublishReceived($first->messageId, $this->utc(12));
        $repository->markOutgoingPublishReceived($second->messageId, $this->utc(13));

        $connection                   = $this->createRedisConnection();
        $keys                         = $this->sessionKeys($connection);
        $firstJson                    = json_decode((string) $connection->hGet($keys['outgoing'], (string) $first->messageId), true, 512, JSON_THROW_ON_ERROR);
        $secondJson                   = json_decode((string) $connection->hGet($keys['outgoing'], (string) $second->messageId), true, 512, JSON_THROW_ON_ERROR);
        $secondJson['pubRecSequence'] = $firstJson['pubRecSequence'];
        $connection->hSet($keys['outgoing'], (string) $second->messageId, json_encode($secondJson, JSON_THROW_ON_ERROR));

        try {
            $repository->getPendingOutgoingMessages();
            $this->fail('Expected duplicate PUBREC sequences to be rejected on read.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('duplicate pending outgoing sequence', $exception->getMessage());
        }
    }

    public function testRemovingRecordWithMissingStateIsRejectedAndStateRemains(): void
    {
        $repository = $this->createRepository('missing-state-remove-session');
        $repository->createPendingUnsubscribe(['events/#']);

        $connection = $this->createRedisConnection();
        $keys       = $this->sessionKeys($connection);
        $stateKey   = $keys['state'] ?? null;
        $this->assertIsString($stateKey);

        $connection->hDel($stateKey, 'next_sequence', 'packet_id_cursor');

        foreach ([
            static fn (RedisRepository $repo): mixed => $repo->removePendingOutgoing(1),
            static fn (RedisRepository $repo): mixed => $repo->completeUnsubscribe(1),
        ] as $operation) {
            try {
                $operation($repository);
                $this->fail('Expected missing counters to reject destructive pending record removal.');
            } catch (RepositoryException $exception) {
                $this->assertStringContainsString('counters', $exception->getMessage());
            }
        }

        $this->assertTrue($connection->hExists($keys['outgoing'], '1'));
        $this->assertFalse($connection->hExists($stateKey, 'next_sequence'));
        $this->assertSame(1, $repository->countPendingOutgoing());
    }

    public function testCompletedFlowsDeleteFieldsAndResetCollections(): void
    {
        $repository = $this->createRepository('cleanup-session');
        $connection = $this->createRedisConnection();

        $publish   = $repository->createPendingPublish('events/q1', 'payload', QualityOfService::AT_LEAST_ONCE, false);
        $subscribe = $repository->createPendingSubscribe([new SubscriptionRecord('events/#', 1)]);
        $repository->insertPendingIncoming(new PendingIncomingPublish(4, new ReceivedMessage('events/a', 'in', QualityOfService::EXACTLY_ONCE, false, false, 4)));

        $repository->completeSubscribe($subscribe->messageId, [new SubscriptionRecord('events/#', 1)]);
        $keys = $this->sessionKeys($connection);

        $this->assertFalse($connection->hExists($keys['outgoing'], (string) $subscribe->messageId));
        $this->assertTrue($connection->hExists($keys['subscriptions'], 'events/#'));
        $this->assertSame(1, $repository->countPendingOutgoing());
        $this->assertSame(1, $repository->countSubscriptions());

        $repository->removePendingOutgoing($publish->messageId);
        $this->assertFalse($connection->hExists($keys['outgoing'], (string) $publish->messageId));
        $this->assertSame(0, $repository->countPendingOutgoing());

        $this->assertTrue($repository->removeSubscription('events/#'));
        $this->assertFalse($connection->hExists($keys['subscriptions'], 'events/#'));
        $this->assertSame(0, $repository->countSubscriptions());

        $this->assertSame(0, $connection->zCard($keys['sequences']));

        $repository->clearPendingIncoming();
        $this->assertSame(0, $repository->countPendingIncoming());
        $this->assertSame(0, $connection->exists($keys['incoming']));
    }

    public function testDiscardSessionStateRenumbersSubscriptionsAndResetsCounters(): void
    {
        $repository = $this->createRepository('discard-session');
        $connection = $this->createRedisConnection();

        $repository->initializeSession($this->descriptor());
        $repository->saveSessionMetadata($repository->getSessionMetadata()->withSessionExpiry(60, $this->utc(50)));
        $repository->createPendingPublish('events/one', 'one', QualityOfService::AT_LEAST_ONCE, false);
        $repository->createPendingPublish('events/two', 'two', QualityOfService::AT_LEAST_ONCE, false);
        $repository->insertPendingIncoming(new PendingIncomingPublish(7, new ReceivedMessage('events/a', 'in', QualityOfService::EXACTLY_ONCE, false, false, 7)));
        $repository->upsertSubscription(new SubscriptionRecord('keep/#', 1));
        $repository->upsertSubscription(new SubscriptionRecord('drop/#', 2));
        $repository->setSubscriptionProvisional('keep/#', true);

        $keys = $this->sessionKeys($connection);
        $repository->discardSessionState(true, ['drop/#']);

        $this->assertSame(0, $repository->countPendingOutgoing());
        $this->assertSame(0, $repository->countPendingIncoming());
        $this->assertSame(1, $repository->countSubscriptions());
        $this->assertSame(['keep/#'], array_map(static fn (SubscriptionRecord $record): string => $record->topicFilter, $repository->getSubscriptions()));
        $this->assertNull($repository->getSubscriptionSourceSequence('keep/#'));
        $this->assertFalse($repository->isSubscriptionProvisional('keep/#'));
        $this->assertSame('0', $connection->hGet($keys['state'], 'packet_id_cursor'));
        $this->assertSame('1', $connection->hGet($keys['state'], 'next_sequence'));
        $this->assertSame(['1'], $connection->zRange($keys['sequences'], 0, -1));
        $this->assertNotNull($repository->getSessionMetadata());

        $next = $repository->createPendingPublish('events/after', 'x', QualityOfService::AT_LEAST_ONCE, false);
        $this->assertSame(1, $next->messageId);
        $this->assertSame(2, $next->sequence);

        $repository->discardSessionState(false);
        $this->assertSame(0, $repository->countSubscriptions());
        $this->assertSame(0, $repository->countPendingOutgoing());
        $this->assertSame(0, $repository->countPendingIncoming());
        $this->assertNotNull($repository->getSessionMetadata());
        $this->assertNotNull($repository->getSessionMetadata()?->sessionExpiresAt);
    }

    public function testMissingMetadataWithExistingStateCannotBindNewDescriptor(): void
    {
        $repository = $this->createRepository('missing-meta-session');
        $repository->initializeSession($this->descriptor());
        $repository->createPendingPublish('keep/me', 'payload', QualityOfService::AT_LEAST_ONCE, false);

        $connection = $this->createRedisConnection();
        $keys       = $this->sessionKeys($connection);
        $connection->del($keys['meta']);

        try {
            $repository->initializeSession($this->descriptor('different-client'));
            $this->fail('Expected missing metadata with existing state to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('session metadata is missing', $exception->getMessage());
        }

        try {
            $repository->saveSessionMetadata(new SessionMetadata($this->descriptor('different-client')));
            $this->fail('Expected missing metadata with existing state to be rejected on save.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('session metadata is missing', $exception->getMessage());
        }

        $this->assertTrue($connection->hExists($keys['outgoing'], '1'));
        $this->assertNull($repository->getSessionMetadata());
    }

    public function testMissingStateWithLiveSubscriptionsIsRejected(): void
    {
        $repository = $this->createRepository('missing-state-subs-session');
        $repository->upsertSubscription(new SubscriptionRecord('events/#', 1));

        $connection = $this->createRedisConnection();
        $keys       = $this->sessionKeys($connection);
        $state      = $connection->hGetAll($keys['state']);
        $connection->del($keys['state']);

        foreach ([
            static fn (RedisRepository $repo): mixed => $repo->upsertSubscription(new SubscriptionRecord('other/#', 1)),
            static fn (RedisRepository $repo): mixed => $repo->createPendingPublish('events/two', 'x', QualityOfService::AT_LEAST_ONCE, false),
        ] as $operation) {
            try {
                $operation($repository);
                $this->fail('Expected missing state with live subscriptions to be rejected.');
            } catch (RepositoryException $exception) {
                $this->assertStringContainsString('counters', $exception->getMessage());
            }
        }

        $this->assertSame(1, $repository->countSubscriptions());

        try {
            $repository->getSubscriptions();
            $this->fail('Expected reads with missing state and live subscriptions to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('without repository counters', $exception->getMessage());
        }

        $connection->hMset($keys['state'], $state);
        $this->assertSame(['events/#'], array_map(static fn (SubscriptionRecord $record): string => $record->topicFilter, $repository->getSubscriptions()));
    }

    public function testNestedKeyPrefixesInitializeIndependently(): void
    {
        $outerPrefix = $this->keyPrefix . 'outer:';
        $innerPrefix = $outerPrefix . 'inner:';

        try {
            $inner = RedisRepository::create(
                connection: $this->createRedisConnection(),
                sessionId: 'nested-session',
                keyPrefix: $innerPrefix
            );
            $inner->createPendingPublish('inner/topic', 'payload', QualityOfService::AT_LEAST_ONCE, false);

            $outer  = RedisRepository::create(
                connection: $this->createRedisConnection(),
                sessionId: 'nested-session',
                keyPrefix: $outerPrefix
            );
            $record = $outer->createPendingPublish('outer/topic', 'payload', QualityOfService::AT_LEAST_ONCE, false);

            $this->assertSame(1, $record->messageId);
            $this->assertSame(1, $outer->countPendingOutgoing());
            $this->assertSame(1, $inner->countPendingOutgoing());
        } finally {
            $this->clearRedisPrefix($outerPrefix);
            $this->clearRedisPrefix($innerPrefix);
        }
    }

    public function testBraceLedNestedKeyPrefixesInitializeIndependentlyInBothOrders(): void
    {
        $outerPrefix = $this->keyPrefix . 'tenant:';
        $innerPrefix = $outerPrefix . '{tenant}:';

        try {
            foreach ([['inner-first', true], ['outer-first', false]] as [$sessionId, $innerFirst]) {
                $innerRepository = fn (): RedisRepository => RedisRepository::create(
                    connection: $this->createRedisConnection(),
                    sessionId: $sessionId,
                    keyPrefix: $innerPrefix
                );
                $outerRepository = fn (): RedisRepository => RedisRepository::create(
                    connection: $this->createRedisConnection(),
                    sessionId: $sessionId,
                    keyPrefix: $outerPrefix
                );

                if ($innerFirst) {
                    $inner = $innerRepository();
                    $outer = $outerRepository();
                } else {
                    $outer = $outerRepository();
                    $inner = $innerRepository();
                }

                $inner->createPendingPublish('inner/topic', 'payload', QualityOfService::AT_LEAST_ONCE, false);
                $record = $outer->createPendingPublish('outer/topic', 'payload', QualityOfService::AT_LEAST_ONCE, false);

                $this->assertSame(1, $record->messageId);
                $this->assertSame(1, $outer->countPendingOutgoing());
                $this->assertSame(1, $inner->countPendingOutgoing());
            }
        } finally {
            $this->clearRedisPrefix($outerPrefix);
            $this->clearRedisPrefix($innerPrefix);
        }
    }

    public function testFlushedScriptCacheFallsBackToEval(): void
    {
        $repository = $this->createRepository('script-cache-session');
        $connection = $this->createRedisConnection();

        $connection->script('FLUSH');

        $record = $repository->createPendingPublish('events/lua', 'payload', QualityOfService::AT_LEAST_ONCE, false);
        $this->assertSame(1, $record->messageId);
        $this->assertSame(1, $record->sequence);
        $this->assertSame(1, $repository->countPendingOutgoing());
    }

    public function testInvalidConfigurationIsRejected(): void
    {
        $connection = $this->createRedisConnection();

        $invalidFactories = [
            static fn (): RedisRepository => new RedisRepository($connection, '   '),
            static fn (): RedisRepository => new RedisRepository($connection, 'session', ''),
            static fn (): RedisRepository => new RedisRepository($connection, 'session', RedisRepository::DEFAULT_KEY_PREFIX, -1),
            static fn (): RedisRepository => new RedisRepository($connection, 'session', RedisRepository::DEFAULT_KEY_PREFIX, 1, -1),
        ];

        foreach ($invalidFactories as $factory) {
            try {
                $repository = $factory();
                $this->assertInstanceOf(RedisRepository::class, $repository);
                $this->fail('Expected invalid repository configuration to be rejected.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        try {
            $repository = new RedisRepository(new \stdClass(), 'session', $this->keyPrefix);
            $this->assertInstanceOf(RedisRepository::class, $repository);
            $this->fail('Expected a non-Redis connection to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('\\Redis', $exception->getMessage());
        }

        try {
            $disconnected = new \Redis();
            $disconnected->close();
            $repository = new RedisRepository($disconnected, 'session', $this->keyPrefix);
            $this->assertInstanceOf(RedisRepository::class, $repository);
            $this->fail('Expected a disconnected Redis client to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('not connected', $exception->getMessage());
        }
    }
}
