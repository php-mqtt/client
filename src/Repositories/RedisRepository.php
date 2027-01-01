<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Repositories;

use DateTimeImmutable;
use PhpMqtt\Client\Contracts\Repository;
use PhpMqtt\Client\Exceptions\RepositoryException;
use PhpMqtt\Client\Exceptions\RepositorySessionMismatchException;
use PhpMqtt\Client\Persistence\OutgoingKind;
use PhpMqtt\Client\Persistence\OutgoingState;
use PhpMqtt\Client\Persistence\PendingIncomingPublish;
use PhpMqtt\Client\Persistence\PendingOutgoing;
use PhpMqtt\Client\Persistence\PendingPublish;
use PhpMqtt\Client\Persistence\PendingSubscribe;
use PhpMqtt\Client\Persistence\PendingUnsubscribe;
use PhpMqtt\Client\Persistence\SessionDescriptor;
use PhpMqtt\Client\Persistence\SessionMetadata;
use PhpMqtt\Client\Persistence\SubscriptionRecord;
use PhpMqtt\Client\Persistence\UtcTime;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\Repositories\Redis\RedisConnection;
use PhpMqtt\Client\Repositories\Redis\RedisPacketIdAllocator;
use PhpMqtt\Client\Repositories\Redis\RedisRecordCodec;
use PhpMqtt\Client\Repositories\Redis\RedisSchema;
use PhpMqtt\Client\UserProperty;

/**
 * Redis implementation of the durable wire-state repository contract.
 *
 * A repository instance is bound to exactly one logical session namespace (`$sessionId`) and one
 * configurable Redis key prefix. Every session key shares a hash tag derived from the namespace so
 * optimistic transactions stay in a single Redis Cluster slot.
 *
 * Durable state is stored in simple per-collection keys:
 *
 * - `meta`: encoded session metadata string
 * - `state`: hash containing only `packet_id_cursor` and `next_sequence`
 * - `outgoing`: hash mapping decimal packet identifiers to pending-outgoing records
 * - `incoming`: hash mapping decimal packet identifiers to pending-incoming records
 * - `subscriptions`: hash mapping topic filters to active subscription records
 * - `sequences`: sorted set of live sequence numbers for outgoing records, PUBREC transitions and active subscriptions
 *
 * Packet identifier and sequence allocation uses one small Lua script; all other transitions use
 * WATCH/MULTI/EXEC transactions with prevalidated key types and atomic HSET/HDEL/DEL operations.
 * Stored records are explicit JSON documents with base64 binary fields and UTC microsecond
 * timestamps. Malformed records, malformed counters and unexpected Redis key types raise
 * {@see RepositoryException} subclasses. Repository keys are owned exclusively by this repository;
 * out-of-band value corruption is detected when the affected record or collection is read.
 *
 * Requires the optional `redis` PHP extension (`ext-redis`) and an injected connected `\Redis`
 * client. Merely autoloading the class never requires the extension; constructing the repository
 * checks for it and fails with a clear {@see RepositoryException} when it is missing or the injected
 * connection is invalid.
 *
 * @package PhpMqtt\Client\Repositories
 */
final class RedisRepository implements Repository // NOSONAR: cohesive Repository implementation.
{
    public const SCHEMA_VERSION = RedisSchema::VERSION;

    public const DEFAULT_KEY_PREFIX = 'php-mqtt:repository:';

    public const DEFAULT_WATCH_RETRIES = 50;

    public const DEFAULT_RETRY_DELAY_MS = 10;

    private const MAX_PACKET_IDENTIFIER = 65535;

    private const MAX_LUA_SAFE_INTEGER = 9007199254740991;

    private const SUFFIX_SCHEMA = 'schema';

    private const SUFFIX_META = 'meta';

    private const SUFFIX_STATE = 'state';

    private const SUFFIX_OUTGOING = 'outgoing';

    private const SUFFIX_INCOMING = 'incoming';

    private const SUFFIX_SUBSCRIPTIONS = 'subscriptions';

    private const SUFFIX_SEQUENCES = 'sequences';

    private const FIELD_PACKET_ID_CURSOR = 'packet_id_cursor';

    private const FIELD_NEXT_SEQUENCE = 'next_sequence';

    private const CORRUPT_PREFIX = 'Corrupt Redis repository data: ';

    private const CORRUPT_UNEXPECTED_KEY_TYPE = 'key [%s] has unexpected Redis type [%s].';

    private const CORRUPT_MISSING_COUNTERS = 'pending outgoing state exists without repository counters.';

    private const CORRUPT_MISSING_LIVE_SEQUENCE = 'live outgoing sequence is missing from the sequence set.';

    private const CORRUPT_STALE_SEQUENCE = 'repository sequence counter is stale.';

    private const CORRUPT_MISSING_SUBSCRIPTION_SEQUENCES = 'active subscriptions exist without live sequences.';

    private RedisConnection $redis;

    private RedisRecordCodec $codec;

    private RedisPacketIdAllocator $allocator;

    private string $sessionId;

    private string $keyPrefix;

    private string $schemaKey;

    private string $metaKey;

    private string $stateKey;

    private string $outgoingKey;

    private string $incomingKey;

    private string $subscriptionsKey;

    private string $sequencesKey;

    /**
     * Creates a new Redis repository bound to one logical session namespace.
     *
     * The injected client must be a connected `\Redis` instance from the `ext-redis` extension. The
     * repository does not create its own connection. `$keyPrefix` is used verbatim in front of every
     * key and allows multiple independent repositories/sessions to share one Redis database.
     *
     * @param \Redis $connection A connected Redis client instance.
     *
     * @throws RepositoryException When the `redis` extension is unavailable, the injected client is
     *                             invalid or the schema cannot be initialized.
     * @throws \InvalidArgumentException When the session namespace, key prefix or retry configuration is invalid.
     */
    public function __construct(
        object $connection,
        string $sessionId,
        string $keyPrefix = self::DEFAULT_KEY_PREFIX,
        int $watchRetries = self::DEFAULT_WATCH_RETRIES,
        int $retryDelayMs = self::DEFAULT_RETRY_DELAY_MS,
    )
    {
        if (trim($sessionId) === '') {
            throw new \InvalidArgumentException('The Redis repository session namespace must be a non-empty string.');
        }

        if ($keyPrefix === '') {
            throw new \InvalidArgumentException('The Redis repository key prefix must be a non-empty string.');
        }

        if ($watchRetries < 0) {
            throw new \InvalidArgumentException('The Redis repository watch retry count must not be negative.');
        }

        if ($retryDelayMs < 0) {
            throw new \InvalidArgumentException('The Redis repository retry delay must not be negative.');
        }

        $this->redis     = new RedisConnection($connection, $watchRetries, $retryDelayMs);
        $this->codec     = new RedisRecordCodec();
        $this->sessionId = $sessionId;
        $this->keyPrefix = $keyPrefix;

        $sessionBase            = $keyPrefix . '{' . hash('sha256', $sessionId) . '}';
        $this->schemaKey        = $keyPrefix . self::SUFFIX_SCHEMA;
        $this->metaKey          = $sessionBase . ':' . self::SUFFIX_META;
        $this->stateKey         = $sessionBase . ':' . self::SUFFIX_STATE;
        $this->outgoingKey      = $sessionBase . ':' . self::SUFFIX_OUTGOING;
        $this->incomingKey      = $sessionBase . ':' . self::SUFFIX_INCOMING;
        $this->subscriptionsKey = $sessionBase . ':' . self::SUFFIX_SUBSCRIPTIONS;
        $this->sequencesKey     = $sessionBase . ':' . self::SUFFIX_SEQUENCES;

        $this->allocator = new RedisPacketIdAllocator(
            $this->redis,
            $this->codec,
            $this->outgoingKey,
            $this->stateKey,
            $this->subscriptionsKey,
            $this->sequencesKey
        );

        $schema = new RedisSchema($this->redis, $this->codec, $this->keyPrefix, $this->schemaKey);
        $schema->initialize();
    }

    /**
     * Named constructor creating a repository for an existing Redis client connection.
     *
     * @param \Redis $connection A connected Redis client instance.
     *
     * @throws RepositoryException
     */
    public static function create(
        object $connection,
        string $sessionId,
        string $keyPrefix = self::DEFAULT_KEY_PREFIX,
        int $watchRetries = self::DEFAULT_WATCH_RETRIES,
        int $retryDelayMs = self::DEFAULT_RETRY_DELAY_MS,
    ): self
    {
        return new self(
            connection: $connection,
            sessionId: $sessionId,
            keyPrefix: $keyPrefix,
            watchRetries: $watchRetries,
            retryDelayMs: $retryDelayMs
        );
    }

    /**
     * Returns the session namespace this repository is scoped to.
     */
    public function getSessionId(): string
    {
        return $this->sessionId;
    }

    /**
     * Returns the Redis key prefix used by this repository.
     */
    public function getKeyPrefix(): string
    {
        return $this->keyPrefix;
    }

    /**
     * {@inheritDoc}
     */
    public function initializeSession(SessionDescriptor $descriptor): SessionMetadata
    {
        return $this->redis->transaction(
            [$this->metaKey, $this->stateKey, $this->outgoingKey, $this->incomingKey, $this->subscriptionsKey, $this->sequencesKey],
            function () use ($descriptor): array {
                $existing = $this->readSessionMetadata();

                if ($existing !== null) {
                    if (!$existing->descriptor->equals($descriptor)) {
                        throw new RepositorySessionMismatchException($existing->descriptor, $descriptor);
                    }

                    return [$existing, null];
                }

                if (!$this->hasEmptySessionState()) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . 'session metadata is missing while session state exists.');
                }

                $metadata = new SessionMetadata($descriptor);
                $encoded  = $this->codec->encodeSessionMetadata($metadata);

                return [$metadata, function (object $connection) use ($encoded): void {
                    $connection->set($this->metaKey, $encoded);
                },];
            }
        );
    }

    /**
     * {@inheritDoc}
     */
    public function getSessionMetadata(): ?SessionMetadata
    {
        return $this->readSessionMetadata();
    }

    /**
     * {@inheritDoc}
     */
    public function saveSessionMetadata(SessionMetadata $metadata): void
    {
        $this->redis->transaction(
            [$this->metaKey, $this->stateKey, $this->outgoingKey, $this->incomingKey, $this->subscriptionsKey, $this->sequencesKey],
            function () use ($metadata): array {
                $existing = $this->readSessionMetadata();

                if ($existing === null && !$this->hasEmptySessionState()) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . 'session metadata is missing while session state exists.');
                }

                if ($existing !== null && !$existing->descriptor->equals($metadata->descriptor)) {
                    $current     = $existing->descriptor;
                    $next        = $metadata->descriptor;
                    $sameBinding = $current->protocolFamily === $next->protocolFamily
                        && $current->protocolVersion === $next->protocolVersion
                        && $current->serverIdentity === $next->serverIdentity;

                    // MQTT 5 brokers may assign a client identifier during CONNECT. Allow only that
                    // narrow descriptor update, and only while no session-scoped state exists.
                    if (!$sameBinding || !$this->hasEmptySessionState()) {
                        throw new RepositorySessionMismatchException($current, $next);
                    }
                }

                $encoded = $this->codec->encodeSessionMetadata($metadata);

                return [null, function (object $connection) use ($encoded): void {
                    $connection->set($this->metaKey, $encoded);
                },];
            }
        );
    }

    /**
     * {@inheritDoc}
     */
    public function reset(): void
    {
        $this->redis->deleteKeys([
            $this->metaKey,
            $this->stateKey,
            $this->outgoingKey,
            $this->incomingKey,
            $this->subscriptionsKey,
            $this->sequencesKey,
        ]);
    }

    /**
     * {@inheritDoc}
     */
    public function discardSessionState(bool $keepSubscriptions, array $removeTopicFilters = []): void
    {
        foreach ($removeTopicFilters as $topicFilter) {
            if (!is_string($topicFilter)) {
                throw new \InvalidArgumentException('The topic filters to remove must be strings.');
            }
        }

        $this->redis->transaction(
            [$this->stateKey, $this->outgoingKey, $this->incomingKey, $this->subscriptionsKey, $this->sequencesKey],
            function () use ($keepSubscriptions, $removeTopicFilters): array {
                $state = $this->readStateCore();

                foreach ([$this->outgoingKey, $this->incomingKey, $this->subscriptionsKey] as $key) {
                    $this->redis->assertHashOrMissing($key);
                }

                $this->redis->assertSequenceIndexOrMissing($this->sequencesKey);

                $hasData = $state['exists'] && ($state['cursor'] !== 0 || $state['nextSequence'] !== 0);

                foreach ([$this->outgoingKey, $this->incomingKey, $this->subscriptionsKey] as $key) {
                    if ($this->redis->hashLength($key) > 0) {
                        $hasData = true;
                    }
                }

                if ($this->redis->sequenceCount($this->sequencesKey) > 0) {
                    $hasData = true;
                }

                if (!$hasData) {
                    return [null, null];
                }

                $remaining = [];

                if ($keepSubscriptions) {
                    $raw       = $this->redis->hGetAllValues($this->subscriptionsKey);
                    $decoded   = $this->decodeSubscriptions($raw);
                    $remaining = array_values(array_filter(
                        $decoded,
                        static fn (array $entry): bool => !in_array($entry['record']->topicFilter, $removeTopicFilters, true)
                    ));
                }

                $encodedSubscriptions = [];
                $sequence             = 0;

                foreach ($remaining as $entry) {
                    $sequence++;
                    $encodedSubscriptions[$entry['record']->topicFilter] = $this->codec->encodeActiveSubscription(
                        $entry['record'],
                        $sequence,
                        null,
                        false
                    );
                }

                $nextSequence = count($remaining);

                return [null, function (object $connection) use ($encodedSubscriptions, $nextSequence): void {
                    $connection->del($this->outgoingKey);
                    $connection->del($this->incomingKey);
                    $connection->del($this->subscriptionsKey);
                    $connection->del($this->sequencesKey);

                    if ($encodedSubscriptions !== []) {
                        $connection->hMset($this->subscriptionsKey, $encodedSubscriptions);
                    }

                    for ($sequence = 1; $sequence <= $nextSequence; $sequence++) {
                        $connection->zAdd($this->sequencesKey, $sequence, (string) $sequence);
                    }

                    $connection->hMset($this->stateKey, [
                        self::FIELD_PACKET_ID_CURSOR => '0',
                        self::FIELD_NEXT_SEQUENCE    => (string) $nextSequence,
                    ]);
                },];
            }
        );
    }

    /**
     * {@inheritDoc}
     */
    public function clearPendingIncoming(): void
    {
        $this->redis->transaction([$this->incomingKey], function (): array {
            $type = $this->redis->keyType($this->incomingKey);

            if ($type !== 'none' && $type !== 'hash') {
                throw new RepositoryException(sprintf(
                    self::CORRUPT_PREFIX . self::CORRUPT_UNEXPECTED_KEY_TYPE,
                    $this->incomingKey,
                    $type
                ));
            }

            if ($type === 'none') {
                return [null, null];
            }

            return [null, function (object $connection): void {
                $connection->del($this->incomingKey);
            },];
        });
    }

    /**
     * {@inheritDoc}
     */
    public function createPendingPublish(
        string $topicName,
        string $payload,
        int $qualityOfService,
        bool $retain,
        ?PublishOptions $publishOptions = null,
        ?DateTimeImmutable $expiresAt = null,
    ): PendingPublish
    {
        $this->codec->validateQualityOfService($qualityOfService, 'A pending PUBLISH');

        $template = new PendingPublish(
            messageId: 0,
            state: OutgoingState::QUEUED,
            sequence: 0,
            sendAttempts: 0,
            lastSentAt: null,
            pubRecSequence: null,
            topicName: $topicName,
            payload: $payload,
            qualityOfService: $qualityOfService,
            retain: $retain,
            publishOptions: $publishOptions,
            expiresAt: $expiresAt
        );

        [$messageId, $sequence] = $this->allocator->allocate($template);

        return new PendingPublish(
            messageId: $messageId,
            state: OutgoingState::QUEUED,
            sequence: $sequence,
            sendAttempts: 0,
            lastSentAt: null,
            pubRecSequence: null,
            topicName: $topicName,
            payload: $payload,
            qualityOfService: $qualityOfService,
            retain: $retain,
            publishOptions: $publishOptions,
            expiresAt: $expiresAt
        );
    }

    /**
     * {@inheritDoc}
     */
    public function createPendingSubscribe(array $subscriptions): PendingSubscribe
    {
        $records = [];

        foreach ($subscriptions as $subscription) {
            $records[] = $this->codec->validateSubscriptionRecord($subscription, 'A pending SUBSCRIBE');
        }

        $template = new PendingSubscribe(
            messageId: 0,
            state: OutgoingState::QUEUED,
            sequence: 0,
            sendAttempts: 0,
            lastSentAt: null,
            subscriptions: $records
        );

        [$messageId, $sequence] = $this->allocator->allocate($template);

        return new PendingSubscribe(
            messageId: $messageId,
            state: OutgoingState::QUEUED,
            sequence: $sequence,
            sendAttempts: 0,
            lastSentAt: null,
            subscriptions: $records
        );
    }

    /**
     * {@inheritDoc}
     */
    public function createPendingUnsubscribe(array $topicFilters, array $userProperties = []): PendingUnsubscribe
    {
        $filters  = [];
        $property = [];

        foreach ($topicFilters as $topicFilter) {
            if (!is_string($topicFilter)) {
                throw new \InvalidArgumentException('A pending UNSUBSCRIBE may only contain string topic filters.');
            }

            $filters[] = $topicFilter;
        }

        foreach ($userProperties as $userProperty) {
            if (!$userProperty instanceof UserProperty) {
                throw new \InvalidArgumentException('A pending UNSUBSCRIBE may only contain UserProperty instances.');
            }

            $property[] = $userProperty;
        }

        $template = new PendingUnsubscribe(
            messageId: 0,
            state: OutgoingState::QUEUED,
            sequence: 0,
            sendAttempts: 0,
            lastSentAt: null,
            topicFilters: $filters,
            userProperties: $property
        );

        [$messageId, $sequence] = $this->allocator->allocate($template);

        return new PendingUnsubscribe(
            messageId: $messageId,
            state: OutgoingState::QUEUED,
            sequence: $sequence,
            sendAttempts: 0,
            lastSentAt: null,
            topicFilters: $filters,
            userProperties: $property
        );
    }

    /**
     * {@inheritDoc}
     */
    public function getPendingOutgoing(int $messageId): ?PendingOutgoing
    {
        if ($messageId < 1 || $messageId > self::MAX_PACKET_IDENTIFIER) {
            return null;
        }

        $json = $this->redis->hGetValue($this->outgoingKey, (string) $messageId);

        return $json === null ? null : $this->codec->decodePendingOutgoing($json, $messageId);
    }

    /**
     * {@inheritDoc}
     */
    public function getPendingOutgoingMessages(): array
    {
        $raw = $this->redis->hGetAllValues($this->outgoingKey);

        if ($raw === []) {
            return [];
        }

        $state = $this->readStateCore();

        if (!$state['exists']) {
            throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_MISSING_COUNTERS);
        }

        if ($this->redis->sequenceCount($this->sequencesKey) === 0) {
            throw new RepositoryException(self::CORRUPT_PREFIX . 'pending outgoing records exist without live sequences.');
        }

        $records   = [];
        $sequences = [];

        foreach ($raw as $field => $json) {
            $field = (string) $field;

            if (preg_match('/^[1-9][0-9]*$/D', $field) !== 1) {
                throw new RepositoryException(sprintf(self::CORRUPT_PREFIX . 'invalid pending outgoing field [%s].', $field));
            }

            $messageId = (int) $field;

            if ($messageId < 1 || $messageId > self::MAX_PACKET_IDENTIFIER || (string) $messageId !== $field) {
                throw new RepositoryException(sprintf(self::CORRUPT_PREFIX . 'invalid pending outgoing field [%s].', $field));
            }

            $record = $this->codec->decodePendingOutgoing($json, $messageId);

            foreach ([$record->sequence, $record->pubRecSequence] as $sequence) {
                if ($sequence === null) {
                    continue;
                }

                if (isset($sequences[$sequence])) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . 'duplicate pending outgoing sequence.');
                }

                $sequences[$sequence] = true;
            }

            $records[] = $record;
        }

        usort($records, static function (PendingOutgoing $left, PendingOutgoing $right): int {
            $comparison = $left->sequence <=> $right->sequence;

            return $comparison !== 0 ? $comparison : $left->messageId <=> $right->messageId;
        });

        return $records;
    }

    /**
     * {@inheritDoc}
     */
    public function getPendingOutgoingLastSentBefore(DateTimeImmutable $cutoff): array
    {
        $cutoffMicroseconds = UtcTime::fromDateTimeImmutable($cutoff)->toMicroseconds();
        $records            = [];

        foreach ($this->getPendingOutgoingMessages() as $record) {
            if ($record->lastSentAt === null) {
                continue;
            }

            if (UtcTime::fromDateTimeImmutable($record->lastSentAt)->toMicroseconds() <= $cutoffMicroseconds) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /**
     * {@inheritDoc}
     */
    public function recordOutgoingTransmission(int $messageId, DateTimeImmutable $at): ?PendingOutgoing
    {
        return $this->redis->transaction([$this->outgoingKey, $this->stateKey], function () use ($messageId, $at): array {
            $json = $this->redis->hGetValue($this->outgoingKey, (string) $messageId);

            if ($json === null) {
                return [null, null];
            }

            $state = $this->readStateCore();

            if (!$state['exists']) {
                throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_MISSING_COUNTERS);
            }

            $record         = $this->codec->decodePendingOutgoing($json, $messageId);
            $newState       = $record->state;
            $pubRecSequence = $record->pubRecSequence;

            if ($record->kind === OutgoingKind::PUBLISH) {
                if ($record->state === OutgoingState::QUEUED) {
                    $newState = $record instanceof PendingPublish && $record->qualityOfService === 2
                        ? OutgoingState::AWAITING_PUBREC
                        : OutgoingState::AWAITING_ACK;
                }
            } elseif ($record->state === OutgoingState::QUEUED) {
                $newState = OutgoingState::AWAITING_ACK;
            }

            $updated = $record->transition($newState, $record->sendAttempts + 1, $at, $pubRecSequence);
            $encoded = $this->codec->encodePendingOutgoing($updated);

            return [$updated, function (object $connection) use ($messageId, $encoded): void {
                $connection->hSet($this->outgoingKey, (string) $messageId, $encoded);
            },];
        });
    }

    /**
     * {@inheritDoc}
     */
    public function markOutgoingPublishReceived(int $messageId, DateTimeImmutable $at): ?PendingPublish
    {
        return $this->redis->transaction(
            [$this->outgoingKey, $this->stateKey, $this->sequencesKey],
            function () use ($messageId): array {
                $json = $this->redis->hGetValue($this->outgoingKey, (string) $messageId);

                if ($json === null) {
                    return [null, null];
                }

                $record = $this->codec->decodePendingOutgoing($json, $messageId);

                if (!$record instanceof PendingPublish || $record->qualityOfService !== 2) {
                    return [null, null];
                }

                if ($record->state === OutgoingState::AWAITING_PUBCOMP) {
                    return [$record, null];
                }

                if ($record->state !== OutgoingState::AWAITING_PUBREC) {
                    return [null, null];
                }

                $state = $this->readStateCore();

                if (!$state['exists']) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_MISSING_COUNTERS);
                }

                $this->redis->assertSequenceIndexOrMissing($this->sequencesKey);

                if (!$this->redis->sequenceExists($this->sequencesKey, (string) $record->sequence)) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_MISSING_LIVE_SEQUENCE);
                }

                $this->redis->assertSequenceCounterNotStale($this->sequencesKey, $state['nextSequence']);

                $pubRecSequence = $this->incrementSequence($state['nextSequence']);

                if ($this->redis->sequenceExists($this->sequencesKey, (string) $pubRecSequence)) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_STALE_SEQUENCE);
                }

                $updated = $record->withPublishReceived($pubRecSequence);
                $encoded = $this->codec->encodePendingOutgoing($updated);

                return [$updated, function (object $connection) use ($messageId, $encoded, $state, $pubRecSequence): void {
                    $connection->hSet($this->outgoingKey, (string) $messageId, $encoded);
                    $connection->hMset($this->stateKey, $this->stateFields($state['cursor'], $pubRecSequence));
                    $connection->zAdd($this->sequencesKey, $pubRecSequence, (string) $pubRecSequence);
                },];
            }
        );
    }

    /**
     * {@inheritDoc}
     */
    public function removePendingOutgoing(
        int $messageId,
        ?OutgoingKind $expectedKind = null,
        ?OutgoingState $expectedState = null,
    ): ?PendingOutgoing
    {
        return $this->redis->transaction(
            [$this->outgoingKey, $this->stateKey, $this->sequencesKey],
            function () use ($messageId, $expectedKind, $expectedState): array {
                $json = $this->redis->hGetValue($this->outgoingKey, (string) $messageId);

                if ($json === null) {
                    return [null, null];
                }

                $state = $this->readStateCore();

                if (!$state['exists']) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_MISSING_COUNTERS);
                }

                $this->redis->assertSequenceIndexOrMissing($this->sequencesKey);

                $record = $this->codec->decodePendingOutgoing($json, $messageId);

                if ($expectedKind !== null && $record->kind !== $expectedKind) {
                    return [null, null];
                }

                if ($expectedState !== null && $record->state !== $expectedState) {
                    return [null, null];
                }

                $sequencesToRemove = [$record->sequence];

                if ($record->pubRecSequence !== null) {
                    $sequencesToRemove[] = $record->pubRecSequence;
                }

                return [$record, function (object $connection) use ($messageId, $sequencesToRemove): void {
                    $connection->hDel($this->outgoingKey, (string) $messageId);

                    foreach ($sequencesToRemove as $sequence) {
                        $connection->zRem($this->sequencesKey, (string) $sequence);
                    }
                },];
            }
        );
    }

    /**
     * {@inheritDoc}
     */
    public function completeSubscribe(int $messageId, array $acceptedSubscriptions): ?PendingSubscribe
    {
        $accepted = [];

        foreach ($acceptedSubscriptions as $subscription) {
            $accepted[] = $this->codec->validateSubscriptionRecord($subscription, 'Accepted subscriptions');
        }

        return $this->redis->transaction(
            [$this->outgoingKey, $this->subscriptionsKey, $this->stateKey, $this->sequencesKey],
            function () use ($messageId, $accepted): array {
                $json = $this->redis->hGetValue($this->outgoingKey, (string) $messageId);

                if ($json === null) {
                    return [null, null];
                }

                $record = $this->codec->decodePendingOutgoing($json, $messageId);

                if (!$record instanceof PendingSubscribe) {
                    return [null, null];
                }

                $state = $this->readStateCore();

                if (!$state['exists']) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_MISSING_COUNTERS);
                }

                $this->redis->assertHashOrMissing($this->subscriptionsKey);
                $this->redis->assertSequenceIndexOrMissing($this->sequencesKey);

                if ($this->redis->hashLength($this->subscriptionsKey) > 0 && $this->redis->sequenceCount($this->sequencesKey) === 0) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_MISSING_SUBSCRIPTION_SEQUENCES);
                }

                if (!$this->redis->sequenceExists($this->sequencesKey, (string) $record->sequence)) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_MISSING_LIVE_SEQUENCE);
                }

                $prepared = $this->collectAcceptedSubscriptionUpdates($record, $accepted, $state);

                return [$record, function (object $connection) use ($messageId, $prepared, $state): void {
                    $this->queueCompleteSubscribe($connection, $messageId, $prepared, $state);
                },];
            }
        );
    }

    /**
     * Collects accepted subscription updates and sequence-set mutations for one SUBACK transition.
     *
     * @param list<SubscriptionRecord> $accepted
     * @param array{exists: bool, cursor: int, nextSequence: int} $state
     * @return array{
     *     updates: array<string, string>,
     *     nextSequence: int,
     *     sequencesToRemove: array<int, bool>,
     *     sequencesToAdd: array<int, bool>
     * }
     * @throws RepositoryException
     */
    private function collectAcceptedSubscriptionUpdates(PendingSubscribe $record, array $accepted, array $state): array
    {
        $nextSequence = $state['nextSequence'];
        $existing     = [];
        $original     = [];
        $updates      = [];
        $finalSeqs    = [];

        $this->redis->assertSequenceCounterNotStale($this->sequencesKey, $state['nextSequence']);

        foreach ($accepted as $subscription) {
            $filter  = $subscription->topicFilter;
            $current = $this->loadSubscriptionForAcceptedUpdate($filter, $existing, $original);
            $source  = $current !== null ? ($current['sourceSequence'] ?? 0) : 0;

            // Compare request sequences (not active ordering sequences). A late SUBACK for
            // an older request must not overwrite a record established by a newer request.
            if ($source > $record->sequence) {
                continue;
            }

            $nextSequence = $this->incrementSequence($nextSequence);

            if ($this->redis->sequenceExists($this->sequencesKey, (string) $nextSequence)) {
                throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_STALE_SEQUENCE);
            }

            $provisional = $current !== null && $current['provisional'];

            $updates[$filter]   = $this->codec->encodeActiveSubscription(
                $subscription,
                $nextSequence,
                $record->sequence,
                $provisional
            );
            $finalSeqs[$filter] = $nextSequence;

            $existing[$filter] = [
                'sourceSequence' => $record->sequence,
                'sequence'       => $nextSequence,
                'provisional'    => $provisional,
            ];
        }

        $sequencesToRemove = [$record->sequence => true];
        $sequencesToAdd    = [];

        foreach ($finalSeqs as $filter => $sequence) {
            if (($original[$filter] ?? null) !== null) {
                $sequencesToRemove[$original[$filter]['sequence']] = true;
            }

            $sequencesToAdd[$sequence] = true;
        }

        return [
            'updates'           => $updates,
            'nextSequence'      => $nextSequence,
            'sequencesToRemove' => $sequencesToRemove,
            'sequencesToAdd'    => $sequencesToAdd,
        ];
    }

    /**
     * Loads one active subscription snapshot once per topic filter for accepted SUBACK processing.
     *
     * @param array<string, array{sourceSequence: ?int, sequence: int, provisional: bool}|null> $existing
     * @param array<string, array{sourceSequence: ?int, sequence: int, provisional: bool}|null> $original
     * @return array{sourceSequence: ?int, sequence: int, provisional: bool}|null
     * @throws RepositoryException
     */
    private function loadSubscriptionForAcceptedUpdate(string $filter, array &$existing, array &$original): ?array
    {
        if (!array_key_exists($filter, $existing)) {
            $raw = $this->redis->hGetValue($this->subscriptionsKey, $filter);

            if ($raw === null || $raw === '') {
                $existing[$filter] = null;
            } else {
                $decoded           = $this->codec->decodeActiveSubscription($filter, $raw);
                $existing[$filter] = [
                    'sourceSequence' => $decoded['sourceSequence'],
                    'sequence'       => $decoded['sequence'],
                    'provisional'    => $decoded['provisional'],
                ];
            }

            $original[$filter] = $existing[$filter];
        }

        return $existing[$filter];
    }

    /**
     * Queues the subscription and sequence-set writes for one SUBACK transition.
     *
     * @param array{
     *     updates: array<string, string>,
     *     nextSequence: int,
     *     sequencesToRemove: array<int, bool>,
     *     sequencesToAdd: array<int, bool>
     * } $prepared
     * @param array{exists: bool, cursor: int, nextSequence: int} $state
     */
    private function queueCompleteSubscribe(object $connection, int $messageId, array $prepared, array $state): void
    {
        $connection->hDel($this->outgoingKey, (string) $messageId);

        if ($prepared['updates'] !== []) {
            $connection->hMset($this->subscriptionsKey, $prepared['updates']);
        }

        if ($prepared['nextSequence'] !== $state['nextSequence']) {
            $connection->hMset($this->stateKey, $this->stateFields($state['cursor'], $prepared['nextSequence']));
        }

        foreach (array_keys($prepared['sequencesToRemove']) as $sequence) {
            $connection->zRem($this->sequencesKey, (string) $sequence);
        }

        foreach (array_keys($prepared['sequencesToAdd']) as $sequence) {
            $connection->zAdd($this->sequencesKey, $sequence, (string) $sequence);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function completeUnsubscribe(int $messageId, array $keepTopicFilters = []): ?PendingUnsubscribe
    {
        return $this->redis->transaction(
            [$this->outgoingKey, $this->subscriptionsKey, $this->stateKey, $this->sequencesKey],
            function () use ($messageId, $keepTopicFilters): array {
                $json = $this->redis->hGetValue($this->outgoingKey, (string) $messageId);

                if ($json === null) {
                    return [null, null];
                }

                $record = $this->codec->decodePendingOutgoing($json, $messageId);

                if (!$record instanceof PendingUnsubscribe) {
                    return [null, null];
                }

                $state = $this->readStateCore();

                if (!$state['exists']) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_MISSING_COUNTERS);
                }

                $this->redis->assertHashOrMissing($this->subscriptionsKey);
                $this->redis->assertSequenceIndexOrMissing($this->sequencesKey);

                if (!$this->redis->sequenceExists($this->sequencesKey, (string) $record->sequence)) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_MISSING_LIVE_SEQUENCE);
                }

                $remove            = [];
                $sequencesToRemove = [$record->sequence => true];

                foreach ($record->topicFilters as $topicFilter) {
                    if (in_array($topicFilter, $keepTopicFilters, true) || isset($remove[$topicFilter])) {
                        continue;
                    }

                    $raw = $this->redis->hGetValue($this->subscriptionsKey, $topicFilter);

                    if ($raw !== null && $raw !== '') {
                        $decoded                                 = $this->codec->decodeActiveSubscription($topicFilter, $raw);
                        $remove[$topicFilter]                    = true;
                        $sequencesToRemove[$decoded['sequence']] = true;
                    }
                }

                return [$record, function (object $connection) use ($messageId, $remove, $sequencesToRemove): void {
                    $connection->hDel($this->outgoingKey, (string) $messageId);

                    foreach (array_keys($remove) as $topicFilter) {
                        $connection->hDel($this->subscriptionsKey, (string) $topicFilter);
                    }

                    foreach (array_keys($sequencesToRemove) as $sequence) {
                        $connection->zRem($this->sequencesKey, (string) $sequence);
                    }
                },];
            }
        );
    }

    /**
     * {@inheritDoc}
     */
    public function countPendingOutgoing(): int
    {
        return $this->redis->hashLength($this->outgoingKey);
    }

    /**
     * {@inheritDoc}
     */
    public function insertPendingIncoming(PendingIncomingPublish $incoming): bool
    {
        $this->codec->validatePendingIncoming($incoming);

        $encoded = $this->codec->encodePendingIncoming($incoming);
        $field   = (string) $incoming->messageId;

        return $this->redis->insertHashFieldIfAbsent($this->incomingKey, $field, $encoded);
    }

    /**
     * {@inheritDoc}
     */
    public function getPendingIncoming(int $messageId): ?PendingIncomingPublish
    {
        if ($messageId < 1 || $messageId > self::MAX_PACKET_IDENTIFIER) {
            return null;
        }

        $json = $this->redis->hGetValue($this->incomingKey, (string) $messageId);

        return $json === null ? null : $this->codec->decodePendingIncoming($json, $messageId);
    }

    /**
     * {@inheritDoc}
     */
    public function removePendingIncoming(int $messageId): ?PendingIncomingPublish
    {
        return $this->redis->transaction([$this->incomingKey], function () use ($messageId): array {
            $json = $this->redis->hGetValue($this->incomingKey, (string) $messageId);

            if ($json === null) {
                return [null, null];
            }

            $record = $this->codec->decodePendingIncoming($json, $messageId);

            return [$record, function (object $connection) use ($messageId): void {
                $connection->hDel($this->incomingKey, (string) $messageId);
            },];
        });
    }

    /**
     * {@inheritDoc}
     */
    public function countPendingIncoming(): int
    {
        return $this->redis->hashLength($this->incomingKey);
    }

    /**
     * {@inheritDoc}
     */
    public function getSubscriptions(): array
    {
        $raw = $this->redis->hGetAllValues($this->subscriptionsKey);

        if ($raw === []) {
            return [];
        }

        $state = $this->readStateCore();

        if (!$state['exists']) {
            throw new RepositoryException(self::CORRUPT_PREFIX . 'active subscriptions exist without repository counters.');
        }

        if ($this->redis->sequenceCount($this->sequencesKey) === 0) {
            throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_MISSING_SUBSCRIPTION_SEQUENCES);
        }

        $entries = $this->decodeSubscriptions($raw);

        return array_map(static fn (array $entry): SubscriptionRecord => $entry['record'], $entries);
    }

    /**
     * {@inheritDoc}
     */
    public function upsertSubscription(SubscriptionRecord $subscription): void
    {
        $this->codec->validateSubscriptionRecord($subscription, 'An active subscription');

        $this->redis->transaction(
            [$this->stateKey, $this->subscriptionsKey, $this->sequencesKey],
            function () use ($subscription): array {
                $state   = $this->readStateCore();
                $raw     = $this->redis->hGetValue($this->subscriptionsKey, $subscription->topicFilter);
                $subsLen = $this->redis->hashLength($this->subscriptionsKey);
                $seqLen  = $this->redis->sequenceCount($this->sequencesKey);

                if (!$state['exists'] && ($raw !== null || $subsLen > 0 || $seqLen > 0)) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . 'active subscriptions exist without repository counters.');
                }

                if ($state['exists'] && $subsLen > 0 && $seqLen === 0) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_MISSING_SUBSCRIPTION_SEQUENCES);
                }

                $existing    = ($raw === null || $raw === '') ? null : $this->codec->decodeActiveSubscription($subscription->topicFilter, $raw);
                $provisional = $existing !== null && $existing['provisional'];
                $this->redis->assertSequenceCounterNotStale($this->sequencesKey, $state['nextSequence']);
                $sequence = $this->incrementSequence($state['nextSequence']);

                if ($this->redis->sequenceExists($this->sequencesKey, (string) $sequence)) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_STALE_SEQUENCE);
                }

                $encoded = $this->codec->encodeActiveSubscription($subscription, $sequence, null, $provisional);

                return [null, function (object $connection) use ($subscription, $encoded, $state, $sequence, $existing): void {
                    if ($existing !== null) {
                        $connection->zRem($this->sequencesKey, (string) $existing['sequence']);
                    }

                    $connection->hSet($this->subscriptionsKey, $subscription->topicFilter, $encoded);
                    $connection->hMset($this->stateKey, $this->stateFields($state['cursor'], $sequence));
                    $connection->zAdd($this->sequencesKey, $sequence, (string) $sequence);
                },];
            }
        );
    }

    /**
     * {@inheritDoc}
     */
    public function removeSubscription(string $topicFilter): bool
    {
        return (bool) $this->redis->transaction([$this->subscriptionsKey, $this->sequencesKey], function () use ($topicFilter): array {
            $raw = $this->redis->hGetValue($this->subscriptionsKey, $topicFilter);

            if ($raw === null) {
                return [false, null];
            }

            $decoded = $this->codec->decodeActiveSubscription($topicFilter, $raw);
            $this->redis->assertSequenceIndexOrMissing($this->sequencesKey);

            return [true, function (object $connection) use ($topicFilter, $decoded): void {
                $connection->hDel($this->subscriptionsKey, $topicFilter);
                $connection->zRem($this->sequencesKey, (string) $decoded['sequence']);
            },];
        });
    }

    /**
     * {@inheritDoc}
     */
    public function countSubscriptions(): int
    {
        return $this->redis->hashLength($this->subscriptionsKey);
    }

    /**
     * {@inheritDoc}
     */
    public function getSubscriptionSourceSequence(string $topicFilter): ?int
    {
        $raw = $this->redis->hGetValue($this->subscriptionsKey, $topicFilter);

        if ($raw === null) {
            return null;
        }

        return $this->codec->decodeActiveSubscription($topicFilter, $raw)['sourceSequence'];
    }

    /**
     * {@inheritDoc}
     */
    public function setSubscriptionProvisional(string $topicFilter, bool $provisional): void
    {
        $this->redis->transaction([$this->subscriptionsKey], function () use ($topicFilter, $provisional): array {
            $raw = $this->redis->hGetValue($this->subscriptionsKey, $topicFilter);

            if ($raw === null) {
                return [null, null];
            }

            $decoded = $this->codec->decodeActiveSubscription($topicFilter, $raw);
            $encoded = $this->codec->encodeActiveSubscription(
                $decoded['record'],
                $decoded['sequence'],
                $decoded['sourceSequence'],
                $provisional
            );

            return [null, function (object $connection) use ($topicFilter, $encoded): void {
                $connection->hSet($this->subscriptionsKey, $topicFilter, $encoded);
            },];
        });
    }

    /**
     * {@inheritDoc}
     */
    public function isSubscriptionProvisional(string $topicFilter): bool
    {
        $raw = $this->redis->hGetValue($this->subscriptionsKey, $topicFilter);

        if ($raw === null) {
            return false;
        }

        return $this->codec->decodeActiveSubscription($topicFilter, $raw)['provisional'];
    }

    /**
     * Reads and validates the stored session metadata, returning null when absent.
     *
     * @throws RepositoryException
     */
    private function readSessionMetadata(): ?SessionMetadata
    {
        $raw = $this->redis->getStringValue($this->metaKey);

        if ($raw === null) {
            return null;
        }

        if ($raw === '') {
            throw new RepositoryException(self::CORRUPT_PREFIX . 'session metadata is empty.');
        }

        return $this->codec->decodeSessionMetadata($raw);
    }

    /**
     * Reads and validates the two repository counters.
     *
     * @return array{exists: bool, cursor: int, nextSequence: int}
     * @throws RepositoryException
     */
    private function readStateCore(): array
    {
        $raw = $this->redis->hGetAllValues($this->stateKey);

        if ($raw === []) {
            return [
                'exists'       => false,
                'cursor'       => 0,
                'nextSequence' => 0,
            ];
        }

        if (count($raw) !== 2
            || !array_key_exists(self::FIELD_PACKET_ID_CURSOR, $raw)
            || !array_key_exists(self::FIELD_NEXT_SEQUENCE, $raw)
        ) {
            throw new RepositoryException(self::CORRUPT_PREFIX . 'repository counters are invalid or missing.');
        }

        return [
            'exists'       => true,
            'cursor'       => $this->decodeStoredCounter(
                $raw[self::FIELD_PACKET_ID_CURSOR],
                self::FIELD_PACKET_ID_CURSOR,
                self::MAX_PACKET_IDENTIFIER
            ),
            'nextSequence' => $this->decodeStoredCounter(
                $raw[self::FIELD_NEXT_SEQUENCE],
                self::FIELD_NEXT_SEQUENCE,
                self::MAX_LUA_SAFE_INTEGER
            ),
        ];
    }

    /**
     * Decodes one canonical non-negative integer counter.
     *
     * @throws RepositoryException
     */
    private function decodeStoredCounter(string $raw, string $field, int $maximum): int
    {
        if ($raw === '0') {
            return 0;
        }

        if (preg_match('/^[1-9][0-9]*$/D', $raw) !== 1 || strlen($raw) > 16) {
            throw new RepositoryException(sprintf(
                self::CORRUPT_PREFIX . 'repository counter [%s] is invalid.',
                $field
            ));
        }

        $value = (int) $raw;

        if ($value < 1 || $value > $maximum) {
            throw new RepositoryException(sprintf(
                self::CORRUPT_PREFIX . 'repository counter [%s] is out of range.',
                $field
            ));
        }

        return $value;
    }

    /**
     * Returns the hash fields for a repository counter snapshot.
     *
     * @return array<string, string>
     */
    private function stateFields(int $cursor, int $nextSequence): array
    {
        return [
            self::FIELD_PACKET_ID_CURSOR => (string) $cursor,
            self::FIELD_NEXT_SEQUENCE    => (string) $nextSequence,
        ];
    }

    /**
     * Checks that all durable collections are empty and counters are zero.
     *
     * @throws RepositoryException
     */
    private function hasEmptySessionState(): bool
    {
        $state = $this->readStateCore();

        if ($state['exists'] && ($state['cursor'] !== 0 || $state['nextSequence'] !== 0)) {
            return false;
        }

        foreach ([$this->outgoingKey, $this->incomingKey, $this->subscriptionsKey] as $key) {
            if ($this->redis->hashLength($key) > 0) {
                return false;
            }
        }

        if ($this->redis->sequenceCount($this->sequencesKey) > 0) {
            return false;
        }

        return true;
    }

    /**
     * Decodes all active subscriptions from a subscription hash snapshot, validating records and
     * rejecting duplicate sequence numbers.
     *
     * @param array<string, string> $raw
     * @return list<array{record: SubscriptionRecord, sequence: int, sourceSequence: ?int, provisional: bool}>
     * @throws RepositoryException
     */
    private function decodeSubscriptions(array $raw): array
    {
        $entries   = [];
        $sequences = [];

        foreach ($raw as $field => $json) {
            $field   = (string) $field;
            $decoded = $this->codec->decodeActiveSubscription($field, $json);

            if (isset($sequences[$decoded['sequence']])) {
                throw new RepositoryException(self::CORRUPT_PREFIX . 'duplicate active subscription sequence.');
            }

            $sequences[$decoded['sequence']] = true;
            $entries[]                       = $decoded;
        }

        usort($entries, static function (array $left, array $right): int {
            $comparison = $left['sequence'] <=> $right['sequence'];

            return $comparison !== 0 ? $comparison : strcmp($left['record']->topicFilter, $right['record']->topicFilter);
        });

        return $entries;
    }

    /**
     * Increments a sequence counter and rejects overflow.
     *
     * @throws RepositoryException
     */
    private function incrementSequence(int $sequence): int
    {
        if ($sequence >= self::MAX_LUA_SAFE_INTEGER) {
            throw new RepositoryException(self::CORRUPT_PREFIX . 'repository sequence counter is out of range.');
        }

        return $sequence + 1;
    }
}
