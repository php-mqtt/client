<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Repositories;

use DateTimeImmutable;
use JsonException;
use PhpMqtt\Client\Contracts\Repository;
use PhpMqtt\Client\Exceptions\RepositoryException;
use PhpMqtt\Client\Exceptions\RepositoryLockedException;
use PhpMqtt\Client\Exceptions\RepositorySchemaMismatchException;
use PhpMqtt\Client\Exceptions\RepositorySessionMismatchException;
use PhpMqtt\Client\PayloadFormatIndicator;
use PhpMqtt\Client\Persistence\OutgoingKind;
use PhpMqtt\Client\Persistence\OutgoingState;
use PhpMqtt\Client\Persistence\PendingIncomingPublish;
use PhpMqtt\Client\Persistence\PendingOutgoing;
use PhpMqtt\Client\Persistence\PendingPublish;
use PhpMqtt\Client\Persistence\PendingSubscribe;
use PhpMqtt\Client\Persistence\PendingUnsubscribe;
use PhpMqtt\Client\Persistence\ProtocolFamily;
use PhpMqtt\Client\Persistence\SessionDescriptor;
use PhpMqtt\Client\Persistence\SessionMetadata;
use PhpMqtt\Client\Persistence\SubscriptionRecord;
use PhpMqtt\Client\Persistence\UtcTime;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\PublishProperties;
use PhpMqtt\Client\ReceivedMessage;
use PhpMqtt\Client\RetainHandling;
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
    public const SCHEMA_VERSION = 1;

    public const DEFAULT_KEY_PREFIX = 'php-mqtt:repository:';

    public const DEFAULT_WATCH_RETRIES = 50;

    public const DEFAULT_RETRY_DELAY_MS = 10;

    private const MAX_PACKET_IDENTIFIER = 65535;

    private const MAX_LUA_SAFE_INTEGER = 9007199254740991;

    private const CREATED_WITH = 'php-mqtt/client RedisRepository';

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

    private const SCHEMA_METADATA_CONTEXT = 'Redis repository schema metadata';

    private const MESSAGE_CONTEXT_SUFFIX = ' message';

    private const CORRUPT_UNEXPECTED_KEY_TYPE = 'key [%s] has unexpected Redis type [%s].';

    private const CORRUPT_MISSING_COUNTERS = 'pending outgoing state exists without repository counters.';

    private const CORRUPT_MISSING_LIVE_SEQUENCE = 'live outgoing sequence is missing from the sequence set.';

    private const CORRUPT_STALE_SEQUENCE = 'repository sequence counter is stale.';

    private const CORRUPT_MISSING_SUBSCRIPTION_SEQUENCES = 'active subscriptions exist without live sequences.';

    /**
     * Atomically allocates a packet identifier and sequence and inserts a pending outgoing record.
     *
     * KEYS[1] is the outgoing hash, KEYS[2] the state hash, KEYS[3] the subscriptions hash and
     * KEYS[4] the live sequence sorted set. ARGV[1] is the pre-encoded record JSON with
     * `"messageId":null` and `"sequence":null` placeholders. Key types, counters, live sequence
     * high-water mark and candidate uniqueness are validated before any write; the record, updated
     * cursor/sequence and sequence index are then written in one atomic script execution. Returns
     * `{0, 0}` when the pending queue is full and `{-1, -1}` when stored state is corrupt.
     */
    private const ALLOCATE_PENDING_LUA = <<<'LUA'
        local outgoing_key = KEYS[1]
        local state_key = KEYS[2]
        local subscriptions_key = KEYS[3]
        local sequences_key = KEYS[4]
        local template = ARGV[1]
        local max_id = 65535
        local max_safe = 9007199254740991

        local function type_name(key)
            local reply = redis.call('TYPE', key)

            if type(reply) == 'table' then
                return reply['ok']
            end

            return reply
        end

        local function parse_non_negative(raw, maximum)
            if not raw then
                return nil
            end

            if raw == '0' then
                return 0
            end

            if not string.match(raw, '^[1-9][0-9]*$') then
                return nil
            end

            local value = tonumber(raw)

            if not value or value > maximum then
                return nil
            end

            return value
        end

        local function format_integer(value)
            return string.format('%.0f', value)
        end

        local outgoing_type = type_name(outgoing_key)
        local state_type = type_name(state_key)
        local subscriptions_type = type_name(subscriptions_key)
        local sequences_type = type_name(sequences_key)

        if (outgoing_type ~= 'none' and outgoing_type ~= 'hash')
            or (state_type ~= 'none' and state_type ~= 'hash')
            or (subscriptions_type ~= 'none' and subscriptions_type ~= 'hash')
            or (sequences_type ~= 'none' and sequences_type ~= 'zset') then
            return {-1, -1}
        end

        local pending_count = redis.call('HLEN', outgoing_key)
        local subscription_count = redis.call('HLEN', subscriptions_key)
        local sequence_count = redis.call('ZCARD', sequences_key)

        if pending_count > max_id then
            return {-1, -1}
        end

        local cursor = 0
        local next_sequence = 0
        local state_fields = redis.call('HLEN', state_key)

        if state_fields > 0 then
            if state_fields ~= 2 then
                return {-1, -1}
            end

            cursor = parse_non_negative(redis.call('HGET', state_key, 'packet_id_cursor'), max_id)
            next_sequence = parse_non_negative(redis.call('HGET', state_key, 'next_sequence'), max_safe)

            if cursor == nil or next_sequence == nil then
                return {-1, -1}
            end
        elseif pending_count > 0 or subscription_count > 0 or sequence_count > 0 then
            return {-1, -1}
        end

        if (pending_count > 0 or subscription_count > 0) and sequence_count == 0 then
            return {-1, -1}
        end

        local highest_live_sequence = 0
        local highest_entries = redis.call('ZREVRANGE', sequences_key, 0, 0, 'WITHSCORES')

        if highest_entries and #highest_entries >= 2 then
            highest_live_sequence = tonumber(highest_entries[2])

            if highest_live_sequence == nil then
                return {-1, -1}
            end

            if highest_live_sequence > max_safe then
                return {-1, -1}
            end
        end

        if next_sequence < highest_live_sequence then
            return {-1, -1}
        end

        if pending_count >= max_id then
            return {0, 0}
        end

        local sequence = next_sequence + 1

        if sequence > max_safe then
            return {-1, -1}
        end

        local sequence_text = format_integer(sequence)

        if redis.call('ZSCORE', sequences_key, sequence_text) ~= false then
            return {-1, -1}
        end

        local candidate = cursor
        local selected = 0

        for probe = 1, max_id do
            if candidate >= max_id then
                candidate = 1
            else
                candidate = candidate + 1
            end

            if redis.call('HEXISTS', outgoing_key, format_integer(candidate)) == 0 then
                selected = candidate
                break
            end
        end

        if selected == 0 then
            return {0, 0}
        end

        local selected_text = format_integer(selected)
        local record, message_substitutions = string.gsub(
            template,
            '"messageId":null',
            '"messageId":' .. selected_text,
            1
        )
        local updated_record, sequence_substitutions = string.gsub(
            record,
            '"sequence":null',
            '"sequence":' .. sequence_text,
            1
        )
        record = updated_record

        if message_substitutions ~= 1 or sequence_substitutions ~= 1 then
            return {-1, -1}
        end

        if string.find(record, '"messageId":null', 1, true) or string.find(record, '"sequence":null', 1, true) then
            return {-1, -1}
        end

        redis.call('HSET', outgoing_key, selected_text, record)
        redis.call('HSET', state_key, 'packet_id_cursor', selected_text, 'next_sequence', sequence_text)
        redis.call('ZADD', sequences_key, sequence, sequence_text)

        return {selected, sequence}

        LUA;

    /**
     * Compare-and-set helper used while migrating schema metadata.
     */
    private const COMPARE_AND_SET_LUA = <<<'LUA'
        local current = redis.call('GET', KEYS[1])

        if current ~= ARGV[1] then
            return 0
        end

        redis.call('SET', KEYS[1], ARGV[2])

        return 1
        LUA;

    /** @var \Redis */
    private object $connection;

    private string $sessionId;

    private string $keyPrefix;

    private int $watchRetries;

    private int $retryDelayMs;

    private string $schemaKey;

    private string $metaKey;

    private string $stateKey;

    private string $outgoingKey;

    private string $incomingKey;

    private string $subscriptionsKey;

    private string $sequencesKey;

    /** @var array<string, string> */
    private array $scriptShas = [];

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
        if (!extension_loaded('redis')) {
            throw new RepositoryException('The RedisRepository requires the redis PHP extension (ext-redis) to be installed and enabled.');
        }

        if (!is_a($connection, 'Redis')) {
            throw new RepositoryException('The RedisRepository requires an injected \\Redis connection instance.');
        }

        if (method_exists($connection, 'isConnected') && !$connection->isConnected()) {
            throw new RepositoryException('Redis repository storage error: the injected Redis connection is not connected.');
        }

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

        $this->connection   = $connection;
        $this->sessionId    = $sessionId;
        $this->keyPrefix    = $keyPrefix;
        $this->watchRetries = $watchRetries;
        $this->retryDelayMs = $retryDelayMs;

        $sessionBase            = $keyPrefix . '{' . hash('sha256', $sessionId) . '}:';
        $this->schemaKey        = $keyPrefix . self::SUFFIX_SCHEMA;
        $this->metaKey          = $sessionBase . self::SUFFIX_META;
        $this->stateKey         = $sessionBase . self::SUFFIX_STATE;
        $this->outgoingKey      = $sessionBase . self::SUFFIX_OUTGOING;
        $this->incomingKey      = $sessionBase . self::SUFFIX_INCOMING;
        $this->subscriptionsKey = $sessionBase . self::SUFFIX_SUBSCRIPTIONS;
        $this->sequencesKey     = $sessionBase . self::SUFFIX_SEQUENCES;

        $this->initializeSchema();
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
        return $this->runTransaction(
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
                $encoded  = $this->encodeSessionMetadata($metadata);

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
        $this->runTransaction(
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

                $encoded = $this->encodeSessionMetadata($metadata);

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
        $this->deleteKeys([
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

        $this->runTransaction(
            [$this->stateKey, $this->outgoingKey, $this->incomingKey, $this->subscriptionsKey, $this->sequencesKey],
            function () use ($keepSubscriptions, $removeTopicFilters): array {
                $state = $this->readStateCore();

                foreach ([$this->outgoingKey, $this->incomingKey, $this->subscriptionsKey] as $key) {
                    $this->assertHashOrMissing($key);
                }

                $this->assertSequenceIndexOrMissing($this->sequencesKey);

                $hasData = $state['exists'] && ($state['cursor'] !== 0 || $state['nextSequence'] !== 0);

                foreach ([$this->outgoingKey, $this->incomingKey, $this->subscriptionsKey] as $key) {
                    if ($this->hashLength($key) > 0) {
                        $hasData = true;
                    }
                }

                if ($this->sequenceCount($this->sequencesKey) > 0) {
                    $hasData = true;
                }

                if (!$hasData) {
                    return [null, null];
                }

                $remaining = [];

                if ($keepSubscriptions) {
                    $raw       = $this->hGetAllValues($this->subscriptionsKey);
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
                    $encodedSubscriptions[$entry['record']->topicFilter] = $this->encodeActiveSubscription(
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
        $this->runTransaction([$this->incomingKey], function (): array {
            $type = $this->keyType($this->incomingKey);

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
        $this->validateQualityOfService($qualityOfService, 'A pending PUBLISH');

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

        [$messageId, $sequence] = $this->allocatePendingOutgoing($template);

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
            $records[] = $this->validateSubscriptionRecord($subscription, 'A pending SUBSCRIBE');
        }

        $template = new PendingSubscribe(
            messageId: 0,
            state: OutgoingState::QUEUED,
            sequence: 0,
            sendAttempts: 0,
            lastSentAt: null,
            subscriptions: $records
        );

        [$messageId, $sequence] = $this->allocatePendingOutgoing($template);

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

        [$messageId, $sequence] = $this->allocatePendingOutgoing($template);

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

        $json = $this->hGetValue($this->outgoingKey, (string) $messageId);

        return $json === null ? null : $this->decodePendingOutgoing($json, $messageId);
    }

    /**
     * {@inheritDoc}
     */
    public function getPendingOutgoingMessages(): array
    {
        $raw = $this->hGetAllValues($this->outgoingKey);

        if ($raw === []) {
            return [];
        }

        $state = $this->readStateCore();

        if (!$state['exists']) {
            throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_MISSING_COUNTERS);
        }

        if ($this->sequenceCount($this->sequencesKey) === 0) {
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

            $record = $this->decodePendingOutgoing($json, $messageId);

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
        return $this->runTransaction([$this->outgoingKey, $this->stateKey], function () use ($messageId, $at): array {
            $json = $this->hGetValue($this->outgoingKey, (string) $messageId);

            if ($json === null) {
                return [null, null];
            }

            $state = $this->readStateCore();

            if (!$state['exists']) {
                throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_MISSING_COUNTERS);
            }

            $record         = $this->decodePendingOutgoing($json, $messageId);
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
            $encoded = $this->encodePendingOutgoing($updated);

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
        return $this->runTransaction(
            [$this->outgoingKey, $this->stateKey, $this->sequencesKey],
            function () use ($messageId): array {
                $json = $this->hGetValue($this->outgoingKey, (string) $messageId);

                if ($json === null) {
                    return [null, null];
                }

                $record = $this->decodePendingOutgoing($json, $messageId);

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

                $this->assertSequenceIndexOrMissing($this->sequencesKey);

                if (!$this->sequenceExists($this->sequencesKey, (string) $record->sequence)) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_MISSING_LIVE_SEQUENCE);
                }

                $this->assertSequenceCounterNotStale($state['nextSequence']);

                $pubRecSequence = $this->incrementSequence($state['nextSequence']);

                if ($this->sequenceExists($this->sequencesKey, (string) $pubRecSequence)) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_STALE_SEQUENCE);
                }

                $updated = $record->withPublishReceived($pubRecSequence);
                $encoded = $this->encodePendingOutgoing($updated);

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
        return $this->runTransaction(
            [$this->outgoingKey, $this->stateKey, $this->sequencesKey],
            function () use ($messageId, $expectedKind, $expectedState): array {
                $json = $this->hGetValue($this->outgoingKey, (string) $messageId);

                if ($json === null) {
                    return [null, null];
                }

                $state = $this->readStateCore();

                if (!$state['exists']) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_MISSING_COUNTERS);
                }

                $this->assertSequenceIndexOrMissing($this->sequencesKey);

                $record = $this->decodePendingOutgoing($json, $messageId);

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
            $accepted[] = $this->validateSubscriptionRecord($subscription, 'Accepted subscriptions');
        }

        return $this->runTransaction(
            [$this->outgoingKey, $this->subscriptionsKey, $this->stateKey, $this->sequencesKey],
            function () use ($messageId, $accepted): array {
                $json = $this->hGetValue($this->outgoingKey, (string) $messageId);

                if ($json === null) {
                    return [null, null];
                }

                $record = $this->decodePendingOutgoing($json, $messageId);

                if (!$record instanceof PendingSubscribe) {
                    return [null, null];
                }

                $state = $this->readStateCore();

                if (!$state['exists']) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_MISSING_COUNTERS);
                }

                $this->assertHashOrMissing($this->subscriptionsKey);
                $this->assertSequenceIndexOrMissing($this->sequencesKey);

                if ($this->hashLength($this->subscriptionsKey) > 0 && $this->sequenceCount($this->sequencesKey) === 0) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_MISSING_SUBSCRIPTION_SEQUENCES);
                }

                if (!$this->sequenceExists($this->sequencesKey, (string) $record->sequence)) {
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

        $this->assertSequenceCounterNotStale($state['nextSequence']);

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

            if ($this->sequenceExists($this->sequencesKey, (string) $nextSequence)) {
                throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_STALE_SEQUENCE);
            }

            $provisional = $current !== null && $current['provisional'];

            $updates[$filter]   = $this->encodeActiveSubscription(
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
            $raw = $this->hGetValue($this->subscriptionsKey, $filter);

            if ($raw === null || $raw === '') {
                $existing[$filter] = null;
            } else {
                $decoded           = $this->decodeActiveSubscription($filter, $raw);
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
        return $this->runTransaction(
            [$this->outgoingKey, $this->subscriptionsKey, $this->stateKey, $this->sequencesKey],
            function () use ($messageId, $keepTopicFilters): array {
                $json = $this->hGetValue($this->outgoingKey, (string) $messageId);

                if ($json === null) {
                    return [null, null];
                }

                $record = $this->decodePendingOutgoing($json, $messageId);

                if (!$record instanceof PendingUnsubscribe) {
                    return [null, null];
                }

                $state = $this->readStateCore();

                if (!$state['exists']) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_MISSING_COUNTERS);
                }

                $this->assertHashOrMissing($this->subscriptionsKey);
                $this->assertSequenceIndexOrMissing($this->sequencesKey);

                if (!$this->sequenceExists($this->sequencesKey, (string) $record->sequence)) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_MISSING_LIVE_SEQUENCE);
                }

                $remove            = [];
                $sequencesToRemove = [$record->sequence => true];

                foreach ($record->topicFilters as $topicFilter) {
                    if (in_array($topicFilter, $keepTopicFilters, true) || isset($remove[$topicFilter])) {
                        continue;
                    }

                    $raw = $this->hGetValue($this->subscriptionsKey, $topicFilter);

                    if ($raw !== null && $raw !== '') {
                        $decoded                                 = $this->decodeActiveSubscription($topicFilter, $raw);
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
        return $this->hashLength($this->outgoingKey);
    }

    /**
     * {@inheritDoc}
     */
    public function insertPendingIncoming(PendingIncomingPublish $incoming): bool
    {
        $this->validatePendingIncoming($incoming);

        $encoded = $this->encodePendingIncoming($incoming);
        $field   = (string) $incoming->messageId;

        $this->clearLastError();
        $result = $this->guardRedisCommand(
            fn (): mixed => $this->connection->hSetNx($this->incomingKey, $field, $encoded),
            'HSETNX',
            $this->incomingKey
        );

        if ($result === false) {
            if ($this->currentError() !== null) {
                throw $this->translateRedisError('HSETNX', $this->incomingKey);
            }

            return false;
        }

        return (bool) $result;
    }

    /**
     * {@inheritDoc}
     */
    public function getPendingIncoming(int $messageId): ?PendingIncomingPublish
    {
        if ($messageId < 1 || $messageId > self::MAX_PACKET_IDENTIFIER) {
            return null;
        }

        $json = $this->hGetValue($this->incomingKey, (string) $messageId);

        return $json === null ? null : $this->decodePendingIncoming($json, $messageId);
    }

    /**
     * {@inheritDoc}
     */
    public function removePendingIncoming(int $messageId): ?PendingIncomingPublish
    {
        return $this->runTransaction([$this->incomingKey], function () use ($messageId): array {
            $json = $this->hGetValue($this->incomingKey, (string) $messageId);

            if ($json === null) {
                return [null, null];
            }

            $record = $this->decodePendingIncoming($json, $messageId);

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
        return $this->hashLength($this->incomingKey);
    }

    /**
     * {@inheritDoc}
     */
    public function getSubscriptions(): array
    {
        $raw = $this->hGetAllValues($this->subscriptionsKey);

        if ($raw === []) {
            return [];
        }

        $state = $this->readStateCore();

        if (!$state['exists']) {
            throw new RepositoryException(self::CORRUPT_PREFIX . 'active subscriptions exist without repository counters.');
        }

        if ($this->sequenceCount($this->sequencesKey) === 0) {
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
        $this->validateSubscriptionRecord($subscription, 'An active subscription');

        $this->runTransaction(
            [$this->stateKey, $this->subscriptionsKey, $this->sequencesKey],
            function () use ($subscription): array {
                $state   = $this->readStateCore();
                $raw     = $this->hGetValue($this->subscriptionsKey, $subscription->topicFilter);
                $subsLen = $this->hashLength($this->subscriptionsKey);
                $seqLen  = $this->sequenceCount($this->sequencesKey);

                if (!$state['exists'] && ($raw !== null || $subsLen > 0 || $seqLen > 0)) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . 'active subscriptions exist without repository counters.');
                }

                if ($state['exists'] && $subsLen > 0 && $seqLen === 0) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_MISSING_SUBSCRIPTION_SEQUENCES);
                }

                $existing    = ($raw === null || $raw === '') ? null : $this->decodeActiveSubscription($subscription->topicFilter, $raw);
                $provisional = $existing !== null && $existing['provisional'];
                $this->assertSequenceCounterNotStale($state['nextSequence']);
                $sequence = $this->incrementSequence($state['nextSequence']);

                if ($this->sequenceExists($this->sequencesKey, (string) $sequence)) {
                    throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_STALE_SEQUENCE);
                }

                $encoded = $this->encodeActiveSubscription($subscription, $sequence, null, $provisional);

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
        return (bool) $this->runTransaction([$this->subscriptionsKey, $this->sequencesKey], function () use ($topicFilter): array {
            $raw = $this->hGetValue($this->subscriptionsKey, $topicFilter);

            if ($raw === null) {
                return [false, null];
            }

            $decoded = $this->decodeActiveSubscription($topicFilter, $raw);
            $this->assertSequenceIndexOrMissing($this->sequencesKey);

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
        return $this->hashLength($this->subscriptionsKey);
    }

    /**
     * {@inheritDoc}
     */
    public function getSubscriptionSourceSequence(string $topicFilter): ?int
    {
        $raw = $this->hGetValue($this->subscriptionsKey, $topicFilter);

        if ($raw === null) {
            return null;
        }

        return $this->decodeActiveSubscription($topicFilter, $raw)['sourceSequence'];
    }

    /**
     * {@inheritDoc}
     */
    public function setSubscriptionProvisional(string $topicFilter, bool $provisional): void
    {
        $this->runTransaction([$this->subscriptionsKey], function () use ($topicFilter, $provisional): array {
            $raw = $this->hGetValue($this->subscriptionsKey, $topicFilter);

            if ($raw === null) {
                return [null, null];
            }

            $decoded = $this->decodeActiveSubscription($topicFilter, $raw);
            $encoded = $this->encodeActiveSubscription(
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
        $raw = $this->hGetValue($this->subscriptionsKey, $topicFilter);

        if ($raw === null) {
            return false;
        }

        return $this->decodeActiveSubscription($topicFilter, $raw)['provisional'];
    }

    /**
     * Reads and validates the stored session metadata, returning null when absent.
     *
     * @throws RepositoryException
     */
    private function readSessionMetadata(): ?SessionMetadata
    {
        $raw = $this->getStringValue($this->metaKey);

        if ($raw === null) {
            return null;
        }

        if ($raw === '') {
            throw new RepositoryException(self::CORRUPT_PREFIX . 'session metadata is empty.');
        }

        return $this->decodeSessionMetadata($raw);
    }

    /**
     * Reads and validates the two repository counters.
     *
     * @return array{exists: bool, cursor: int, nextSequence: int}
     * @throws RepositoryException
     */
    private function readStateCore(): array
    {
        $raw = $this->hGetAllValues($this->stateKey);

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
            if ($this->hashLength($key) > 0) {
                return false;
            }
        }

        if ($this->sequenceCount($this->sequencesKey) > 0) {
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
            $decoded = $this->decodeActiveSubscription($field, $json);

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

    /**
     * Allocates the next free packet identifier and FIFO sequence and inserts the pending record atomically.
     *
     * @return array{0: int, 1: int}
     * @throws RepositoryException
     */
    private function allocatePendingOutgoing(PendingOutgoing $template): array
    {
        $data              = $this->encodePendingOutgoingData($template);
        $data['messageId'] = null;
        $data['sequence']  = null;

        $result = $this->evaluateLuaScript(
            self::ALLOCATE_PENDING_LUA,
            [$this->outgoingKey, $this->stateKey, $this->subscriptionsKey, $this->sequencesKey],
            [$this->encodeJson($data)]
        );

        if (!is_array($result) || count($result) !== 2) {
            throw new RepositoryException('Redis repository storage error: packet identifier allocation returned an unexpected result.');
        }

        $messageId = (int) $result[0];
        $sequence  = (int) $result[1];

        if ($messageId === -1) {
            throw new RepositoryException(self::CORRUPT_PREFIX . 'repository counters are invalid or missing.');
        }

        if ($messageId === 0 && $sequence === 0) {
            throw new RepositoryException('No more message identifiers available. The queue is full.');
        }

        if ($messageId < 1 || $messageId > self::MAX_PACKET_IDENTIFIER || $sequence < 1) {
            throw new RepositoryException('Redis repository storage error: packet identifier allocation returned an unexpected result.');
        }

        return [$messageId, $sequence];
    }

    /**
     * Executes a Redis Lua script by SHA with an automatic EVAL fallback when the script cache was flushed.
     *
     * @param string[] $keys
     * @param string[] $arguments
     */
    private function evaluateLuaScript(string $script, array $keys, array $arguments): mixed
    {
        $combined = array_merge($keys, $arguments);
        $keyCount = count($keys);
        $sha      = $this->scriptShas[$script] ??= sha1($script); // NOSONAR: Redis EVALSHA protocol requires the SHA1 digest of the script.

        try {
            $result = $this->connection->evalSha($sha, $combined, $keyCount);
        } catch (RepositoryException | \InvalidArgumentException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new RepositoryException(
                sprintf('Redis repository storage error during EVALSHA: %s', $exception->getMessage()),
                0,
                $exception
            );
        }

        if ($result === false) {
            $error = $this->currentError();

            if ($error === null || stripos($error, 'NOSCRIPT') === false) {
                throw $this->translateRedisError('Lua script execution');
            }

            $this->clearLastError();
            $result = $this->guardRedisCommand(
                fn (): mixed => $this->connection->eval($script, $combined, $keyCount),
                'EVAL'
            );

            if ($result === false) {
                throw $this->translateRedisError('Lua script execution');
            }
        }

        return $result;
    }

    /**
     * Executes an optimistic WATCH/MULTI/EXEC transaction with bounded retries on contention.
     *
     * The prepare callback performs reads and returns the method result together with an optional
     * queue callback that enqueues writes inside MULTI. Returning a null queue callback means no
     * writes are required; the watch is released immediately.
     *
     * @param string[] $watchKeys
     * @param callable(): array{0: mixed, 1: ?callable} $prepare
     * @return mixed
     * @throws RepositoryException
     */
    private function runTransaction(array $watchKeys, callable $prepare): mixed
    {
        for ($attempt = 0; $attempt <= $this->watchRetries; $attempt++) {
            if ($attempt > 0 && $this->retryDelayMs > 0) {
                usleep($this->retryDelayMs * 1000);
            }

            $watched = false;
            $inMulti = false;

            try {
                $this->watchKeys($watchKeys);
                $watched = true;

                $prepared = $prepare();
                $result   = $prepared[0];
                $queue    = $prepared[1];

                if ($queue === null) {
                    $this->unwatchKeys();

                    return $result;
                }

                $this->startMulti();
                $inMulti = true;
                $queue($this->connection);

                $execResult = $this->execTransaction();

                if ($execResult === null) {
                    $watched = false;
                    $inMulti = false;

                    continue;
                }

                $this->assertTransactionSucceeded($execResult);

                return $result;
            } catch (\Throwable $exception) {
                $this->releaseTransactionState($inMulti, $watched);

                if ($exception instanceof RepositoryException || $exception instanceof \InvalidArgumentException) {
                    throw $exception;
                }

                throw new RepositoryException('Redis repository storage error: ' . $exception->getMessage(), 0, $exception);
            }
        }

        throw new RepositoryLockedException(
            'The Redis repository could not commit because of concurrent writes to the session (watch retries exhausted).'
        );
    }

    /**
     * Discards or unwatches the connection after a failed transaction attempt.
     */
    private function releaseTransactionState(bool $inMulti, bool $watched): void
    {
        if ($inMulti) {
            try {
                $this->connection->discard();
            } catch (\Throwable) {
                // The connection state is reset by Redis when the client disconnects.
            }

            return;
        }

        if (!$watched) {
            return;
        }

        try {
            $this->unwatchKeys();
        } catch (\Throwable) {
            // Ignore cleanup failures; the original exception is more relevant.
        }
    }

    /**
     * Rejects transactions whose EXEC replies contain a failed command result.
     *
     * @param array<int, mixed> $execResult
     * @throws RepositoryException
     */
    private function assertTransactionSucceeded(array $execResult): void
    {
        foreach ($execResult as $entry) {
            if ($entry === false) {
                throw new RepositoryException('Redis repository transaction command failed.');
            }
        }
    }

    /**
     * Returns the Redis type of a key (`none` for a missing key).
     *
     * @throws RepositoryException
     */
    private function keyType(string $key): string
    {
        $this->clearLastError();
        $type = $this->guardRedisCommand(
            fn (): mixed => $this->connection->type($key),
            'TYPE',
            $key
        );

        if ($type === false) {
            if ($this->currentError() !== null) {
                throw $this->translateRedisError('TYPE', $key);
            }

            return 'none';
        }

        if (!is_int($type)) {
            throw new RepositoryException(sprintf('Redis repository storage error: unexpected TYPE result for key [%s].', $key));
        }

        return match ($type) {
            0       => 'none',
            1       => 'string',
            2       => 'set',
            3       => 'list',
            4       => 'zset',
            5       => 'hash',
            6       => 'stream',
            default => 'unknown(' . $type . ')',
        };
    }

    /**
     * Rejects a key that exists with a type other than hash.
     *
     * @throws RepositoryException
     */
    private function assertHashOrMissing(string $key): void
    {
        $type = $this->keyType($key);

        if ($type !== 'none' && $type !== 'hash') {
            throw new RepositoryException(sprintf(
                self::CORRUPT_PREFIX . self::CORRUPT_UNEXPECTED_KEY_TYPE,
                $key,
                $type
            ));
        }
    }

    /**
     * Returns the number of fields in a Redis hash (`0` for a missing key).
     *
     * @throws RepositoryException
     */
    private function hashLength(string $key): int
    {
        $this->clearLastError();
        $result = $this->guardRedisCommand(
            fn (): mixed => $this->connection->hLen($key),
            'HLEN',
            $key
        );

        if ($result === false) {
            if ($this->currentError() !== null) {
                throw $this->translateRedisError('HLEN', $key);
            }

            return 0;
        }

        if (!is_int($result)) {
            throw new RepositoryException(sprintf('Redis repository storage error: unexpected HLEN result for key [%s].', $key));
        }

        return $result;
    }

    /**
     * Ensures the repository schema metadata exists and is compatible with this implementation.
     *
     * @throws RepositoryException
     */
    private function initializeSchema(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $raw = $this->getStringValue($this->schemaKey);

            if ($raw === null) {
                [$completed, $raw] = $this->resolveMissingSchema();

                if ($completed) {
                    return;
                }

                if ($raw === null) {
                    continue;
                }
            }

            if ($this->validateOrMigrateSchema($raw)) {
                return;
            }
        }

        throw new RepositoryException('Could not migrate the Redis repository schema metadata because of concurrent updates.');
    }

    /**
     * Creates missing schema metadata when the prefix is unused, or returns existing metadata that appeared concurrently.
     *
     * @return array{0: bool, 1: ?string}
     * @throws RepositoryException
     */
    private function resolveMissingSchema(): array
    {
        if ($this->hasExistingPrefixKeyWithoutSchema()) {
            $raw = $this->getStringValue($this->schemaKey);

            if ($raw === null) {
                throw new RepositoryException(
                    'Corrupt Redis repository schema metadata: ' . self::SCHEMA_METADATA_CONTEXT . ' is missing while session data exists.'
                );
            }

            return [false, $raw];
        }

        $encoded = $this->encodeJson([
            'version'      => self::SCHEMA_VERSION,
            'created_with' => self::CREATED_WITH,
        ]);

        return [$this->setNxStringValue($this->schemaKey, $encoded), null];
    }

    /**
     * Validates stored schema metadata and migrates older versions with compare-and-set.
     *
     * @throws RepositoryException
     */
    private function validateOrMigrateSchema(string $raw): bool
    {
        $data    = $this->decodeJsonObject($raw, self::SCHEMA_METADATA_CONTEXT);
        $version = $this->requireFieldInt($data, 'version', self::SCHEMA_METADATA_CONTEXT);

        if ($version < 0) {
            throw new RepositoryException('Corrupt Redis repository schema metadata: schema version must be a non-negative integer.');
        }

        if ($version > self::SCHEMA_VERSION) {
            throw new RepositorySchemaMismatchException(self::SCHEMA_VERSION, $version);
        }

        $this->assertAllowedKeys($data, ['version', 'created_with'], self::SCHEMA_METADATA_CONTEXT);

        if ($version < self::SCHEMA_VERSION) {
            $this->assertValidCreatedWith($data, allowDefault: true);

            $encoded = $this->encodeJson([
                'version'      => self::SCHEMA_VERSION,
                'created_with' => self::CREATED_WITH,
            ]);

            return $this->evaluateLuaScript(self::COMPARE_AND_SET_LUA, [$this->schemaKey], [$raw, $encoded]) === 1;
        }

        $this->assertValidCreatedWith($data, allowDefault: false);

        return true;
    }

    /**
     * Validates the created_with marker of stored schema metadata.
     *
     * @param array<string, mixed> $data
     * @throws RepositoryException
     */
    private function assertValidCreatedWith(array $data, bool $allowDefault): void
    {
        if ($allowDefault && !array_key_exists('created_with', $data)) {
            return;
        }

        $createdWith = $this->requireFieldString($data, 'created_with', self::SCHEMA_METADATA_CONTEXT);

        if ($createdWith === '') {
            throw new RepositoryException('Corrupt Redis repository schema metadata: created_with must not be empty.');
        }
    }

    /**
     * Determines whether any Redis key exists under the repository prefix without valid schema metadata.
     *
     * @throws RepositoryException
     */
    private function hasExistingPrefixKeyWithoutSchema(): bool
    {
        $iterator = null;
        $pattern  = $this->escapeRedisGlob($this->keyPrefix . '{') . '*';

        do {
            $keys = $this->guardRedisCommand(
                function () use (&$iterator, $pattern): mixed {
                    return $this->connection->scan($iterator, $pattern, 100);
                },
                'SCAN'
            );

            if (is_array($keys)) {
                foreach ($keys as $key) {
                    $key = (string) $key;

                    if ($key === $this->schemaKey || !str_starts_with($key, $this->keyPrefix)) {
                        continue;
                    }

                    $suffix = substr($key, strlen($this->keyPrefix));

                    if (preg_match('/^\\{[0-9a-f]{64}\\}:(?:meta|state|outgoing|incoming|subscriptions|sequences)$/', $suffix) === 1) {
                        return true;
                    }
                }
            }
        } while (is_int($iterator) && $iterator > 0);

        return false;
    }

    /**
     * Escapes Redis glob metacharacters so a literal prefix can be used in a SCAN MATCH pattern.
     */
    private function escapeRedisGlob(string $value): string
    {
        return str_replace(['\\', '*', '?', '[', ']'], ['\\\\', '\\*', '\\?', '\\[', '\\]'], $value);
    }

    /**
     * Encodes a pending outgoing record as a JSON object.
     */
    private function encodePendingOutgoing(PendingOutgoing $record): string
    {
        return $this->encodeJson($this->encodePendingOutgoingData($record));
    }

    /**
     * Builds the storable field array for a pending outgoing record.
     *
     * @return array<string, mixed>
     */
    private function encodePendingOutgoingData(PendingOutgoing $record): array
    {
        $data = [
            'messageId'     => $record->messageId,
            'kind'          => $record->kind->value,
            'state'         => $record->state->value,
            'sequence'      => $record->sequence,
            'sendAttempts'  => $record->sendAttempts,
            'lastSentAt'    => $this->toStorageMicroseconds($record->lastSentAt),
            'pubRecSequence' => $record->pubRecSequence,
        ];

        if ($record instanceof PendingPublish) {
            $data['topicName']        = $record->topicName;
            $data['payload']          = base64_encode($record->payload);
            $data['qualityOfService'] = $record->qualityOfService;
            $data['retain']           = $record->retain;
            $data['publishOptions']   = $record->publishOptions === null
                ? null
                : $this->encodePublishOptionsData($record->publishOptions);
            $data['expiresAt']        = $this->toStorageMicroseconds($record->expiresAt);

            return $data;
        }

        if ($record instanceof PendingSubscribe) {
            $data['subscriptions'] = array_map(
                fn (SubscriptionRecord $subscription): array => $this->encodeSubscriptionRecordData($subscription),
                array_values($record->subscriptions)
            );

            return $data;
        }

        $data['topicFilters']   = array_values($record->topicFilters);
        $data['userProperties'] = $this->encodeUserProperties($record->userProperties);

        return $data;
    }

    /**
     * Decodes a pending outgoing record from JSON, validating its hash field packet identifier.
     *
     * @throws RepositoryException
     */
    private function decodePendingOutgoing(string $json, int $expectedMessageId): PendingOutgoing
    {
        $context = sprintf('pending outgoing record [%d]', $expectedMessageId);
        $data    = $this->decodeJsonObject($json, $context);

        $required = ['messageId', 'kind', 'state', 'sequence', 'sendAttempts', 'lastSentAt', 'pubRecSequence'];

        foreach ($required as $field) {
            if (!array_key_exists($field, $data)) {
                throw new RepositoryException(sprintf('Corrupt Redis repository data: %s is missing [%s].', $context, $field));
            }
        }

        $messageId = $this->requireFieldInt($data, 'messageId', $context);

        if ($messageId !== $expectedMessageId || $messageId < 1 || $messageId > self::MAX_PACKET_IDENTIFIER) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s packet identifier does not match its hash field.', $context));
        }

        try {
            $kind = OutgoingKind::from($this->requireFieldString($data, 'kind', $context));
        } catch (\ValueError) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s kind is not a valid outgoing kind.', $context));
        }

        try {
            $state = OutgoingState::from($this->requireFieldString($data, 'state', $context));
        } catch (\ValueError) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s state is not a valid outgoing state.', $context));
        }

        $sequence       = $this->requireFieldInt($data, 'sequence', $context);
        $sendAttempts   = $this->requireFieldInt($data, 'sendAttempts', $context);
        $pubRecSequence = $this->requireNullableFieldInt($data, 'pubRecSequence', $context);
        $lastSentAt     = $this->fromStorageMicroseconds($this->requireNullableFieldInt($data, 'lastSentAt', $context));

        if ($sequence < 1 || $sequence > self::MAX_LUA_SAFE_INTEGER || $sendAttempts < 0) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s sequence or sendAttempts is out of range.', $context));
        }

        if ($pubRecSequence !== null && ($pubRecSequence < 1 || $pubRecSequence > self::MAX_LUA_SAFE_INTEGER)) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s pubRecSequence is out of range.', $context));
        }

        try {
            if ($kind === OutgoingKind::PUBLISH) {
                $this->assertAllowedKeys(
                    $data,
                    array_merge($required, ['topicName', 'payload', 'qualityOfService', 'retain', 'publishOptions', 'expiresAt']),
                    $context
                );

                return $this->decodePendingPublish($data, $messageId, $state, $sequence, $sendAttempts, $lastSentAt, $pubRecSequence);
            }

            if ($kind === OutgoingKind::SUBSCRIBE) {
                $this->assertAllowedKeys($data, array_merge($required, ['subscriptions']), $context);

                if (!in_array($state, [OutgoingState::QUEUED, OutgoingState::AWAITING_ACK], true) || $pubRecSequence !== null) {
                    throw new RepositoryException(sprintf('Corrupt Redis repository data: %s pending SUBSCRIBE has an invalid state.', $context));
                }

                $rawSubscriptions = $this->requireFieldList($data, 'subscriptions', $context);
                $subscriptions    = [];

                foreach ($rawSubscriptions as $entry) {
                    if (!is_array($entry) || array_is_list($entry)) {
                        throw new RepositoryException(sprintf('Corrupt Redis repository data: %s subscription entry is malformed.', $context));
                    }

                    $subscriptions[] = $this->decodeSubscriptionRecordData($entry, $context . ' subscription');
                }

                return new PendingSubscribe(
                    messageId: $messageId,
                    state: $state,
                    sequence: $sequence,
                    sendAttempts: $sendAttempts,
                    lastSentAt: $lastSentAt,
                    subscriptions: $subscriptions
                );
            }

            $this->assertAllowedKeys($data, array_merge($required, ['topicFilters', 'userProperties']), $context);

            if (!in_array($state, [OutgoingState::QUEUED, OutgoingState::AWAITING_ACK], true) || $pubRecSequence !== null) {
                throw new RepositoryException(sprintf('Corrupt Redis repository data: %s pending UNSUBSCRIBE has an invalid state.', $context));
            }

            $filters = [];

            foreach ($this->requireFieldList($data, 'topicFilters', $context) as $filter) {
                if (!is_string($filter)) {
                    throw new RepositoryException(sprintf('Corrupt Redis repository data: %s topic filter must be a string.', $context));
                }

                $filters[] = $filter;
            }

            return new PendingUnsubscribe(
                messageId: $messageId,
                state: $state,
                sequence: $sequence,
                sendAttempts: $sendAttempts,
                lastSentAt: $lastSentAt,
                topicFilters: $filters,
                userProperties: $this->decodeUserPropertiesField($data, 'userProperties', $context)
            );
        } catch (RepositoryException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new RepositoryException(self::CORRUPT_PREFIX . $exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Decodes the publish-specific part of a pending outgoing record.
     *
     * @throws RepositoryException
     */
    private function decodePendingPublish(
        array $data,
        int $messageId,
        OutgoingState $state,
        int $sequence,
        int $sendAttempts,
        ?DateTimeImmutable $lastSentAt,
        ?int $pubRecSequence,
    ): PendingPublish
    {
        $context = sprintf('pending PUBLISH record [%d]', $messageId);
        $topic   = $this->requireFieldString($data, 'topicName', $context);
        $payload = $this->decodeBinaryValue($this->requireFieldString($data, 'payload', $context), $context . ' payload');
        $qos     = $this->requireFieldInt($data, 'qualityOfService', $context);
        $retain  = $this->requireFieldBool($data, 'retain', $context);

        if ($qos < 0 || $qos > 2) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s qualityOfService is out of range.', $context));
        }

        $allowedStates = $qos === 2
            ? [OutgoingState::QUEUED, OutgoingState::AWAITING_PUBREC, OutgoingState::AWAITING_PUBCOMP]
            : [OutgoingState::QUEUED, OutgoingState::AWAITING_ACK];

        if (!in_array($state, $allowedStates, true)) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s state does not match its quality of service.', $context));
        }

        if ($state === OutgoingState::AWAITING_PUBCOMP && $pubRecSequence === null) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s in AWAITING_PUBCOMP has no pubRecSequence.', $context));
        }

        if ($state !== OutgoingState::AWAITING_PUBCOMP && $pubRecSequence !== null) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s has a pubRecSequence in an invalid state.', $context));
        }

        $optionsData = $this->requireFieldObjectOrNull($data, 'publishOptions', $context);
        $options     = $optionsData === null ? null : $this->decodePublishOptions($optionsData, $context);

        return new PendingPublish(
            messageId: $messageId,
            state: $state,
            sequence: $sequence,
            sendAttempts: $sendAttempts,
            lastSentAt: $lastSentAt,
            pubRecSequence: $pubRecSequence,
            topicName: $topic,
            payload: $payload,
            qualityOfService: $qos,
            retain: $retain,
            publishOptions: $options,
            expiresAt: $this->fromStorageMicroseconds($this->requireNullableFieldInt($data, 'expiresAt', $context))
        );
    }

    /**
     * Encodes publish options as an associative array.
     *
     * @return array<string, mixed>
     */
    private function encodePublishOptionsData(PublishOptions $options): array
    {
        return [
            'payloadFormatIndicator' => $options->payloadFormatIndicator?->value,
            'messageExpiryInterval'  => $options->messageExpiryInterval,
            'contentType'            => $options->contentType,
            'responseTopic'          => $options->responseTopic,
            'correlationData'        => $options->correlationData === null ? null : base64_encode($options->correlationData),
            'userProperties'         => $this->encodeUserProperties($options->userProperties),
            'topicAlias'             => $options->topicAlias,
        ];
    }

    /**
     * Decodes publish options from an associative array.
     *
     * @param array<string, mixed> $data
     * @throws RepositoryException
     */
    private function decodePublishOptions(array $data, string $context): PublishOptions
    {
        $context = $context . ' publish options';
        $this->assertAllowedKeys($data, [
            'payloadFormatIndicator',
            'messageExpiryInterval',
            'contentType',
            'responseTopic',
            'correlationData',
            'userProperties',
            'topicAlias',
        ], $context);

        $payloadFormatIndicator = null;

        if ($this->requireNullableFieldInt($data, 'payloadFormatIndicator', $context) !== null) {
            $raw                    = $this->requireFieldInt($data, 'payloadFormatIndicator', $context);
            $payloadFormatIndicator = PayloadFormatIndicator::tryFrom($raw);

            if ($payloadFormatIndicator === null) {
                throw new RepositoryException(sprintf('Corrupt Redis repository data: %s payloadFormatIndicator is not a valid value.', $context));
            }
        }

        $correlationData = $this->requireNullableFieldString($data, 'correlationData', $context);

        if ($correlationData !== null) {
            $correlationData = $this->decodeBinaryValue($correlationData, $context . ' correlationData');
        }

        try {
            return new PublishOptions(
                payloadFormatIndicator: $payloadFormatIndicator,
                messageExpiryInterval: $this->requireNullableFieldInt($data, 'messageExpiryInterval', $context),
                contentType: $this->requireNullableFieldString($data, 'contentType', $context),
                responseTopic: $this->requireNullableFieldString($data, 'responseTopic', $context),
                correlationData: $correlationData,
                userProperties: $this->decodeUserPropertiesField($data, 'userProperties', $context),
                topicAlias: $this->requireNullableFieldInt($data, 'topicAlias', $context)
            );
        } catch (RepositoryException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new RepositoryException(self::CORRUPT_PREFIX . $exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Encodes a subscription record as an associative array.
     *
     * @return array<string, mixed>
     */
    private function encodeSubscriptionRecordData(SubscriptionRecord $subscription): array
    {
        return [
            'topicFilter'            => $subscription->topicFilter,
            'qualityOfService'       => $subscription->qualityOfService,
            'subscriptionIdentifier' => $subscription->subscriptionIdentifier,
            'userProperties'         => $this->encodeUserProperties($subscription->userProperties),
            'noLocal'                => $subscription->noLocal,
            'retainAsPublished'      => $subscription->retainAsPublished,
            'retainHandling'         => $subscription->retainHandling->value,
        ];
    }

    /**
     * Decodes a subscription record from an associative array.
     *
     * @param array<string, mixed> $data
     * @throws RepositoryException
     */
    private function decodeSubscriptionRecordData(array $data, string $context): SubscriptionRecord
    {
        $this->assertAllowedKeys($data, [
            'topicFilter',
            'qualityOfService',
            'subscriptionIdentifier',
            'userProperties',
            'noLocal',
            'retainAsPublished',
            'retainHandling',
        ], $context);

        $qualityOfService = $this->requireFieldInt($data, 'qualityOfService', $context);

        if ($qualityOfService < 0 || $qualityOfService > 2) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s qualityOfService is out of range.', $context));
        }

        $subscriptionIdentifier = $this->requireNullableFieldInt($data, 'subscriptionIdentifier', $context);

        if ($subscriptionIdentifier !== null && ($subscriptionIdentifier < 1 || $subscriptionIdentifier > 268_435_455)) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s subscriptionIdentifier is out of range.', $context));
        }

        $retainHandling = RetainHandling::tryFrom($this->requireFieldInt($data, 'retainHandling', $context));

        if ($retainHandling === null) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s retainHandling is not a valid value.', $context));
        }

        try {
            return new SubscriptionRecord(
                topicFilter: $this->requireFieldString($data, 'topicFilter', $context),
                qualityOfService: $qualityOfService,
                subscriptionIdentifier: $subscriptionIdentifier,
                userProperties: $this->decodeUserPropertiesField($data, 'userProperties', $context),
                noLocal: $this->requireFieldBool($data, 'noLocal', $context),
                retainAsPublished: $this->requireFieldBool($data, 'retainAsPublished', $context),
                retainHandling: $retainHandling
            );
        } catch (RepositoryException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new RepositoryException(self::CORRUPT_PREFIX . $exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Encodes an active subscription together with its ordering and provenance metadata.
     */
    private function encodeActiveSubscription(
        SubscriptionRecord $subscription,
        int $sequence,
        ?int $sourceSequence,
        bool $provisional,
    ): string
    {
        $data                   = $this->encodeSubscriptionRecordData($subscription);
        $data['sequence']       = $sequence;
        $data['sourceSequence'] = $sourceSequence;
        $data['provisional']    = $provisional;

        return $this->encodeJson($data);
    }

    /**
     * Decodes an active subscription from its hash field and JSON value.
     *
     * @return array{record: SubscriptionRecord, sequence: int, sourceSequence: ?int, provisional: bool}
     * @throws RepositoryException
     */
    private function decodeActiveSubscription(string $topicFilter, string $json): array
    {
        $context = sprintf('active subscription [%s]', $topicFilter);
        $data    = $this->decodeJsonObject($json, $context);

        $this->assertAllowedKeys($data, [
            'topicFilter',
            'qualityOfService',
            'subscriptionIdentifier',
            'userProperties',
            'noLocal',
            'retainAsPublished',
            'retainHandling',
            'sequence',
            'sourceSequence',
            'provisional',
        ], $context);

        $recordKeys = [
            'topicFilter',
            'qualityOfService',
            'subscriptionIdentifier',
            'userProperties',
            'noLocal',
            'retainAsPublished',
            'retainHandling',
        ];
        $recordData = array_intersect_key($data, array_flip($recordKeys));
        $record     = $this->decodeSubscriptionRecordData($recordData, $context);

        if ($record->topicFilter !== $topicFilter) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s topic filter does not match its hash field.', $context));
        }

        $sequence       = $this->requireFieldInt($data, 'sequence', $context);
        $sourceSequence = $this->requireNullableFieldInt($data, 'sourceSequence', $context);

        if ($sequence < 1 || $sequence > self::MAX_LUA_SAFE_INTEGER) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s sequence is out of range.', $context));
        }

        if ($sourceSequence !== null && ($sourceSequence < 1 || $sourceSequence > self::MAX_LUA_SAFE_INTEGER)) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s sourceSequence is out of range.', $context));
        }

        return [
            'record'         => $record,
            'sequence'       => $sequence,
            'sourceSequence' => $sourceSequence,
            'provisional'    => $this->requireFieldBool($data, 'provisional', $context),
        ];
    }

    /**
     * Encodes a pending incoming record as JSON.
     */
    private function encodePendingIncoming(PendingIncomingPublish $incoming): string
    {
        $message    = $incoming->message;
        $properties = $message->properties;

        $data = [
            'messageId' => $incoming->messageId,
            'message'   => [
                'topic'            => $message->topic,
                'payload'          => base64_encode($message->payload),
                'qualityOfService' => $message->qualityOfService,
                'duplicate'        => $message->duplicate,
                'retain'           => $message->retain,
                'packetId'         => $message->packetId,
                'properties'       => [
                    'payloadFormatIndicator'    => $properties->payloadFormatIndicator?->value,
                    'messageExpiryInterval'     => $properties->messageExpiryInterval,
                    'contentType'               => $properties->contentType,
                    'responseTopic'             => $properties->responseTopic,
                    'correlationData'           => $properties->correlationData === null ? null : base64_encode($properties->correlationData),
                    'userProperties'            => $this->encodeUserProperties($properties->userProperties),
                    'topicAlias'                => $properties->topicAlias,
                    'subscriptionIdentifiers'   => array_values($properties->subscriptionIdentifiers),
                ],
            ],
            'expiresAt'             => $this->toStorageMicroseconds($incoming->expiresAt),
            'matchingSubscriptions' => array_map(
                fn (SubscriptionRecord $subscription): array => $this->encodeSubscriptionRecordData($subscription),
                array_values($incoming->matchingSubscriptions)
            ),
            'receivedAt'            => UtcTime::fromDateTimeImmutable($incoming->receivedAt)->toMicroseconds(),
        ];

        return $this->encodeJson($data);
    }

    /**
     * Decodes a pending incoming record from JSON, validating its hash field packet identifier.
     *
     * @throws RepositoryException
     */
    private function decodePendingIncoming(string $json, int $expectedMessageId): PendingIncomingPublish
    {
        $context = sprintf('pending incoming record [%d]', $expectedMessageId);
        $data    = $this->decodeJsonObject($json, $context);

        $this->assertAllowedKeys($data, ['messageId', 'message', 'expiresAt', 'matchingSubscriptions', 'receivedAt'], $context);

        $messageId = $this->requireFieldInt($data, 'messageId', $context);

        if ($messageId !== $expectedMessageId || $messageId < 1 || $messageId > self::MAX_PACKET_IDENTIFIER) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s packet identifier does not match its hash field.', $context));
        }

        $messageData = $this->requireFieldObject($data, 'message', $context);
        $this->assertAllowedKeys(
            $messageData,
            ['topic', 'payload', 'qualityOfService', 'duplicate', 'retain', 'packetId', 'properties'],
            $context . self::MESSAGE_CONTEXT_SUFFIX
        );

        $propertiesData = $this->requireFieldObject($messageData, 'properties', $context . self::MESSAGE_CONTEXT_SUFFIX);
        $properties     = $this->decodePublishProperties($propertiesData, $context . self::MESSAGE_CONTEXT_SUFFIX);

        try {
            $message = new ReceivedMessage(
                topic: $this->requireFieldString($messageData, 'topic', $context . self::MESSAGE_CONTEXT_SUFFIX),
                payload: $this->decodeBinaryValue(
                    $this->requireFieldString($messageData, 'payload', $context . self::MESSAGE_CONTEXT_SUFFIX),
                    $context . ' payload'
                ),
                qualityOfService: $this->requireFieldInt($messageData, 'qualityOfService', $context . self::MESSAGE_CONTEXT_SUFFIX),
                duplicate: $this->requireFieldBool($messageData, 'duplicate', $context . self::MESSAGE_CONTEXT_SUFFIX),
                retain: $this->requireFieldBool($messageData, 'retain', $context . self::MESSAGE_CONTEXT_SUFFIX),
                packetId: $this->requireNullableFieldInt($messageData, 'packetId', $context . self::MESSAGE_CONTEXT_SUFFIX),
                properties: $properties
            );

            $subscriptions = [];

            foreach ($this->requireFieldList($data, 'matchingSubscriptions', $context) as $entry) {
                if (!is_array($entry) || array_is_list($entry)) {
                    throw new RepositoryException(sprintf('Corrupt Redis repository data: %s matching subscription entry is malformed.', $context));
                }

                $subscriptions[] = $this->decodeSubscriptionRecordData($entry, $context . ' matching subscription');
            }

            return new PendingIncomingPublish(
                messageId: $messageId,
                message: $message,
                expiresAt: $this->fromStorageMicroseconds($this->requireNullableFieldInt($data, 'expiresAt', $context)),
                matchingSubscriptions: $subscriptions,
                receivedAt: $this->fromStorageMicroseconds($this->requireFieldInt($data, 'receivedAt', $context)) ?? new DateTimeImmutable('@0')
            );
        } catch (RepositoryException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new RepositoryException(self::CORRUPT_PREFIX . $exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Decodes publish properties from an associative array.
     *
     * @param array<string, mixed> $data
     * @throws RepositoryException
     */
    private function decodePublishProperties(array $data, string $context): PublishProperties
    {
        $context = $context . ' properties';
        $this->assertAllowedKeys($data, [
            'payloadFormatIndicator',
            'messageExpiryInterval',
            'contentType',
            'responseTopic',
            'correlationData',
            'userProperties',
            'topicAlias',
            'subscriptionIdentifiers',
        ], $context);

        $payloadFormatIndicator = null;

        if ($this->requireNullableFieldInt($data, 'payloadFormatIndicator', $context) !== null) {
            $payloadFormatIndicator = PayloadFormatIndicator::tryFrom($this->requireFieldInt($data, 'payloadFormatIndicator', $context));

            if ($payloadFormatIndicator === null) {
                throw new RepositoryException(sprintf('Corrupt Redis repository data: %s payloadFormatIndicator is not a valid value.', $context));
            }
        }

        $correlationData = $this->requireNullableFieldString($data, 'correlationData', $context);

        if ($correlationData !== null) {
            $correlationData = $this->decodeBinaryValue($correlationData, $context . ' correlationData');
        }

        $identifiers = [];

        foreach ($this->requireFieldList($data, 'subscriptionIdentifiers', $context) as $identifier) {
            if (!is_int($identifier) || $identifier < 1 || $identifier > 268_435_455) {
                throw new RepositoryException(sprintf('Corrupt Redis repository data: %s subscription identifier is out of range.', $context));
            }

            $identifiers[] = $identifier;
        }

        try {
            return new PublishProperties(
                payloadFormatIndicator: $payloadFormatIndicator,
                messageExpiryInterval: $this->requireNullableFieldInt($data, 'messageExpiryInterval', $context),
                contentType: $this->requireNullableFieldString($data, 'contentType', $context),
                responseTopic: $this->requireNullableFieldString($data, 'responseTopic', $context),
                correlationData: $correlationData,
                userProperties: $this->decodeUserPropertiesField($data, 'userProperties', $context),
                topicAlias: $this->requireNullableFieldInt($data, 'topicAlias', $context),
                subscriptionIdentifiers: $identifiers
            );
        } catch (RepositoryException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new RepositoryException(self::CORRUPT_PREFIX . $exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Encodes session metadata as JSON.
     */
    private function encodeSessionMetadata(SessionMetadata $metadata): string
    {
        return $this->encodeJson([
            'protocolFamily'         => $metadata->descriptor->protocolFamily->value,
            'protocolVersion'        => $metadata->descriptor->protocolVersion,
            'clientId'               => $metadata->descriptor->clientId,
            'serverIdentity'         => $metadata->descriptor->serverIdentity,
            'sessionExpiryInterval'  => $metadata->sessionExpiryInterval,
            'sessionExpiresAt'       => $this->toStorageMicroseconds($metadata->sessionExpiresAt),
            'lastConnectedAt'        => $this->toStorageMicroseconds($metadata->lastConnectedAt),
        ]);
    }

    /**
     * Decodes session metadata from JSON.
     *
     * @throws RepositoryException
     */
    private function decodeSessionMetadata(string $json): SessionMetadata
    {
        $context = 'session metadata';
        $data    = $this->decodeJsonObject($json, $context);

        $this->assertAllowedKeys($data, [
            'protocolFamily',
            'protocolVersion',
            'clientId',
            'serverIdentity',
            'sessionExpiryInterval',
            'sessionExpiresAt',
            'lastConnectedAt',
        ], $context);

        try {
            $family = ProtocolFamily::from($this->requireFieldString($data, 'protocolFamily', $context));
        } catch (\ValueError) {
            throw new RepositoryException('Corrupt Redis repository data: session metadata protocol family is not valid.');
        }

        try {
            return new SessionMetadata(
                descriptor: new SessionDescriptor(
                    protocolFamily: $family,
                    protocolVersion: $this->requireFieldString($data, 'protocolVersion', $context),
                    clientId: $this->requireFieldString($data, 'clientId', $context),
                    serverIdentity: $this->requireFieldString($data, 'serverIdentity', $context)
                ),
                sessionExpiryInterval: $this->requireNullableFieldInt($data, 'sessionExpiryInterval', $context),
                sessionExpiresAt: $this->fromStorageMicroseconds($this->requireNullableFieldInt($data, 'sessionExpiresAt', $context)),
                lastConnectedAt: $this->fromStorageMicroseconds($this->requireNullableFieldInt($data, 'lastConnectedAt', $context))
            );
        } catch (RepositoryException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new RepositoryException(self::CORRUPT_PREFIX . $exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Encodes user properties as a JSON-compatible list of `[name, value]` pairs.
     *
     * @param UserProperty[] $properties
     * @return array<int, array{0: string, 1: string}>
     */
    private function encodeUserProperties(array $properties): array
    {
        $pairs = [];

        foreach ($properties as $property) {
            if (!$property instanceof UserProperty) {
                throw new \InvalidArgumentException('User properties must be UserProperty instances.');
            }

            $pairs[] = [$property->name, $property->value];
        }

        return $pairs;
    }

    /**
     * Decodes the user properties field from an associative array.
     *
     * @param array<string, mixed> $data
     * @return UserProperty[]
     * @throws RepositoryException
     */
    private function decodeUserPropertiesField(array $data, string $field, string $context): array
    {
        $properties = [];

        foreach ($this->requireFieldList($data, $field, $context) as $entry) {
            if (!is_array($entry) || !array_is_list($entry) || count($entry) !== 2 || !is_string($entry[0]) || !is_string($entry[1])) {
                throw new RepositoryException(sprintf('Corrupt Redis repository data: %s user property entry is malformed.', $context));
            }

            try {
                $properties[] = new UserProperty($entry[0], $entry[1]);
            } catch (\InvalidArgumentException $exception) {
                throw new RepositoryException(sprintf('Corrupt Redis repository data: %s user property is invalid.', $context), 0, $exception);
            }
        }

        return $properties;
    }

    /**
     * Decodes a base64-encoded binary value.
     *
     * @throws RepositoryException
     */
    private function decodeBinaryValue(string $encoded, string $context): string
    {
        $decoded = base64_decode($encoded, true);

        if ($decoded === false) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s is not valid base64.', $context));
        }

        return $decoded;
    }

    /**
     * Encodes a JSON-serializable array.
     *
     * @param array<string, mixed> $data
     * @throws RepositoryException
     */
    private function encodeJson(array $data): string
    {
        try {
            return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new RepositoryException('Could not encode repository data for storage: ' . $exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Decodes a JSON object into an associative array.
     *
     * @return array<string, mixed>
     * @throws RepositoryException
     */
    private function decodeJsonObject(string $json, string $context): array
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s is not valid JSON.', $context), 0, $exception);
        }

        if (!is_array($data) || array_is_list($data)) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s is not a JSON object.', $context));
        }

        return $data;
    }

    /**
     * Ensures a decoded JSON object contains only the allowed keys.
     *
     * @param array<string, mixed> $data
     * @param string[] $allowedKeys
     * @throws RepositoryException
     */
    private function assertAllowedKeys(array $data, array $allowedKeys, string $context): void
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, $allowedKeys, true)) {
                throw new RepositoryException(sprintf('Corrupt Redis repository data: %s contains unexpected field [%s].', $context, (string) $key));
            }
        }
    }

    /**
     * Requires a field holding a JSON object.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     * @throws RepositoryException
     */
    private function requireFieldObject(array $data, string $field, string $context): array
    {
        $value = $this->requireField($data, $field, $context);

        if (!is_array($value) || array_is_list($value)) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s field [%s] must be a JSON object.', $context, $field));
        }

        return $value;
    }

    /**
     * Requires an optional field holding a JSON object or null.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null
     * @throws RepositoryException
     */
    private function requireFieldObjectOrNull(array $data, string $field, string $context): ?array
    {
        $value = $this->requireField($data, $field, $context);

        if ($value === null) {
            return null;
        }

        if (!is_array($value) || array_is_list($value)) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s field [%s] must be a JSON object or null.', $context, $field));
        }

        return $value;
    }

    /**
     * Requires a field holding a JSON list.
     *
     * @param array<string, mixed> $data
     * @return array<int, mixed>
     * @throws RepositoryException
     */
    private function requireFieldList(array $data, string $field, string $context): array
    {
        $value = $this->requireField($data, $field, $context);

        if (!is_array($value) || !array_is_list($value)) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s field [%s] must be a JSON list.', $context, $field));
        }

        return $value;
    }

    /**
     * Requires a field holding an integer.
     *
     * @param array<string, mixed> $data
     * @throws RepositoryException
     */
    private function requireFieldInt(array $data, string $field, string $context): int
    {
        $value = $this->requireField($data, $field, $context);

        if (!is_int($value)) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s field [%s] must be an integer.', $context, $field));
        }

        return $value;
    }

    /**
     * Requires a field holding an integer or null.
     *
     * @param array<string, mixed> $data
     * @throws RepositoryException
     */
    private function requireNullableFieldInt(array $data, string $field, string $context): ?int
    {
        $value = $this->requireField($data, $field, $context);

        if ($value === null) {
            return null;
        }

        if (!is_int($value)) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s field [%s] must be an integer or null.', $context, $field));
        }

        return $value;
    }

    /**
     * Requires a field holding a string.
     *
     * @param array<string, mixed> $data
     * @throws RepositoryException
     */
    private function requireFieldString(array $data, string $field, string $context): string
    {
        $value = $this->requireField($data, $field, $context);

        if (!is_string($value)) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s field [%s] must be a string.', $context, $field));
        }

        return $value;
    }

    /**
     * Requires a field holding a string or null.
     *
     * @param array<string, mixed> $data
     * @throws RepositoryException
     */
    private function requireNullableFieldString(array $data, string $field, string $context): ?string
    {
        $value = $this->requireField($data, $field, $context);

        if ($value === null) {
            return null;
        }

        if (!is_string($value)) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s field [%s] must be a string or null.', $context, $field));
        }

        return $value;
    }

    /**
     * Requires a field holding a boolean.
     *
     * @param array<string, mixed> $data
     * @throws RepositoryException
     */
    private function requireFieldBool(array $data, string $field, string $context): bool
    {
        $value = $this->requireField($data, $field, $context);

        if (!is_bool($value)) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s field [%s] must be a boolean.', $context, $field));
        }

        return $value;
    }

    /**
     * Requires a field to exist in a decoded JSON object.
     *
     * @param array<string, mixed> $data
     * @throws RepositoryException
     */
    private function requireField(array $data, string $field, string $context): mixed
    {
        if (!array_key_exists($field, $data)) {
            throw new RepositoryException(sprintf('Corrupt Redis repository data: %s is missing field [%s].', $context, $field));
        }

        return $data[$field];
    }

    /**
     * Validates a quality-of-service value before it is stored.
     *
     * @throws \InvalidArgumentException
     */
    private function validateQualityOfService(int $qualityOfService, string $context): void
    {
        if (!in_array($qualityOfService, [0, 1, 2], true)) {
            throw new \InvalidArgumentException(sprintf(
                '%s quality of service must be 0, 1 or 2; got %d.',
                $context,
                $qualityOfService
            ));
        }
    }

    /**
     * Validates a subscription record before it is stored.
     *
     * @throws \InvalidArgumentException
     */
    private function validateSubscriptionRecord(mixed $subscription, string $context): SubscriptionRecord
    {
        if (!$subscription instanceof SubscriptionRecord) {
            throw new \InvalidArgumentException(sprintf('%s may only contain SubscriptionRecord instances.', $context));
        }

        $this->validateQualityOfService($subscription->qualityOfService, $context . ' subscription');

        if ($subscription->subscriptionIdentifier !== null
            && ($subscription->subscriptionIdentifier < 1 || $subscription->subscriptionIdentifier > 268_435_455)
        ) {
            throw new \InvalidArgumentException(sprintf(
                '%s subscription identifier must be between 1 and 268435455; got %d.',
                $context,
                $subscription->subscriptionIdentifier
            ));
        }

        foreach ($subscription->userProperties as $userProperty) {
            if (!$userProperty instanceof UserProperty) {
                throw new \InvalidArgumentException(sprintf('%s user properties must be UserProperty instances.', $context));
            }
        }

        return $subscription;
    }

    /**
     * Validates a pending incoming publish before it is stored.
     *
     * @throws \InvalidArgumentException
     */
    private function validatePendingIncoming(PendingIncomingPublish $incoming): void
    {
        if ($incoming->messageId < 1 || $incoming->messageId > self::MAX_PACKET_IDENTIFIER) {
            throw new \InvalidArgumentException(sprintf(
                'A pending incoming packet identifier must be between 1 and %d; got %d.',
                self::MAX_PACKET_IDENTIFIER,
                $incoming->messageId
            ));
        }

        $this->validateQualityOfService($incoming->message->qualityOfService, 'A pending incoming PUBLISH');

        $messagePacketId = $incoming->message->packetId;

        if ($messagePacketId !== null && ($messagePacketId < 1 || $messagePacketId > self::MAX_PACKET_IDENTIFIER)) {
            throw new \InvalidArgumentException(sprintf(
                'A pending incoming PUBLISH packet identifier must be between 1 and %d; got %d.',
                self::MAX_PACKET_IDENTIFIER,
                $messagePacketId
            ));
        }

        foreach ($incoming->matchingSubscriptions as $subscription) {
            $this->validateSubscriptionRecord($subscription, 'A pending incoming subscription snapshot');
        }
    }

    /**
     * Converts an optional UTC timestamp to storage microseconds.
     */
    private function toStorageMicroseconds(?DateTimeImmutable $dateTime): ?int
    {
        return $dateTime === null ? null : UtcTime::fromDateTimeImmutable($dateTime)->toMicroseconds();
    }

    /**
     * Converts optional storage microseconds back into a UTC DateTimeImmutable.
     */
    private function fromStorageMicroseconds(?int $microseconds): ?DateTimeImmutable
    {
        return $microseconds === null ? null : UtcTime::fromMicroseconds($microseconds)->toDateTimeImmutable();
    }

    /**
     * Gets a string value from Redis, returning null when the key does not exist.
     *
     * @throws RepositoryException
     */
    private function getStringValue(string $key): ?string
    {
        $this->clearLastError();
        $value = $this->guardRedisCommand(fn (): mixed => $this->connection->get($key), 'GET', $key);

        if (is_string($value)) {
            return $value;
        }

        if ($value === false) {
            if ($this->currentError() !== null) {
                throw $this->translateRedisError('GET', $key);
            }

            return null;
        }

        throw new RepositoryException(sprintf('Corrupt Redis repository data: key [%s] is not a string value.', $key));
    }

    /**
     * Sets a string value only when the key does not exist yet.
     *
     * @throws RepositoryException
     */
    private function setNxStringValue(string $key, string $value): bool
    {
        $this->clearLastError();
        $result = $this->guardRedisCommand(fn (): mixed => $this->connection->setNx($key, $value), 'SETNX', $key);

        if ($result === false) {
            if ($this->currentError() !== null) {
                throw $this->translateRedisError('SETNX', $key);
            }

            return false;
        }

        if (!is_bool($result)) {
            throw new RepositoryException(sprintf('Redis repository storage error: unexpected SETNX result for key [%s].', $key));
        }

        return $result;
    }

    /**
     * Reads all fields of a Redis hash, validating its key type.
     *
     * @return array<string, string>
     * @throws RepositoryException
     */
    private function hGetAllValues(string $key): array
    {
        $this->clearLastError();
        $result = $this->guardRedisCommand(fn (): mixed => $this->connection->hGetAll($key), 'HGETALL', $key);

        if ($result === false) {
            throw $this->translateRedisError('HGETALL', $key);
        }

        if (!is_array($result)) {
            throw new RepositoryException(sprintf('Redis repository storage error: unexpected HGETALL result for key [%s].', $key));
        }

        $fields = [];

        foreach ($result as $field => $value) {
            if (!is_string($value)) {
                throw new RepositoryException(sprintf(
                    'Corrupt Redis repository data: hash key [%s] field [%s] is not a string.',
                    $key,
                    (string) $field
                ));
            }

            $fields[(string) $field] = $value;
        }

        return $fields;
    }

    /**
     * Reads a single hash field, returning null when the key or field does not exist.
     *
     * @throws RepositoryException
     */
    private function hGetValue(string $key, string $field): ?string
    {
        $this->clearLastError();
        $result = $this->guardRedisCommand(fn (): mixed => $this->connection->hGet($key, $field), 'HGET', $key);

        if (is_string($result)) {
            return $result;
        }

        if ($result === false) {
            if ($this->currentError() !== null) {
                throw $this->translateRedisError('HGET', $key);
            }

            return null;
        }

        throw new RepositoryException(sprintf('Corrupt Redis repository data: hash key [%s] field [%s] is not a string.', $key, $field));
    }

    /**
     * Deletes one or more Redis keys atomically.
     *
     * @param string[] $keys
     * @throws RepositoryException
     */
    private function deleteKeys(array $keys): void
    {
        if ($keys === []) {
            return;
        }

        $this->clearLastError();
        $result = $this->guardRedisCommand(fn (): mixed => $this->connection->del($keys), 'DEL', implode(',', $keys));

        if ($result === false) {
            throw $this->translateRedisError('DEL', implode(',', $keys));
        }
    }

    /**
     * Watches the given keys for optimistic transaction execution.
     *
     * @param string[] $keys
     * @throws RepositoryException
     */
    private function watchKeys(array $keys): void
    {
        $this->clearLastError();
        $result = $this->guardRedisCommand(fn (): mixed => $this->connection->watch($keys), 'WATCH', implode(',', $keys));

        if ($result === false) {
            throw $this->translateRedisError('WATCH', implode(',', $keys));
        }
    }

    /**
     * Releases all current WATCH registrations.
     */
    private function unwatchKeys(): void
    {
        $this->connection->unwatch();
    }

    /**
     * Starts a MULTI transaction.
     *
     * @throws RepositoryException
     */
    private function startMulti(): void
    {
        $this->clearLastError();
        $result = $this->guardRedisCommand(fn (): mixed => $this->connection->multi(), 'MULTI');

        if ($result === false) {
            throw $this->translateRedisError('MULTI');
        }
    }

    /**
     * Executes the current MULTI transaction, returning null on a WATCH conflict.
     *
     * @return array<int, mixed>|null
     * @throws RepositoryException
     */
    private function execTransaction(): ?array
    {
        $this->clearLastError();
        $result = $this->guardRedisCommand(fn (): mixed => $this->connection->exec(), 'EXEC');

        if ($result === false) {
            if ($this->currentError() !== null) {
                throw $this->translateRedisError('EXEC');
            }

            return null;
        }

        if (!is_array($result)) {
            throw new RepositoryException('Redis repository storage error: unexpected EXEC result.');
        }

        return $result;
    }

    /**
     * Clears the client's last Redis error string when supported.
     */
    private function clearLastError(): void
    {
        if (method_exists($this->connection, 'clearLastError')) {
            $this->connection->clearLastError();
        }
    }

    /**
     * Returns the client's last Redis error string, when present.
     */
    private function currentError(): ?string
    {
        if (!method_exists($this->connection, 'getLastError')) {
            return null;
        }

        $error = $this->connection->getLastError();

        return is_string($error) && $error !== '' ? $error : null;
    }

    /**
     * Executes a Redis client call and translates client-level failures into repository exceptions.
     *
     * @template T
     * @param callable(): T $command
     * @return T
     * @throws RepositoryException
     */
    private function guardRedisCommand(callable $command, string $operation, string $key = ''): mixed
    {
        try {
            return $command();
        } catch (RepositoryException $exception) {
            throw $exception;
        } catch (\InvalidArgumentException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            $suffix = $key === '' ? '' : sprintf(' for key [%s]', $key);

            throw new RepositoryException(
                sprintf('Redis repository storage error during %s%s: %s', $operation, $suffix, $exception->getMessage()),
                0,
                $exception
            );
        }
    }

    /**
     * Translates the current Redis error into a repository exception.
     */
    private function translateRedisError(string $operation, string $key = ''): RepositoryException
    {
        $error = $this->currentError() ?? 'unknown Redis error';
        $this->clearLastError();
        $suffix = $key === '' ? '' : sprintf(' for key [%s]', $key);

        if (stripos($error, 'WRONGTYPE') !== false) {
            return new RepositoryException(sprintf(
                'Corrupt Redis repository data: unexpected Redis key type during %s%s (%s).',
                $operation,
                $suffix,
                $error
            ));
        }

        return new RepositoryException(sprintf('Redis repository storage error during %s%s: %s', $operation, $suffix, $error));
    }

    /**
     * Rejects a key that exists with a type other than sorted set.
     *
     * @throws RepositoryException
     */
    private function assertSequenceIndexOrMissing(string $key): void
    {
        $type = $this->keyType($key);

        if ($type !== 'none' && $type !== 'zset') {
            throw new RepositoryException(sprintf(
                self::CORRUPT_PREFIX . self::CORRUPT_UNEXPECTED_KEY_TYPE,
                $key,
                $type
            ));
        }
    }

    /**
     * Returns the number of live sequences in the sequence sorted set (`0` for a missing key).
     *
     * @throws RepositoryException
     */
    private function sequenceCount(string $key): int
    {
        $this->clearLastError();
        $result = $this->guardRedisCommand(
            fn (): mixed => $this->connection->zCard($key),
            'ZCARD',
            $key
        );

        if ($result === false) {
            if ($this->currentError() !== null) {
                throw $this->translateRedisError('ZCARD', $key);
            }

            return 0;
        }

        if (!is_int($result)) {
            throw new RepositoryException(sprintf('Redis repository storage error: unexpected ZCARD result for key [%s].', $key));
        }

        return $result;
    }

    /**
     * Returns whether one sequence number is currently registered as live.
     *
     * @throws RepositoryException
     */
    private function sequenceExists(string $key, string $member): bool
    {
        $this->clearLastError();
        $result = $this->guardRedisCommand(
            fn (): mixed => $this->connection->zScore($key, $member),
            'ZSCORE',
            $key
        );

        if ($result === false) {
            if ($this->currentError() !== null) {
                throw $this->translateRedisError('ZSCORE', $key);
            }

            return false;
        }

        return true;
    }

    /**
     * Returns the highest live sequence number (`0` when the sequence index is empty).
     *
     * @throws RepositoryException
     */
    private function highestLiveSequence(string $key): int
    {
        $this->clearLastError();
        $result = $this->guardRedisCommand(
            fn (): mixed => $this->connection->zRevRange($key, 0, 0, true),
            'ZREVRANGE',
            $key
        );

        if ($result === false) {
            if ($this->currentError() !== null) {
                throw $this->translateRedisError('ZREVRANGE', $key);
            }

            return 0;
        }

        if (!is_array($result)) {
            throw new RepositoryException(sprintf('Redis repository storage error: unexpected ZREVRANGE result for key [%s].', $key));
        }

        if ($result === []) {
            return 0;
        }

        $score = reset($result);

        if (!is_int($score) && !is_float($score) && !(is_string($score) && is_numeric($score))) {
            throw new RepositoryException(self::CORRUPT_PREFIX . 'live sequence high-water mark is invalid.');
        }

        $value = (int) $score;

        if ($value < 1 || $value > self::MAX_LUA_SAFE_INTEGER || (float) $value !== (float) $score) {
            throw new RepositoryException(self::CORRUPT_PREFIX . 'live sequence high-water mark is out of range.');
        }

        return $value;
    }

    /**
     * Rejects a next-sequence counter that is lower than the highest live sequence.
     *
     * @throws RepositoryException
     */
    private function assertSequenceCounterNotStale(int $nextSequence): void
    {
        if ($this->highestLiveSequence($this->sequencesKey) > $nextSequence) {
            throw new RepositoryException(self::CORRUPT_PREFIX . self::CORRUPT_STALE_SEQUENCE);
        }
    }
}
