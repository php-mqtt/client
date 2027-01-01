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
 * Redis repository tests covering schema versioning, restart persistence, corruption detection,
 * contention, failure injection and session namespace isolation.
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
     * Finds the physical Redis key for one logical key suffix inside this test's prefix.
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
                $key = (string) $key;

                if (str_starts_with($key, $this->keyPrefix . '{')) {
                    $keys['state'] = $key;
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
        $this->assertTrue($connection->hExists($keys['state'], 'out:1:1'));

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
        $this->assertTrue($connection->hExists($keys['state'], 'out:1:1'));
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
        return array_merge($this->corruptPendingRecordProvider(), $this->corruptCollectionProvider());
    }

    /**
     * @return array<string, array{0: callable(\Redis, array<string, string>): void, 1: callable(RedisRepository): mixed}>
     */
    private function corruptPendingRecordProvider(): array
    {
        return [
            'invalid pending kind' => [
                static function (\Redis $redis, array $keys): void {
                    $json         = json_decode((string) $redis->hGet($keys['state'], 'out:1:1'), true, 512, JSON_THROW_ON_ERROR);
                    $json['kind'] = 'bogus';
                    $redis->hSet($keys['state'], 'out:1:1', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingOutgoing(1),
            ],
            'invalid pending state' => [
                static function (\Redis $redis, array $keys): void {
                    $json          = json_decode((string) $redis->hGet($keys['state'], 'out:1:3'), true, 512, JSON_THROW_ON_ERROR);
                    $json['state'] = 'bogus';
                    $redis->hSet($keys['state'], 'out:1:3', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingOutgoing(3),
            ],
            'qos 1 publish in pubcomp state' => [
                static function (\Redis $redis, array $keys): void {
                    $json          = json_decode((string) $redis->hGet($keys['state'], 'out:1:1'), true, 512, JSON_THROW_ON_ERROR);
                    $json['state'] = 'awaiting_pubcomp';
                    $redis->hSet($keys['state'], 'out:1:1', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingOutgoing(1),
            ],
            'invalid publish payload base64' => [
                static function (\Redis $redis, array $keys): void {
                    $json            = json_decode((string) $redis->hGet($keys['state'], 'out:1:1'), true, 512, JSON_THROW_ON_ERROR);
                    $json['payload'] = '!!!not-base64!!!';
                    $redis->hSet($keys['state'], 'out:1:1', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingOutgoing(1),
            ],
            'missing publish option field' => [
                static function (\Redis $redis, array $keys): void {
                    $json                   = json_decode((string) $redis->hGet($keys['state'], 'out:1:1'), true, 512, JSON_THROW_ON_ERROR);
                    $json['publishOptions'] = ['topicAlias' => 1];
                    $redis->hSet($keys['state'], 'out:1:1', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingOutgoing(1),
            ],
            'unexpected field on pending record' => [
                static function (\Redis $redis, array $keys): void {
                    $json               = json_decode((string) $redis->hGet($keys['state'], 'out:1:1'), true, 512, JSON_THROW_ON_ERROR);
                    $json['unexpected'] = true;
                    $redis->hSet($keys['state'], 'out:1:1', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingOutgoing(1),
            ],
        ];
    }

    /**
     * @return array<string, array{0: callable(\Redis, array<string, string>): void, 1: callable(RedisRepository): mixed}>
     */
    private function corruptCollectionProvider(): array
    {
        return [
            'invalid active subscription retain handling' => [
                static function (\Redis $redis, array $keys): void {
                    $field                  = 'sub:1:active/#';
                    $json                   = json_decode((string) $redis->hGet($keys['state'], $field), true, 512, JSON_THROW_ON_ERROR);
                    $json['retainHandling'] = 99;
                    $redis->hSet($keys['state'], $field, json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getSubscriptions(),
            ],
            'malformed active subscription JSON' => [
                static function (\Redis $redis, array $keys): void {
                    $redis->hSet($keys['state'], 'sub:1:active/#', '{broken');
                },
                static fn (RedisRepository $repository): mixed => $repository->getSubscriptions(),
            ],
            'invalid incoming subscription identifiers' => [
                static function (\Redis $redis, array $keys): void {
                    $json                                                     = json_decode((string) $redis->hGet($keys['state'], 'in:1:9'), true, 512, JSON_THROW_ON_ERROR);
                    $json['message']['properties']['subscriptionIdentifiers'] = ['a' => 1];
                    $redis->hSet($keys['state'], 'in:1:9', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingIncoming(9),
            ],
            'invalid incoming payload format indicator' => [
                static function (\Redis $redis, array $keys): void {
                    $json                                                    = json_decode((string) $redis->hGet($keys['state'], 'in:1:9'), true, 512, JSON_THROW_ON_ERROR);
                    $json['message']['properties']['payloadFormatIndicator'] = 7;
                    $redis->hSet($keys['state'], 'in:1:9', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingIncoming(9),
            ],
            'invalid incoming payload base64' => [
                static function (\Redis $redis, array $keys): void {
                    $json                       = json_decode((string) $redis->hGet($keys['state'], 'in:1:9'), true, 512, JSON_THROW_ON_ERROR);
                    $json['message']['payload'] = '!!!';
                    $redis->hSet($keys['state'], 'in:1:9', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingIncoming(9),
            ],
            'invalid incoming quality of service' => [
                static function (\Redis $redis, array $keys): void {
                    $json                                = json_decode((string) $redis->hGet($keys['state'], 'in:1:9'), true, 512, JSON_THROW_ON_ERROR);
                    $json['message']['qualityOfService'] = 5;
                    $redis->hSet($keys['state'], 'in:1:9', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingIncoming(9),
            ],
            'invalid session protocol family' => [
                static function (\Redis $redis, array $keys): void {
                    $json                   = json_decode((string) $redis->hGet($keys['state'], 'meta'), true, 512, JSON_THROW_ON_ERROR);
                    $json['protocolFamily'] = 'bogus';
                    $redis->hSet($keys['state'], 'meta', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getSessionMetadata(),
            ],
            'empty session metadata field' => [
                static function (\Redis $redis, array $keys): void {
                    $redis->hSet($keys['state'], 'meta', '');
                },
                static fn (RedisRepository $repository): mixed => $repository->getSessionMetadata(),
            ],
            'invalid pending packet id cursor' => [
                static function (\Redis $redis, array $keys): void {
                    $redis->hSet($keys['state'], '@packet_id_cursor', 'not-an-integer');
                },
                static fn (RedisRepository $repository): mixed => $repository->upsertSubscription(new SubscriptionRecord('x/#', 1)),
            ],
            'non numeric pending hash field' => [
                static function (\Redis $redis, array $keys): void {
                    $redis->hSet($keys['state'], 'not-a-packet-id', '{}');
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingOutgoingMessages(),
            ],
            'pending outgoing wrong key type' => [
                static function (\Redis $redis, array $keys): void {
                    $redis->del($keys['state']);
                    $redis->set($keys['state'], 'not-a-hash');
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingOutgoing(1),
            ],
            'corrupt pending outgoing sequence above safe integer' => [
                static function (\Redis $redis, array $keys): void {
                    $json             = json_decode((string) $redis->hGet($keys['state'], 'out:1:1'), true, 512, JSON_THROW_ON_ERROR);
                    $json['sequence'] = 9007199254740992;
                    $redis->hSet($keys['state'], 'out:1:1', json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getPendingOutgoing(1),
            ],
            'corrupt active subscription sequence above safe integer' => [
                static function (\Redis $redis, array $keys): void {
                    $field                  = 'sub:1:active/#';
                    $json                   = json_decode((string) $redis->hGet($keys['state'], $field), true, 512, JSON_THROW_ON_ERROR);
                    $json['sourceSequence'] = 9007199254740992;
                    $redis->hSet($keys['state'], $field, json_encode($json, JSON_THROW_ON_ERROR));
                },
                static fn (RedisRepository $repository): mixed => $repository->getSubscriptions(),
            ],
            'subscriptions wrong key type' => [
                static function (\Redis $redis, array $keys): void {
                    $redis->del($keys['state']);
                    $redis->set($keys['state'], 'not-a-hash');
                },
                static fn (RedisRepository $repository): mixed => $repository->getSubscriptions(),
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

        $keys       = $this->sessionKeys($connection);
        $pendingKey = $keys['state'] ?? null;
        $this->assertIsString($pendingKey);

        $conflicting->beforeExec = static function () use ($connection, $pendingKey): void {
            $other = new \Redis();
            $other->connect($connection->getHost(), $connection->getPort(), 1.0);
            $other->hSet($pendingKey, '@next_sequence', '5');
            $other->hSet($pendingKey, '@max_sequence', '5');
        };

        $repository->upsertSubscription(new SubscriptionRecord('contention/#', 1));

        $this->assertSame(1, $repository->countSubscriptions());
        $this->assertSame('contention/#', $repository->getSubscriptions()[0]->topicFilter);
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

        $keys       = $this->sessionKeys($connection);
        $pendingKey = $keys['state'] ?? null;
        $this->assertIsString($pendingKey);

        $conflicting->beforeExec = static function () use ($connection, $pendingKey): void {
            $other = new \Redis();
            $other->connect($connection->getHost(), $connection->getPort(), 1.0);
            $other->hSet($pendingKey, '@next_sequence', '2');
            $other->hSet($pendingKey, '@max_sequence', '2');
        };

        try {
            $repository->upsertSubscription(new SubscriptionRecord('locked/#', 1));
            $this->fail('Expected a locked repository exception after watch retry exhaustion.');
        } catch (RepositoryLockedException) {
            $this->assertSame(0, $repository->countSubscriptions());
            $this->assertSame(1, $repository->countPendingOutgoing());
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
        $pendingKey = $keys['state'] ?? null;
        $this->assertIsString($pendingKey);

        $originalCursor = $connection->hGet($pendingKey, '@packet_id_cursor');
        $originalNext   = $connection->hGet($pendingKey, '@next_sequence');
        $this->assertSame('1', $originalCursor);
        $this->assertSame('1', $originalNext);

        $invalidCounters = [
            '@packet_id_cursor' => ['-1', 'not-an-integer', '65536', '9007199254740992'],
            '@next_sequence'    => ['-1', 'not-an-integer', '9007199254740992'],
        ];
        $allocations     = [
            static fn (RedisRepository $repo): mixed => $repo->createPendingPublish('events/a', 'p', QualityOfService::AT_LEAST_ONCE, false),
            static fn (RedisRepository $repo): mixed => $repo->createPendingSubscribe([new SubscriptionRecord('events/#', 1)]),
            static fn (RedisRepository $repo): mixed => $repo->createPendingUnsubscribe(['events/#']),
        ];

        foreach ($invalidCounters as $counterField => $invalidValues) {
            foreach ($invalidValues as $invalidValue) {
                $connection->hSet($pendingKey, '@packet_id_cursor', $originalCursor);
                $connection->hSet($pendingKey, '@next_sequence', $originalNext);
                $connection->hSet($pendingKey, $counterField, $invalidValue);

                foreach ($allocations as $allocate) {
                    try {
                        $allocate($repository);
                        $this->fail(sprintf('Expected invalid counter [%s] value [%s] to be rejected.', $counterField, $invalidValue));
                    } catch (RepositoryException $exception) {
                        $this->assertStringContainsString('counters are', $exception->getMessage());
                    }

                    $rawRecord = $connection->hGet($pendingKey, 'out:1:1');
                    $this->assertIsString($rawRecord);
                    $this->assertStringContainsString('"sequence":1', $rawRecord);
                    $this->assertTrue($connection->hExists($pendingKey, 'out:1:1'));
                    $this->assertFalse($connection->hExists($pendingKey, 'out:1:2'));
                    $this->assertSame('1', $connection->hGet($pendingKey, '@pending_count'));
                }
            }
        }

        $connection->hSet($pendingKey, '@packet_id_cursor', $originalCursor);
        $connection->hSet($pendingKey, '@next_sequence', $originalNext);

        $next = $repository->createPendingPublish('after/repair', 'payload', QualityOfService::AT_LEAST_ONCE, false);
        $this->assertSame(2, $next->messageId);
        $this->assertSame(2, $next->sequence);
    }

    public function testMissingReservedCountersAreRejectedWithoutReset(): void
    {
        $repository = $this->createRepository('missing-counters-session');
        $repository->createPendingPublish('first/topic', 'one', QualityOfService::AT_LEAST_ONCE, false);
        $repository->createPendingPublish('second/topic', 'two', QualityOfService::AT_LEAST_ONCE, false);

        $connection = $this->createRedisConnection();
        $keys       = $this->sessionKeys($connection);
        $pendingKey = $keys['state'] ?? null;
        $this->assertIsString($pendingKey);
        $this->assertSame('2', $connection->hGet($pendingKey, '@packet_id_cursor'));
        $this->assertSame('2', $connection->hGet($pendingKey, '@next_sequence'));

        foreach (['@next_sequence', '@packet_id_cursor'] as $removedField) {
            $otherField = $removedField === '@next_sequence' ? '@packet_id_cursor' : '@next_sequence';
            $otherValue = $connection->hGet($pendingKey, $otherField);

            $connection->hDel($pendingKey, $removedField);

            foreach ([
                static fn (RedisRepository $repo): mixed => $repo->countPendingOutgoing(),
                static fn (RedisRepository $repo): mixed => $repo->getPendingOutgoingMessages(),
                static fn (RedisRepository $repo): mixed => $repo->createPendingPublish('blocked/topic', 'x', QualityOfService::AT_LEAST_ONCE, false),
            ] as $operation) {
                try {
                    $operation($repository);
                    $this->fail(sprintf('Expected missing reserved counter [%s] to be rejected.', $removedField));
                } catch (RepositoryException $exception) {
                    $this->assertStringContainsString('counters are', $exception->getMessage());
                }
            }

            $this->assertSame($otherValue, $connection->hGet($pendingKey, $otherField));
            $this->assertFalse($connection->hExists($pendingKey, $removedField));

            $connection->hSet($pendingKey, $removedField, '2');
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
        $pendingKey = $keys['state'] ?? null;
        $this->assertIsString($pendingKey);

        $connection->hSet($pendingKey, '@next_sequence', '100000000000000');
        $connection->hSet($pendingKey, '@max_sequence', '100000000000000');

        $record = $repository->createPendingPublish('large/topic', 'payload', QualityOfService::AT_LEAST_ONCE, false);
        $this->assertSame(100000000000001, $record->sequence);
        $this->assertSame('100000000000001', $connection->hGet($pendingKey, '@next_sequence'));
        $this->assertSame(100000000000001, $repository->getPendingOutgoing($record->messageId)?->sequence);

        $next = $repository->createPendingPublish('large/topic-2', 'payload', QualityOfService::AT_LEAST_ONCE, false);
        $this->assertSame(100000000000002, $next->sequence);
        $this->assertSame('100000000000002', $connection->hGet($pendingKey, '@next_sequence'));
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
        $pendingKey = $keys['state'] ?? null;
        $this->assertIsString($pendingKey);
        $connection->hSet($pendingKey, '@next_sequence', $maximum);
        $connection->hSet($pendingKey, '@max_sequence', $maximum);

        try {
            $repository->markOutgoingPublishReceived($publish->messageId, $this->utc(21));
            $this->fail('Expected PUBREC sequence overflow to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('sequence counter is out of range', $exception->getMessage());
        }

        $this->assertSame(OutgoingState::AWAITING_PUBREC, $repository->getPendingOutgoing($publish->messageId)?->state);
        $this->assertSame($maximum, $connection->hGet($pendingKey, '@next_sequence'));
    }

    public function testMaximumSafeSequenceRejectsSubAckSequenceAdvance(): void
    {
        $maximum = (string) 9007199254740991;

        $repository = $this->createRepository('max-sequence-suback');
        $subscribe  = $repository->createPendingSubscribe([new SubscriptionRecord('events/#', 1)]);

        $connection = $this->createRedisConnection();
        $keys       = $this->sessionKeys($connection);
        $pendingKey = $keys['state'] ?? null;
        $this->assertIsString($pendingKey);
        $connection->hSet($pendingKey, '@next_sequence', $maximum);
        $connection->hSet($pendingKey, '@max_sequence', $maximum);

        try {
            $repository->completeSubscribe($subscribe->messageId, [new SubscriptionRecord('events/#', 1)]);
            $this->fail('Expected SUBACK sequence overflow to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('sequence counter is out of range', $exception->getMessage());
        }

        $this->assertNotNull($repository->getPendingOutgoing($subscribe->messageId));
        $this->assertSame(0, $repository->countSubscriptions());
        $this->assertSame($maximum, $connection->hGet($pendingKey, '@next_sequence'));
    }

    public function testMaximumSafeSequenceRejectsSubscriptionUpsertAndAllocation(): void
    {
        $maximum = (string) 9007199254740991;

        $repository = $this->createRepository('max-sequence-upsert-and-allocation');
        $repository->createPendingPublish('events/seed', 'payload', QualityOfService::AT_LEAST_ONCE, false);

        $connection = $this->createRedisConnection();
        $keys       = $this->sessionKeys($connection);
        $pendingKey = $keys['state'] ?? null;
        $this->assertIsString($pendingKey);
        $connection->hSet($pendingKey, '@next_sequence', $maximum);
        $connection->hSet($pendingKey, '@max_sequence', $maximum);

        try {
            $repository->upsertSubscription(new SubscriptionRecord('events/#', 1));
            $this->fail('Expected subscription sequence overflow to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('sequence counter is out of range', $exception->getMessage());
        }

        $this->assertSame(0, $repository->countSubscriptions());
        $this->assertSame(1, $repository->countPendingOutgoing());
        $this->assertSame($maximum, $connection->hGet($pendingKey, '@next_sequence'));

        foreach ([
            static fn (RedisRepository $repo): mixed => $repo->createPendingPublish('overflow/a', 'x', QualityOfService::AT_LEAST_ONCE, false),
            static fn (RedisRepository $repo): mixed => $repo->createPendingSubscribe([new SubscriptionRecord('overflow/#', 1)]),
            static fn (RedisRepository $repo): mixed => $repo->createPendingUnsubscribe(['overflow/#']),
        ] as $allocate) {
            try {
                $allocate($repository);
                $this->fail('Expected allocation at the maximum safe sequence to be rejected.');
            } catch (RepositoryException $exception) {
                $this->assertStringContainsString('counters are invalid', $exception->getMessage());
            }

            $this->assertSame(1, $repository->countPendingOutgoing());
            $this->assertSame($maximum, $connection->hGet($pendingKey, '@next_sequence'));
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
        $connection->hSet($stateKey, '@next_sequence', '0');

        try {
            $repository->createPendingPublish('events/two', 'payload', QualityOfService::AT_LEAST_ONCE, false);
            $this->fail('Expected a stale sequence counter to be rejected before duplicate sequence insertion.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('counters are', $exception->getMessage());
        }

        $this->assertSame('0', $connection->hGet($stateKey, '@next_sequence'));
        $this->assertSame('1', $connection->hGet($stateKey, '@max_sequence'));
        $this->assertTrue($connection->hExists($stateKey, 'out:1:1'));
        $this->assertFalse($connection->hExists($stateKey, 'out:1:2'));

        try {
            $repository->upsertSubscription(new SubscriptionRecord('events/#', 1));
            $this->fail('Expected subscription advancement with a stale sequence counter to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('counters are inconsistent', $exception->getMessage());
        }

        $this->assertSame('0', $connection->hGet($stateKey, '@next_sequence'));
        $this->assertFalse($connection->hExists($stateKey, 'sub:1:events/#'));

        $connection->hSet($stateKey, '@next_sequence', '1');
        $this->assertSame(1, $repository->countPendingOutgoing());
    }

    public function testRemovingLastRecordWithMissingCountersCannotResetState(): void
    {
        $repository = $this->createRepository('missing-counter-remove-session');
        $repository->createPendingUnsubscribe(['events/#']);

        $connection = $this->createRedisConnection();
        $keys       = $this->sessionKeys($connection);
        $stateKey   = $keys['state'] ?? null;
        $this->assertIsString($stateKey);
        $this->assertSame('1', $connection->hGet($stateKey, '@pending_count'));

        $connection->hDel($stateKey, '@next_sequence', '@packet_id_cursor');

        foreach ([
            static fn (RedisRepository $repo): mixed => $repo->removePendingOutgoing(1),
            static fn (RedisRepository $repo): mixed => $repo->completeUnsubscribe(1),
        ] as $operation) {
            try {
                $operation($repository);
                $this->fail('Expected missing counters to reject destructive pending record removal.');
            } catch (RepositoryException $exception) {
                $this->assertStringContainsString('counters are', $exception->getMessage());
            }
        }

        $this->assertTrue($connection->hExists($stateKey, 'out:1:1'));
        $this->assertSame('1', $connection->hGet($stateKey, '@pending_count'));
        $this->assertFalse($connection->hExists($stateKey, '@next_sequence'));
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

    public function testPendingCountMirrorMismatchIsRejectedBeforeMutation(): void
    {
        $repository = $this->createRepository('count-mirror-session');
        $repository->createPendingPublish('events/one', 'payload', QualityOfService::AT_LEAST_ONCE, false);

        $connection = $this->createRedisConnection();
        $keys       = $this->sessionKeys($connection);
        $stateKey   = $keys['state'] ?? null;
        $this->assertIsString($stateKey);
        $this->assertSame('1', $connection->hGet($stateKey, '@pending_count'));
        $this->assertSame('1', $connection->hGet($stateKey, '@pending_count_check'));

        $connection->hSet($stateKey, '@pending_count', '0');

        try {
            $repository->createPendingPublish('events/two', 'payload', QualityOfService::AT_LEAST_ONCE, false);
            $this->fail('Expected a corrupt pending count mirror to be rejected before allocation.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('counters are', $exception->getMessage());
        }

        $this->assertFalse($connection->hExists($stateKey, 'out:1:2'));
        $this->assertSame('1', $connection->hGet($stateKey, '@pending_count_check'));
        $this->assertTrue($connection->hExists($stateKey, 'out:1:1'));

        $connection->hSet($stateKey, '@pending_count', '0');
        $connection->hSet($stateKey, '@pending_count_check', '0');
        $connection->hSet($stateKey, '@next_sequence', '0');
        $connection->hSet($stateKey, '@max_sequence', '0');

        try {
            $repository->createPendingPublish('events/three', 'payload', QualityOfService::AT_LEAST_ONCE, false);
            $this->fail('Expected simultaneously zeroed mirrors with a live record to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('counters are', $exception->getMessage());
        }

        $this->assertTrue($connection->hExists($stateKey, 'out:1:1'));
        $this->assertFalse($connection->hExists($stateKey, 'out:1:2'));
        $this->assertFalse($connection->hExists($stateKey, 'out:1:3'));
    }

    public function testCompletedFlowsReclaimObsoleteStateFields(): void
    {
        $repository = $this->createRepository('cleanup-session');
        $connection = $this->createRedisConnection();
        $keys       = $this->sessionKeys($connection);
        $stateKey   = $keys['state'] ?? null;

        $subscribe = $repository->createPendingSubscribe([new SubscriptionRecord('events/#', 1)]);
        $repository->completeSubscribe($subscribe->messageId, [new SubscriptionRecord('events/#', 1)]);

        if ($stateKey === null) {
            $keys     = $this->sessionKeys($connection);
            $stateKey = $keys['state'] ?? null;
        }

        $this->assertIsString($stateKey);
        $this->assertFalse($connection->hExists($stateKey, 'out:1:1'));
        $this->assertTrue($connection->hExists($stateKey, 'sub:1:events/#'));

        $unsubscribe = $repository->createPendingUnsubscribe(['events/#']);
        $repository->completeUnsubscribe($unsubscribe->messageId);

        $this->assertFalse($connection->hExists($stateKey, 'sub:1:events/#'));

        $repository->createPendingPublish('events/keep', 'payload', QualityOfService::AT_LEAST_ONCE, false);
        $repository->discardSessionState(false);

        $remainingFields = array_keys($connection->hGetAll($stateKey));
        foreach ($remainingFields as $field) {
            $this->assertStringStartsNotWith('out:', (string) $field);
            $this->assertStringStartsNotWith('in:', (string) $field);
            $this->assertStringStartsNotWith('sub:', (string) $field);
        }
    }

    public function testMissingMetadataWithExistingStateCannotBindNewDescriptor(): void
    {
        $repository = $this->createRepository('missing-meta-session');
        $repository->createPendingPublish('events/one', 'payload', QualityOfService::AT_LEAST_ONCE, false);

        $connection = $this->createRedisConnection();
        $keys       = $this->sessionKeys($connection);
        $stateKey   = $keys['state'] ?? null;
        $this->assertIsString($stateKey);

        // Even when every counter and mirror is consistently zeroed, live records make the session non-empty.
        $connection->hSet($stateKey, '@packet_id_cursor', '0');
        $connection->hSet($stateKey, '@next_sequence', '0');
        $connection->hSet($stateKey, '@max_sequence', '0');
        $connection->hSet($stateKey, '@pending_count', '0');
        $connection->hSet($stateKey, '@pending_count_check', '0');

        try {
            $repository->initializeSession($this->descriptor());
            $this->fail('Expected missing metadata alongside session state to be rejected on initialize.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('metadata is missing', $exception->getMessage());
        }

        try {
            $repository->saveSessionMetadata(new \PhpMqtt\Client\Persistence\SessionMetadata($this->descriptor()));
            $this->fail('Expected missing metadata alongside session state to be rejected on save.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('metadata is missing', $exception->getMessage());
        }

        $this->assertFalse($connection->hExists($stateKey, 'meta'));
        $this->assertTrue($connection->hExists($stateKey, 'out:1:1'));
    }

    public function testSameHashLengthTombstoneCorruptionIsRejectedBeforeAllocation(): void
    {
        $repository = $this->createRepository('same-hlen-tombstone-session');
        $repository->createPendingPublish('events/one', 'payload', QualityOfService::AT_LEAST_ONCE, false);

        $connection = $this->createRedisConnection();
        $keys       = $this->sessionKeys($connection);
        $stateKey   = $keys['state'] ?? null;
        $this->assertIsString($stateKey);

        $connection->hSet($stateKey, 'out:1:1', '');

        try {
            $repository->createPendingPublish('events/two', 'payload', QualityOfService::AT_LEAST_ONCE, false);
            $this->fail('Expected an empty record tombstone with unchanged HLEN/counters to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('counters are', $exception->getMessage());
        }

        $this->assertFalse($connection->hExists($stateKey, 'out:1:2'));
        $this->assertSame('1', $connection->hGet($stateKey, '@pending_count'));
    }

    public function testLowerSequenceMirrorsAreRejectedAcrossCollections(): void
    {
        $repository = $this->createRepository('lower-sequence-mirrors-session');
        $repository->upsertSubscription(new SubscriptionRecord('events/#', 1));
        $repository->createPendingPublish('events/one', 'payload', QualityOfService::AT_LEAST_ONCE, false);

        $connection = $this->createRedisConnection();
        $keys       = $this->sessionKeys($connection);
        $stateKey   = $keys['state'] ?? null;
        $this->assertIsString($stateKey);
        $this->assertSame('2', $connection->hGet($stateKey, '@next_sequence'));

        $connection->hSet($stateKey, '@next_sequence', '1');
        $connection->hSet($stateKey, '@max_sequence', '1');

        try {
            $repository->createPendingPublish('events/two', 'payload', QualityOfService::AT_LEAST_ONCE, false);
            $this->fail('Expected lowered sequence mirrors with live sequence indices to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('counters are', $exception->getMessage());
        }

        $this->assertFalse($connection->hExists($stateKey, 'out:1:2'));

        $connection->hSet($stateKey, '@next_sequence', '0');
        $connection->hSet($stateKey, '@max_sequence', '0');

        try {
            $repository->upsertSubscription(new SubscriptionRecord('events/other/#', 1));
            $this->fail('Expected subscription advancement with lowered sequence mirrors to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('sequence index', $exception->getMessage());
        }

        $this->assertFalse($connection->hExists($stateKey, 'sub:1:events/other/#'));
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
            $repository   = new RedisRepository($disconnected, 'session', $this->keyPrefix);
            $this->assertInstanceOf(RedisRepository::class, $repository);
            $this->fail('Expected a disconnected Redis client to be rejected.');
        } catch (RepositoryException $exception) {
            $this->assertStringContainsString('Redis repository storage error', $exception->getMessage());
        }
    }
}
