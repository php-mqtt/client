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
 * configurable Redis key prefix. Multiple independent sessions may share one Redis server/database
 * as long as they use distinct session namespaces or key prefixes; every key written by one
 * session uses a hash tag derived from its namespace so optimistic transactions stay single-slot.
 * All durable session state (metadata, subscriptions, pending incoming and outgoing records, and
 * reserved counters/generations) lives in one Redis hash per session; every state transition is
 * committed with a single Redis command (one `HMSET`/`DEL` or a Lua-allocated single `HSET`) inside
 * a WATCH/MULTI/EXEC transaction (or as a single Lua script for allocation) so a failed command
 * cannot leave partially applied state behind. Obsolete tombstones and superseded generations are
 * reclaimed with atomic conditional cleanup scripts after transitions commit.
 *
 * All records are stored as explicit, versionless JSON documents with binary payloads and
 * correlation data encoded as base64 and timestamps stored as UTC microseconds since the Unix epoch.
 * Single-value reads are atomic Redis commands, compound reads use single commands returning one
 * hash snapshot. Concurrent writers that invalidate a watched key are retried and eventually
 * surface as {@see RepositoryLockedException}. Storage, schema and corrupt-data problems surface as
 * {@see RepositoryException} subclasses instead of being silently skipped.
 *
 * Corruption detection during allocation is bounded: packet identifier/sequence allocation checks
 * reserved counters, mirrors and live sequence indices in constant time and scans live records only
 * when mirrored counts disagree with stored fields or the state hash is small. Out-of-band edits that
 * leave all counts, mirrors and live sequence indices consistent (for example replacing a live record
 * with a tombstone or lowering every sequence counter together) are detected when the affected record
 * or collection is read. Repository keys are owned exclusively by this repository.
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

    private const CREATED_WITH = 'php-mqtt/client RedisRepository';

    private const SUFFIX_STATE  = 'state';
    private const SUFFIX_SCHEMA = 'schema';

    private const FIELD_META                 = 'meta';
    private const FIELD_PACKET_ID_CURSOR     = '@packet_id_cursor';
    private const FIELD_NEXT_SEQUENCE        = '@next_sequence';
    private const FIELD_MAX_SEQUENCE         = '@max_sequence';
    private const FIELD_PENDING_COUNT        = '@pending_count';
    private const FIELD_PENDING_COUNT_CHECK  = '@pending_count_check';
    private const FIELD_INCOMING_COUNT       = '@incoming_count';
    private const FIELD_SUBSCRIPTION_COUNT   = '@subscription_count';
    private const FIELD_OUT_GENERATION       = '@out_generation';
    private const FIELD_IN_GENERATION        = '@in_generation';
    private const FIELD_SUB_GENERATION       = '@sub_generation';
    private const FIELD_SEQUENCE_INDEX_COUNT = '@sequence_index_count';
    private const FIELD_GENERATION_NAME      = '@generation';
    private const MAX_LUA_SAFE_INTEGER       = 9007199254740991;

    private const CORRUPT_PREFIX                    = 'Corrupt Redis repository data: ';
    private const SCHEMA_METADATA_CONTEXT           = 'schema metadata';
    private const MESSAGE_CONTEXT_SUFFIX            = ' message';
    private const NON_NEGATIVE_INTEGER_REGEX        = '/^[1-9][0-9]*$/';
    private const STATE_FIELD_MALFORMED_FORMAT      = 'Corrupt Redis repository data: state hash field [%s] is malformed.';
    private const UNKNOWN_STATE_FIELD_FORMAT        = 'Corrupt Redis repository data: unknown state hash field [%s].';
    private const COUNTERS_INVALID_OR_MISSING       = 'Corrupt Redis repository data: repository counters are invalid or missing.';
    private const GENERATION_OUT_OF_RANGE           = 'Corrupt Redis repository data: repository generation counter is out of range.';
    private const SEQUENCE_INDEX_COUNT_OUT_OF_RANGE = 'Corrupt Redis repository data: sequence index count is out of range.';

    private const RESERVED_STATE_FIELDS = [
        self::FIELD_META,
        self::FIELD_PACKET_ID_CURSOR,
        self::FIELD_NEXT_SEQUENCE,
        self::FIELD_MAX_SEQUENCE,
        self::FIELD_PENDING_COUNT,
        self::FIELD_PENDING_COUNT_CHECK,
        self::FIELD_INCOMING_COUNT,
        self::FIELD_SUBSCRIPTION_COUNT,
        self::FIELD_OUT_GENERATION,
        self::FIELD_IN_GENERATION,
        self::FIELD_SUB_GENERATION,
        self::FIELD_SEQUENCE_INDEX_COUNT,
    ];

    /**
     * Atomically allocates a packet identifier and sequence and inserts a pending outgoing record.
     *
     * KEYS[1] is the single session state hash. ARGV[1] is the pre-encoded record JSON with
     * `"messageId":null` and `"sequence":null` placeholders. All reserved counters, generations and
     * counters/mirrors are validated before any write, live collection counts are verified on
     * mismatch, live sequence indices are checked for duplicates, and the record, sequence index and
     * counters are committed by one HSET command. Returns `{0, 0}` when the pending queue is full and
     * `{-1, -1}` when stored state is corrupt.
     */
    private const ALLOCATE_PENDING_LUA = <<<'LUA'
        local state_key = KEYS[1]
        local max_id = 65535
        local max_safe = 9007199254740991

        local function parse_non_negative(raw, maximum)
            if not raw then
                return nil
            end

            if raw == '0' then
                return 0
            end

            if string.find(raw, '[^0-9]') or string.byte(raw, 1) == 48 then
                return nil
            end

            local value = tonumber(raw)

            if not value or value > maximum then
                return nil
            end

            return value
        end

        local function format_integer(value)
            if value < 100000000000000 then
                return tostring(value)
            end

            return string.format('%.0f', value)
        end

        local function count_live(pattern)
            local scan_cursor = '0'
            local count = 0

            repeat
                local reply = redis.call('HSCAN', state_key, scan_cursor, 'MATCH', pattern, 'COUNT', 500)
                scan_cursor = reply[1]
                local entries = reply[2]

                for entry = 1, #entries, 2 do
                    if entries[entry + 1] ~= '' then
                        count = count + 1
                    end
                end
            until scan_cursor == '0'

            return count
        end

        local field_count = redis.call('HLEN', state_key)
        local cursor_raw = '0'
        local sequence_raw = '0'
        local max_sequence_raw = '0'
        local pending_raw = '0'
        local pending_check_raw = '0'
        local incoming_raw = '0'
        local subscription_raw = '0'
        local out_generation_raw = '1'
        local in_generation_raw = '1'
        local sub_generation_raw = '1'
        local sequence_index_count_raw = '0'
        local has_meta = false

        if field_count > 0 then
            local counters = redis.call(
                'HMGET',
                state_key,
                '@packet_id_cursor',
                '@next_sequence',
                '@max_sequence',
                '@pending_count',
                '@pending_count_check',
                '@incoming_count',
                '@subscription_count',
                '@out_generation',
                '@in_generation',
                '@sub_generation',
                '@sequence_index_count',
                'meta'
            )

            cursor_raw = counters[1]
            sequence_raw = counters[2]
            max_sequence_raw = counters[3]
            pending_raw = counters[4]
            pending_check_raw = counters[5]
            incoming_raw = counters[6]
            subscription_raw = counters[7]
            out_generation_raw = counters[8]
            in_generation_raw = counters[9]
            sub_generation_raw = counters[10]
            sequence_index_count_raw = counters[11]
            has_meta = counters[12] and counters[12] ~= false

            if not cursor_raw or not sequence_raw or not max_sequence_raw or not pending_raw or not pending_check_raw
                or not incoming_raw or not subscription_raw or not out_generation_raw or not in_generation_raw
                or not sub_generation_raw or not sequence_index_count_raw then
                return {-1, -1}
            end
        end

        local cursor = parse_non_negative(cursor_raw, max_id)
        local next_sequence = parse_non_negative(sequence_raw, max_safe)
        local max_sequence = parse_non_negative(max_sequence_raw, max_safe)
        local pending_count = parse_non_negative(pending_raw, max_id)
        local pending_check = parse_non_negative(pending_check_raw, max_id)
        local incoming_count = parse_non_negative(incoming_raw, max_id)
        local subscription_count = parse_non_negative(subscription_raw, max_safe)
        local out_generation = parse_non_negative(out_generation_raw, max_safe)
        local in_generation = parse_non_negative(in_generation_raw, max_safe)
        local sub_generation = parse_non_negative(sub_generation_raw, max_safe)
        local sequence_index_count = parse_non_negative(sequence_index_count_raw, max_safe)

        if cursor == nil or next_sequence == nil or max_sequence == nil or pending_count == nil or pending_check == nil
            or incoming_count == nil or subscription_count == nil or out_generation == nil or in_generation == nil
            or sub_generation == nil or sequence_index_count == nil then
            return {-1, -1}
        end

        if next_sequence ~= max_sequence or pending_count ~= pending_check then
            return {-1, -1}
        end

        if out_generation < 1 or in_generation < 1 or sub_generation < 1 then
            return {-1, -1}
        end

        if next_sequence < pending_count or next_sequence < subscription_count then
            return {-1, -1}
        end

        local expected_fields = 0

        if field_count > 0 then
            expected_fields = 11 + pending_count + incoming_count + subscription_count + sequence_index_count

            if has_meta then
                expected_fields = expected_fields + 1
            end
        end

        if field_count ~= expected_fields or field_count <= 512 then
            if count_live('out:' .. format_integer(out_generation) .. ':*') ~= pending_count then
                return {-1, -1}
            end

            if count_live('in:' .. format_integer(in_generation) .. ':*') ~= incoming_count then
                return {-1, -1}
            end

            if count_live('sub:' .. format_integer(sub_generation) .. ':*') ~= subscription_count then
                return {-1, -1}
            end

            if count_live('seq:' .. format_integer(out_generation) .. ':*') ~= sequence_index_count then
                return {-1, -1}
            end
        end

        if pending_count >= max_id then
            return {0, 0}
        end

        local sequence = next_sequence + 1

        if sequence > max_safe then
            return {-1, -1}
        end

        local generation_text = format_integer(out_generation)
        local sequence_text = format_integer(sequence)
        local sequence_field = 'seq:' .. generation_text .. ':' .. sequence_text

        local candidate = cursor
        local selected = 0
        local selected_field = ''
        local sequence_checked = false

        for probe = 1, max_id do
            if candidate >= max_id then
                candidate = 1
            else
                candidate = candidate + 1
            end

            local candidate_field = 'out:' .. generation_text .. ':' .. format_integer(candidate)
            local existing

            if not sequence_checked then
                local pair = redis.call('HMGET', state_key, candidate_field, sequence_field)

                if pair[2] then
                    return {-1, -1}
                end

                sequence_checked = true
                existing = pair[1]
            else
                existing = redis.call('HGET', state_key, candidate_field)
            end

            if not existing or existing == '' then
                selected = candidate
                selected_field = candidate_field
                break
            end
        end

        if selected == 0 then
            return {0, 0}
        end

        local selected_text = format_integer(selected)
        local pending_text = format_integer(pending_count + 1)
        local sequence_index_text = format_integer(sequence_index_count + 1)
        local record = string.gsub(ARGV[1], '"messageId":null', '"messageId":' .. selected_text, 1)
        record = string.gsub(record, '"sequence":null', '"sequence":' .. sequence_text, 1)

        if field_count == 0 then
            redis.call(
                'HSET',
                state_key,
                selected_field,
                record,
                sequence_field,
                'o',
                '@packet_id_cursor',
                selected_text,
                '@next_sequence',
                sequence_text,
                '@max_sequence',
                sequence_text,
                '@pending_count',
                pending_text,
                '@pending_count_check',
                pending_text,
                '@incoming_count',
                incoming_raw,
                '@subscription_count',
                subscription_raw,
                '@out_generation',
                out_generation_raw,
                '@in_generation',
                in_generation_raw,
                '@sub_generation',
                sub_generation_raw,
                '@sequence_index_count',
                sequence_index_text
            )
        else
            redis.call(
                'HSET',
                state_key,
                selected_field,
                record,
                sequence_field,
                'o',
                '@packet_id_cursor',
                selected_text,
                '@next_sequence',
                sequence_text,
                '@max_sequence',
                sequence_text,
                '@pending_count',
                pending_text,
                '@pending_count_check',
                pending_text,
                '@sequence_index_count',
                sequence_index_text
            )
        end

        return {selected, sequence}
        LUA;

    /**
     * Reads the reserved session state counters in one atomic script call.
     *
     * Returns `{fieldCount, cursor, nextSequence, maxSequence, pendingCount, pendingCountCheck,
     * incomingCount, subscriptionCount, outGeneration, inGeneration, subGeneration,
     * sequenceIndexCount}` or `{-1}` when the hash exists with missing counters.
     */
    private const READ_STATE_CORE_LUA = <<<'LUA'
        local state_key = KEYS[1]
        local field_count = redis.call('HLEN', state_key)

        if field_count == 0 then
            return {0, '0', '0', '0', '0', '0', '0', '0', '1', '1', '1', '0'}
        end

        local names = {
            '@packet_id_cursor',
            '@next_sequence',
            '@max_sequence',
            '@pending_count',
            '@pending_count_check',
            '@incoming_count',
            '@subscription_count',
            '@out_generation',
            '@in_generation',
            '@sub_generation',
            '@sequence_index_count',
        }
        local result = {field_count}

        for index = 1, 11 do
            local value = redis.call('HGET', state_key, names[index])

            if not value then
                return {-1}
            end

            result[index + 1] = value
        end

        return result
        LUA;

    /**
     * Reads the reserved session state counters and one collection record in one atomic script call.
     *
     * ARGV[1] is the record kind (`meta`, `out`, `in` or `sub`) and ARGV[2] its identifier. Returns
     * status 0 for an absent state hash, 1 for a missing/tombstoned record, 2 for a found record,
     * -1 for missing reserved counters and -2 for an unknown kind, followed by the eleven counters
     * and the raw record value.
     */
    private const READ_RECORD_LUA = <<<'LUA'
        local state_key = KEYS[1]
        local kind = ARGV[1]
        local identifier = ARGV[2]
        local field_count = redis.call('HLEN', state_key)
        local names = {
            '@packet_id_cursor',
            '@next_sequence',
            '@max_sequence',
            '@pending_count',
            '@pending_count_check',
            '@incoming_count',
            '@subscription_count',
            '@out_generation',
            '@in_generation',
            '@sub_generation',
            '@sequence_index_count',
        }

        if field_count == 0 then
            return {0, '0', '0', '0', '0', '0', '0', '0', '1', '1', '1', '0', ''}
        end

        local values = {}

        for index = 1, 11 do
            local value = redis.call('HGET', state_key, names[index])

            if not value then
                return {-1}
            end

            values[index] = value
        end

        local field

        if kind == 'meta' then
            field = 'meta'
        elseif kind == 'out' then
            field = 'out:' .. values[8] .. ':' .. identifier
        elseif kind == 'in' then
            field = 'in:' .. values[9] .. ':' .. identifier
        elseif kind == 'sub' then
            field = 'sub:' .. values[10] .. ':' .. identifier
        else
            return {-2}
        end

        local raw = redis.call('HGET', state_key, field)
        local result = {}

        if not raw or (raw == '' and kind ~= 'meta') then
            result[1] = 1
        else
            result[1] = 2
        end

        for index = 1, 11 do
            result[index + 1] = values[index]
        end

        if raw then
            result[13] = raw
        else
            result[13] = ''
        end

        return result
        LUA;

    /**
     * Compare-and-set script used to migrate old schema metadata without overwriting a newer version.
     */
    private const COMPARE_AND_SET_LUA = <<<'LUA'
        local current = redis.call('GET', KEYS[1])

        if current ~= ARGV[1] then
            return 0
        end

        redis.call('SET', KEYS[1], ARGV[2])

        return 1
        LUA;

    /**
     * Deletes a field only while it still holds the expected obsolete value (e.g. an empty tombstone).
     */
    private const DELETE_IF_EQUAL_LUA = <<<'LUA'
        local current = redis.call('HGET', KEYS[1], ARGV[1])

        if current == ARGV[2] then
            return redis.call('HDEL', KEYS[1], ARGV[1])
        end

        return 0
        LUA;

    /**
     * Atomically scans the state hash and deletes tombstone or superseded-generation collection fields.
     */
    private const CLEANUP_OBSOLETE_LUA = <<<'LUA'
        local state_key = KEYS[1]
        local out_generation = redis.call('HGET', state_key, '@out_generation')
        local in_generation = redis.call('HGET', state_key, '@in_generation')
        local sub_generation = redis.call('HGET', state_key, '@sub_generation')

        if not out_generation or not in_generation or not sub_generation then
            return 0
        end

        local reserved = {
            meta = true,
            ['@packet_id_cursor'] = true,
            ['@next_sequence'] = true,
            ['@max_sequence'] = true,
            ['@pending_count'] = true,
            ['@pending_count_check'] = true,
            ['@incoming_count'] = true,
            ['@subscription_count'] = true,
            ['@out_generation'] = true,
            ['@in_generation'] = true,
            ['@sub_generation'] = true,
            ['@sequence_index_count'] = true,
        }
        local obsolete = {}
        local scan_cursor = '0'

        repeat
            local reply = redis.call('HSCAN', state_key, scan_cursor, 'COUNT', 1000)
            scan_cursor = reply[1]
            local entries = reply[2]

            for entry = 1, #entries, 2 do
                local field = entries[entry]
                local value = entries[entry + 1]

                if not reserved[field] then
                    local prefix, generation = string.match(field, '^(out):(%d+):')
                    local expected = out_generation

                    if not prefix then
                        prefix, generation = string.match(field, '^(in):(%d+):')
                        expected = in_generation
                    end

                    if not prefix then
                        prefix, generation = string.match(field, '^(sub):(%d+):')
                        expected = sub_generation
                    end

                    if not prefix then
                        prefix, generation = string.match(field, '^(seq):(%d+):')
                        expected = out_generation
                    end

                    if prefix and (value == '' or generation ~= expected) then
                        obsolete[#obsolete + 1] = field
                    end
                end
            end
        until scan_cursor == '0'

        local deleted = 0

        for start = 1, #obsolete, 500 do
            local chunk = {}

            for index = start, math.min(start + 499, #obsolete) do
                chunk[#chunk + 1] = obsolete[index]
            end

            if #chunk > 0 then
                deleted = deleted + redis.call('HDEL', state_key, unpack(chunk))
            end
        end

        return deleted
        LUA;

    /** @var \Redis */
    private object $connection;

    private string $sessionId;

    private string $keyPrefix;

    private int $watchRetries;

    private int $retryDelayMs;

    private string $schemaKey;

    private string $stateKey;

    /** @var array<string, string> */
    private array $scriptShas = [];

    /**
     * Creates a new Redis repository bound to one logical session namespace.
     *
     * The injected client must be a connected `\Redis` instance from the `ext-redis` extension.
     * The repository does not create its own connection. `$keyPrefix` is used verbatim in front of
     * every key and allows multiple independent repositories/sessions to share one Redis database.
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
        $this->schemaKey    = $keyPrefix . self::SUFFIX_SCHEMA;
        $this->stateKey     = $keyPrefix . '{' . hash('sha256', $sessionId) . '}:' . self::SUFFIX_STATE;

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
        return $this->runTransaction([$this->stateKey], function () use ($descriptor): array {
            $core     = $this->readStateCore();
            $metaJson = $this->hGetValue($this->stateKey, self::FIELD_META);
            $existing = $metaJson === null ? null : $this->decodeSessionMetadata($metaJson);

            if ($existing !== null) {
                if (!$existing->descriptor->equals($descriptor)) {
                    throw new RepositorySessionMismatchException($existing->descriptor, $descriptor);
                }

                return [$existing, null];
            }

            if (!$this->hasEmptySessionState()) {
                throw new RepositoryException('Corrupt Redis repository data: session metadata is missing while session state exists.');
            }

            $metadata = new SessionMetadata($descriptor);
            $encoded  = $this->encodeSessionMetadata($metadata);
            $fields   = $this->buildStateWrite($core, [self::FIELD_META => $encoded]);

            return [$metadata, function (object $connection) use ($fields): void {
                $connection->hMset($this->stateKey, $fields);
            },];
        });
    }

    /**
     * {@inheritDoc}
     */
    public function getSessionMetadata(): ?SessionMetadata
    {
        [, $metaJson] = $this->readStateRecord('meta', '');

        return $metaJson === null ? null : $this->decodeSessionMetadata($metaJson);
    }

    /**
     * {@inheritDoc}
     */
    public function saveSessionMetadata(SessionMetadata $metadata): void
    {
        $this->runTransaction([$this->stateKey], function () use ($metadata): array {
            $core     = $this->readStateCore();
            $metaJson = $this->hGetValue($this->stateKey, self::FIELD_META);
            $existing = $metaJson === null ? null : $this->decodeSessionMetadata($metaJson);

            if ($existing === null && !$this->hasEmptySessionState()) {
                throw new RepositoryException('Corrupt Redis repository data: session metadata is missing while session state exists.');
            }

            if ($existing !== null && !$existing->descriptor->equals($metadata->descriptor)) {
                $current     = $existing->descriptor;
                $next        = $metadata->descriptor;
                $sameBinding = $current->protocolFamily === $next->protocolFamily
                    && $current->protocolVersion === $next->protocolVersion
                    && $current->serverIdentity === $next->serverIdentity;

                // MQTT 5 brokers may assign a client identifier during CONNECT. Allow only that
                // narrow descriptor update, and only while no session-scoped state exists; any
                // pending state or subscription would otherwise become bound to a foreign session.
                if (!$sameBinding || !$this->hasEmptySessionState()) {
                    throw new RepositorySessionMismatchException($current, $next);
                }
            }

            $encoded = $this->encodeSessionMetadata($metadata);
            $fields  = $this->buildStateWrite($core, [self::FIELD_META => $encoded]);

            return [null, function (object $connection) use ($fields): void {
                $connection->hMset($this->stateKey, $fields);
            },];
        });
    }

    /**
     * {@inheritDoc}
     */
    public function reset(): void
    {
        $this->deleteKeys([$this->stateKey]);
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

        $this->runTransaction([$this->stateKey], function () use ($keepSubscriptions, $removeTopicFilters): array {
            $core = $this->readStateCore();

            if (!$core['exists']) {
                return [null, null];
            }

            $remaining = [];

            if ($keepSubscriptions) {
                $raw       = $this->hGetAllValues($this->stateKey);
                $decoded   = $this->decodeSubscriptionsFromStateRaw($raw, $core);
                $remaining = array_values(array_filter(
                    $decoded,
                    static fn (array $entry): bool => !in_array($entry['record']->topicFilter, $removeTopicFilters, true)
                ));

                usort($remaining, static function (array $left, array $right): int {
                    $comparison = $left['sequence'] <=> $right['sequence'];

                    return $comparison !== 0 ? $comparison : strcmp($left['record']->topicFilter, $right['record']->topicFilter);
                });
            }

            $nextSequence                                        = count($remaining);
            $newCore                                             = $core;
                                  $newCore['cursor']             = 0;
                                  $newCore['nextSequence']       = $nextSequence;
                                  $newCore['maxSequence']        = $nextSequence;
                                  $newCore['pendingCount']       = 0;
                                  $newCore['pendingCountCheck']  = 0;
                                  $newCore['incomingCount']      = 0;
                                  $newCore['subscriptionCount']  = $nextSequence;
                                  $newCore['outGeneration']      = $this->incrementGeneration($core['outGeneration']);
                                  $newCore['inGeneration']       = $this->incrementGeneration($core['inGeneration']);
                                  $newCore['subGeneration']      = $this->incrementGeneration($core['subGeneration']);
                                  $newCore['sequenceIndexCount'] = $nextSequence;

                                  $changes  = [];
                                  $sequence = 0;

            foreach ($remaining as $entry) {
                $sequence++;
                $field   = $this->subField($newCore['subGeneration'], $entry['record']->topicFilter);
                $encoded = $this->encodeActiveSubscription($entry['record'], $sequence, null, false);

                $changes[$field]                                                = $encoded;
                $changes[$this->seqField($newCore['outGeneration'], $sequence)] = 's';
            }

                       $fields = $this->buildStateWrite($newCore, $changes);

                       return [null, function (object $connection) use ($fields): void {
                           $connection->hMset($this->stateKey, $fields);
                       },];
        });

                   $this->cleanupObsoleteStateFields();
    }

    /**
     * {@inheritDoc}
     */
    public function clearPendingIncoming(): void
    {
        $this->runTransaction([$this->stateKey], function (): array {
            $core = $this->readStateCore();

            if (!$core['exists']) {
                return [null, null];
            }

            $newCore                  = $core;
            $newCore['incomingCount'] = 0;
            $newCore['inGeneration']  = $this->incrementGeneration($core['inGeneration']);
            $fields                   = $this->buildStateWrite($newCore);

            return [null, function (object $connection) use ($fields): void {
                $connection->hMset($this->stateKey, $fields);
            },];
        });

        $this->cleanupObsoleteStateFields();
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

        [, $json] = $this->readStateRecord('out', (string) $messageId);

        return $json === null ? null : $this->decodePendingOutgoing($json, $messageId);
    }

    /**
     * {@inheritDoc}
     */
    public function getPendingOutgoingMessages(): array
    {
        $raw = $this->hGetAllValues($this->stateKey);

        if ($raw === []) {
            return [];
        }

        $core = $this->decodeStateCoreFromRaw($raw);

        return $this->decodePendingOutgoingFromStateRaw($raw, $core);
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
        return $this->runTransaction([$this->stateKey], function () use ($messageId, $at): array {
            [$core, $json] = $this->readStateRecord('out', (string) $messageId);

            if ($json === null) {
                return [null, null];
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
            $fields  = $this->buildStateWrite($core, [$this->outField($core['outGeneration'], $messageId) => $encoded]);

            return [$updated, function (object $connection) use ($fields): void {
                $connection->hMset($this->stateKey, $fields);
            },];
        });
    }

    /**
     * {@inheritDoc}
     */
    public function markOutgoingPublishReceived(int $messageId, DateTimeImmutable $at): ?PendingPublish
    {
        return $this->runTransaction([$this->stateKey], function () use ($messageId): array {
            [$core, $json] = $this->readStateRecord('out', (string) $messageId);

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

            $pubRecSequence = $this->incrementSequence($core['nextSequence']);
                       $this->assertSequenceAvailable($core['outGeneration'], $pubRecSequence);
                       $updated                       = $record->withPublishReceived($pubRecSequence);
                       $encoded                       = $this->encodePendingOutgoing($updated);
                       $newCore                       = $core;
                       $newCore['nextSequence']       = $pubRecSequence;
                       $newCore['maxSequence']        = $pubRecSequence;
                       $newCore['sequenceIndexCount'] = $core['sequenceIndexCount'] + 1;
                       $fields                        = $this->buildStateWrite($newCore, [
                           $this->outField($core['outGeneration'], $messageId) => $encoded,
                           $this->seqField($core['outGeneration'], $pubRecSequence) => 'p',
                       ]);

            return [$updated, function (object $connection) use ($fields): void {
                $connection->hMset($this->stateKey, $fields);
            },];
        });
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
        $cleanupFields = [];

        $result = $this->runTransaction([$this->stateKey], function () use ($messageId, $expectedKind, $expectedState, &$cleanupFields): array {
            [$core, $json] = $this->readStateRecord('out', (string) $messageId);

            if ($json === null) {
                return [null, null];
            }

            $record = $this->decodePendingOutgoing($json, $messageId);

            if ($expectedKind !== null && $record->kind !== $expectedKind) {
                return [null, null];
            }

            if ($expectedState !== null && $record->state !== $expectedState) {
                return [null, null];
            }

            if ($core['pendingCount'] < 1 || $core['pendingCountCheck'] < 1) {
                throw new RepositoryException('Corrupt Redis repository data: pending outgoing count is out of range.');
            }

            $outField             = $this->outField($core['outGeneration'], $messageId);
                       $seqField  = $this->seqField($core['outGeneration'], $record->sequence);
                       $seqFields = [$seqField];

            if ($record->pubRecSequence !== null) {
                $seqFields[] = $this->seqField($core['outGeneration'], $record->pubRecSequence);
            }

            if ($core['sequenceIndexCount'] < count($seqFields)) {
                throw new RepositoryException(self::SEQUENCE_INDEX_COUNT_OUT_OF_RANGE);
            }

                       $newCore                       = $core;
                       $newCore['pendingCount']       = $core['pendingCount'] - 1;
                       $newCore['pendingCountCheck']  = $core['pendingCountCheck'] - 1;
                       $newCore['sequenceIndexCount'] = $core['sequenceIndexCount'] - count($seqFields);
                       $changes                       = [$outField => ''];

            foreach ($seqFields as $seqFieldName) {
                $changes[$seqFieldName] = '';
            }

                       $fields        = $this->buildStateWrite($newCore, $changes);
                       $cleanupFields = array_merge([$outField], $seqFields);

            return [$record, function (object $connection) use ($fields): void {
                $connection->hMset($this->stateKey, $fields);
            },];
        });

        if ($result !== null) {
            $this->deleteStateFieldsBestEffort($cleanupFields);
        }

        return $result;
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

        $cleanupFields = [];

        $result = $this->runTransaction([$this->stateKey], function () use ($messageId, $accepted, &$cleanupFields): array {
            [$core, $json] = $this->readStateRecord('out', (string) $messageId);

            if ($json === null) {
                return [null, null];
            }

            $record = $this->decodePendingOutgoing($json, $messageId);

            if (!$record instanceof PendingSubscribe) {
                return [null, null];
            }

            $state = [
                'existingActive' => [],
                'nextSequence'   => $core['nextSequence'],
                'added'          => 0,
                'seqIndexCount'  => $core['sequenceIndexCount'],
                'seqChanges'     => [],
                'updates'        => [],
            ];

            foreach ($accepted as $subscription) {
                $this->applyAcceptedSubscription($subscription, $record->sequence, $core, $state);
            }

            $nextSequence  = (int) $state['nextSequence'];
            $added         = (int) $state['added'];
            $seqIndexCount = (int) $state['seqIndexCount'];
            $seqChanges    = $state['seqChanges'];
            $updates       = $state['updates'];

            if ($core['pendingCount'] < 1 || $core['pendingCountCheck'] < 1) {
                throw new RepositoryException('Corrupt Redis repository data: pending outgoing count is out of range.');
            }

            $outField        = $this->outField($core['outGeneration'], $messageId);
            $pendingSeqField = $this->seqField($core['outGeneration'], $record->sequence);
            $seqIndexCount--;

            if ($seqIndexCount < 0) {
                throw new RepositoryException(self::SEQUENCE_INDEX_COUNT_OUT_OF_RANGE);
            }

            $seqChanges[$pendingSeqField] = '';

            $newCore                       = $core;
            $newCore['nextSequence']       = $nextSequence;
            $newCore['maxSequence']        = $nextSequence;
            $newCore['pendingCount']       = $core['pendingCount'] - 1;
            $newCore['pendingCountCheck']  = $core['pendingCountCheck'] - 1;
            $newCore['subscriptionCount']  = $core['subscriptionCount'] + $added;
            $newCore['sequenceIndexCount'] = $seqIndexCount;
            $changes                       = array_merge([$outField => ''], $seqChanges);

            foreach ($updates as $filter => $encoded) {
                $changes[$this->subField($core['subGeneration'], (string) $filter)] = $encoded;
            }

            $fields        = $this->buildStateWrite($newCore, $changes);
            $cleanupFields = array_merge([$outField], array_keys($seqChanges));

            return [$record, function (object $connection) use ($fields): void {
                $connection->hMset($this->stateKey, $fields);
            },];
        });

        if ($result !== null) {
            $this->deleteStateFieldsBestEffort($cleanupFields);
        }

        return $result;
    }

    /**
     * Applies one accepted subscription to a pending SUBSCRIBE transition.
     *
     * @param array<string, bool|int> $core
     * @param array{
     *     existingActive: array<string, array{sourceSequence: ?int, sequence: int, provisional: bool}|null>,
     *     nextSequence: int,
     *     added: int,
     *     seqIndexCount: int,
     *     seqChanges: array<string, string>,
     *     updates: array<string, string>
     * } $state
     */
    private function applyAcceptedSubscription(
        SubscriptionRecord $subscription,
        int $requestSequence,
        array $core,
        array &$state
    ): void
    {
        $filter = $subscription->topicFilter;

        if (!array_key_exists($filter, $state['existingActive'])) {
            $raw = $this->hGetValue($this->stateKey, $this->subField($core['subGeneration'], $filter));

            if ($raw === null || $raw === '') {
                $state['existingActive'][$filter] = null;
            } else {
                $decoded                          = $this->decodeActiveSubscription($filter, $raw);
                $state['existingActive'][$filter] = [
                    'sourceSequence' => $decoded['sourceSequence'],
                    'sequence'       => $decoded['sequence'],
                    'provisional'    => $decoded['provisional'],
                ];
            }
        }

        $existing = $state['existingActive'][$filter];
        $source   = $existing !== null ? ($existing['sourceSequence'] ?? 0) : 0;

        // Compare request sequences (not active ordering sequences). A late SUBACK for
        // an older request must not overwrite a record established by a newer request.
        if ($source > $requestSequence) {
            return;
        }

        $state['nextSequence'] = $this->incrementSequence($state['nextSequence']);
        $nextSequence          = $state['nextSequence'];
        $this->assertSequenceAvailable($core['outGeneration'], $nextSequence);
        $provisional = $existing !== null && $existing['provisional'];

        if ($existing === null) {
            $state['added']++;
            $state['seqIndexCount']++;
        } else {
            $oldSeqField = $this->seqField($core['outGeneration'], (int) $existing['sequence']);

            $state['seqChanges'][$oldSeqField] = '';
            $state['seqIndexCount']--;
            $state['seqIndexCount']++;
        }

        $state['seqChanges'][$this->seqField($core['outGeneration'], $nextSequence)] = 's';
        $encoded                                                                     = $this->encodeActiveSubscription(
            $subscription,
            $nextSequence,
            $requestSequence,
            $provisional
        );
        $state['updates'][$filter]                                                   = $encoded;
        $state['existingActive'][$filter]                                            = [
            'sourceSequence' => $requestSequence,
            'sequence'       => $nextSequence,
            'provisional'    => $provisional,
        ];
    }

    /**
     * {@inheritDoc}
     */
    public function completeUnsubscribe(int $messageId, array $keepTopicFilters = []): ?PendingUnsubscribe
    {
        $cleanupFields = [];

        $result = $this->runTransaction([$this->stateKey], function () use ($messageId, $keepTopicFilters, &$cleanupFields): array {
            [$core, $json] = $this->readStateRecord('out', (string) $messageId);

            if ($json === null) {
                return [null, null];
            }

            $record = $this->decodePendingOutgoing($json, $messageId);

            if (!$record instanceof PendingUnsubscribe) {
                return [null, null];
            }

            $remove  = [];
            $removed = 0;

            foreach ($record->topicFilters as $topicFilter) {
                if (in_array($topicFilter, $keepTopicFilters, true) || isset($remove[$topicFilter])) {
                    continue;
                }

                $raw = $this->hGetValue($this->stateKey, $this->subField($core['subGeneration'], $topicFilter));

                if ($raw !== null && $raw !== '') {
                    $decoded              = $this->decodeActiveSubscription($topicFilter, $raw);
                    $remove[$topicFilter] = $decoded['sequence'];
                    $removed++;
                }
            }

            if ($core['pendingCount'] < 1 || $core['pendingCountCheck'] < 1 || $core['subscriptionCount'] < $removed) {
                throw new RepositoryException('Corrupt Redis repository data: session counters are out of range.');
            }

            $outField        = $this->outField($core['outGeneration'], $messageId);
            $pendingSeqField = $this->seqField($core['outGeneration'], $record->sequence);
            $seqRemovals     = $removed + 1;

            if ($core['sequenceIndexCount'] < $seqRemovals) {
                throw new RepositoryException(self::SEQUENCE_INDEX_COUNT_OUT_OF_RANGE);
            }

            $newCore                       = $core;
            $newCore['pendingCount']       = $core['pendingCount'] - 1;
            $newCore['pendingCountCheck']  = $core['pendingCountCheck'] - 1;
            $newCore['subscriptionCount']  = $core['subscriptionCount'] - $removed;
            $newCore['sequenceIndexCount'] = $core['sequenceIndexCount'] - $seqRemovals;
            $changes                       = [$outField => '', $pendingSeqField => ''];
            $cleanupFields                 = [$outField, $pendingSeqField];

            foreach ($remove as $topicFilter => $removedSequence) {
                $subField           = $this->subField($core['subGeneration'], (string) $topicFilter);
                $seqField           = $this->seqField($core['outGeneration'], (int) $removedSequence);
                $changes[$subField] = '';
                $changes[$seqField] = '';
                $cleanupFields[]    = $subField;
                $cleanupFields[]    = $seqField;
            }

            $fields = $this->buildStateWrite($newCore, $changes);

            return [$record, function (object $connection) use ($fields): void {
                $connection->hMset($this->stateKey, $fields);
            },];
        });

        if ($result !== null) {
            $this->deleteStateFieldsBestEffort($cleanupFields);
        }

        return $result;
    }

    /**
     * {@inheritDoc}
     */
    public function countPendingOutgoing(): int
    {
        return $this->readStateCore()['pendingCount'];
    }

    /**
     * {@inheritDoc}
     */
    public function insertPendingIncoming(PendingIncomingPublish $incoming): bool
    {
        $this->validatePendingIncoming($incoming);

        $encoded = $this->encodePendingIncoming($incoming);

        return $this->runTransaction([$this->stateKey], function () use ($incoming, $encoded): array {
            [$core, $existing] = $this->readStateRecord('in', (string) $incoming->messageId);

            if ($existing !== null) {
                return [false, null];
            }

            $newCore                  = $core;
            $newCore['incomingCount'] = $core['incomingCount'] + 1;
            $fields                   = $this->buildStateWrite($newCore, [
                $this->inField($core['inGeneration'], $incoming->messageId) => $encoded,
            ]);

            return [true, function (object $connection) use ($fields): void {
                $connection->hMset($this->stateKey, $fields);
            },];
        });
    }

    /**
     * {@inheritDoc}
     */
    public function getPendingIncoming(int $messageId): ?PendingIncomingPublish
    {
        if ($messageId < 1 || $messageId > self::MAX_PACKET_IDENTIFIER) {
            return null;
        }

        [, $json] = $this->readStateRecord('in', (string) $messageId);

        return $json === null ? null : $this->decodePendingIncoming($json, $messageId);
    }

    /**
     * {@inheritDoc}
     */
    public function removePendingIncoming(int $messageId): ?PendingIncomingPublish
    {
        $cleanupFields = [];

        $result = $this->runTransaction([$this->stateKey], function () use ($messageId, &$cleanupFields): array {
            [$core, $json] = $this->readStateRecord('in', (string) $messageId);

            if ($json === null) {
                return [null, null];
            }

            $record = $this->decodePendingIncoming($json, $messageId);

            if ($core['incomingCount'] < 1) {
                throw new RepositoryException('Corrupt Redis repository data: pending incoming count is out of range.');
            }

            $inField                  = $this->inField($core['inGeneration'], $messageId);
            $newCore                  = $core;
            $newCore['incomingCount'] = $core['incomingCount'] - 1;
            $fields                   = $this->buildStateWrite($newCore, [$inField => '']);
            $cleanupFields            = [$inField];

            return [$record, function (object $connection) use ($fields): void {
                $connection->hMset($this->stateKey, $fields);
            },];
        });

        if ($result !== null) {
            $this->deleteStateFieldsBestEffort($cleanupFields);
        }

        return $result;
    }

    /**
     * {@inheritDoc}
     */
    public function countPendingIncoming(): int
    {
        return $this->readStateCore()['incomingCount'];
    }

    /**
     * {@inheritDoc}
     */
    public function getSubscriptions(): array
    {
        $raw = $this->hGetAllValues($this->stateKey);

        if ($raw === []) {
            return [];
        }

        $core    = $this->decodeStateCoreFromRaw($raw);
        $entries = $this->decodeSubscriptionsFromStateRaw($raw, $core);

        return array_map(static fn (array $entry): SubscriptionRecord => $entry['record'], $entries);
    }

    /**
     * {@inheritDoc}
     */
    public function upsertSubscription(SubscriptionRecord $subscription): void
    {
        $this->validateSubscriptionRecord($subscription, 'An active subscription');

            $cleanupFields = [];

            $this->runTransaction([$this->stateKey], function () use ($subscription, &$cleanupFields): array {
                [$core, $json] = $this->readStateRecord('sub', $subscription->topicFilter);
                $existing      = $json === null ? null : $this->decodeActiveSubscription($subscription->topicFilter, $json);
                $provisional   = $existing !== null && $existing['provisional'];
                $sequence      = $this->incrementSequence($core['nextSequence']);
                $this->assertSequenceAvailable($core['outGeneration'], $sequence);
                $encoded                 = $this->encodeActiveSubscription($subscription, $sequence, null, $provisional);
                $newCore                 = $core;
                $newCore['nextSequence'] = $sequence;
                $newCore['maxSequence']  = $sequence;

                if ($existing === null) {
                    $newCore['subscriptionCount']  = $core['subscriptionCount'] + 1;
                    $newCore['sequenceIndexCount'] = $core['sequenceIndexCount'] + 1;
                } elseif ($core['sequenceIndexCount'] < 1) {
                    throw new RepositoryException(self::SEQUENCE_INDEX_COUNT_OUT_OF_RANGE);
                }

                $changes = [
                    $this->subField($core['subGeneration'], $subscription->topicFilter) => $encoded,
                    $this->seqField($core['outGeneration'], $sequence)                   => 's',
                ];

                if ($existing !== null) {
                    $oldSeqField           = $this->seqField($core['outGeneration'], (int) $existing['sequence']);
                    $changes[$oldSeqField] = '';
                    $cleanupFields[]       = $oldSeqField;
                }

                $fields = $this->buildStateWrite($newCore, $changes);

                return [null, function (object $connection) use ($fields): void {
                    $connection->hMset($this->stateKey, $fields);
                },];
            });

            $this->deleteStateFieldsBestEffort($cleanupFields);
    }

    /**
     * {@inheritDoc}
     */
    public function removeSubscription(string $topicFilter): bool
    {
        $cleanupFields = [];

        $result = $this->runTransaction([$this->stateKey], function () use ($topicFilter, &$cleanupFields): array {
            [$core, $json] = $this->readStateRecord('sub', $topicFilter);

            if ($json === null) {
                return [false, null];
            }

            $decoded = $this->decodeActiveSubscription($topicFilter, $json);

            if ($core['subscriptionCount'] < 1 || $core['sequenceIndexCount'] < 1) {
                throw new RepositoryException('Corrupt Redis repository data: subscription counters are out of range.');
            }

            $subField                      = $this->subField($core['subGeneration'], $topicFilter);
            $seqField                      = $this->seqField($core['outGeneration'], (int) $decoded['sequence']);
            $newCore                       = $core;
            $newCore['subscriptionCount']  = $core['subscriptionCount'] - 1;
            $newCore['sequenceIndexCount'] = $core['sequenceIndexCount'] - 1;
            $fields                        = $this->buildStateWrite($newCore, [$subField => '', $seqField => '']);
            $cleanupFields                 = [$subField, $seqField];

            return [true, function (object $connection) use ($fields): void {
                $connection->hMset($this->stateKey, $fields);
            },];
        });

        if ($result === true) {
            $this->deleteStateFieldsBestEffort($cleanupFields);
        }

        return $result;
    }

    /**
     * {@inheritDoc}
     */
    public function countSubscriptions(): int
    {
        return $this->readStateCore()['subscriptionCount'];
    }

    /**
     * {@inheritDoc}
     */
    public function getSubscriptionSourceSequence(string $topicFilter): ?int
    {
        [, $json] = $this->readStateRecord('sub', $topicFilter);

        if ($json === null) {
            return null;
        }

        return $this->decodeActiveSubscription($topicFilter, $json)['sourceSequence'];
    }

    /**
     * {@inheritDoc}
     */
    public function setSubscriptionProvisional(string $topicFilter, bool $provisional): void
    {
        $this->runTransaction([$this->stateKey], function () use ($topicFilter, $provisional): array {
            [$core, $json] = $this->readStateRecord('sub', $topicFilter);

            if ($json === null) {
                return [null, null];
            }

            $decoded = $this->decodeActiveSubscription($topicFilter, $json);
            $encoded = $this->encodeActiveSubscription(
                $decoded['record'],
                $decoded['sequence'],
                $decoded['sourceSequence'],
                $provisional
            );
            $fields  = $this->buildStateWrite($core, [
                $this->subField($core['subGeneration'], $topicFilter) => $encoded,
            ]);

            return [null, function (object $connection) use ($fields): void {
                $connection->hMset($this->stateKey, $fields);
            },];
        });
    }

    /**
     * {@inheritDoc}
     */
    public function isSubscriptionProvisional(string $topicFilter): bool
    {
        [, $json] = $this->readStateRecord('sub', $topicFilter);

        if ($json === null) {
            return false;
        }

        return $this->decodeActiveSubscription($topicFilter, $json)['provisional'];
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

                    if (preg_match('/^\{[0-9a-f]{64}\}:state$/', substr($key, strlen($this->keyPrefix))) === 1) {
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
            [$this->stateKey],
            [$this->encodeJson($data)]
        );

        if (!is_array($result) || count($result) !== 2) {
            throw new RepositoryException('Redis repository storage error: packet identifier allocation returned an unexpected result.');
        }

        $messageId = (int) $result[0];
        $sequence  = (int) $result[1];

        if ($messageId === -1) {
            throw new RepositoryException(self::COUNTERS_INVALID_OR_MISSING);
        }

        if ($messageId < 1 || $messageId > self::MAX_PACKET_IDENTIFIER || $sequence < 1) {
            throw new RepositoryException('No more message identifiers available. The queue is full.');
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
     * Reads and validates the reserved state counters in one atomic script call.
     *
     * @return array<string, bool|int>
     * @throws RepositoryException
     */
    private function readStateCore(): array
    {
        $result = $this->evaluateLuaScript(self::READ_STATE_CORE_LUA, [$this->stateKey], []);

        if (!is_array($result) || $result === []) {
            throw new RepositoryException('Redis repository storage error: repository state returned an unexpected result.');
        }

        if (count($result) === 1 && (int) $result[0] === -1) {
            throw new RepositoryException(self::COUNTERS_INVALID_OR_MISSING);
        }

        if (count($result) !== 12) {
            throw new RepositoryException('Redis repository storage error: repository state returned malformed fields.');
        }

        $exists = (int) $result[0] > 0;

        if (!$exists) {
            return $this->defaultStateCore();
        }

        return $this->decodeStateCoreValues(array_slice($result, 1, 11), true);
    }

    /**
     * Reads the state counters and one collection record atomically for the given kind and identifier.
     *
     * @return array{0: array<string, bool|int>, 1: ?string}
     * @throws RepositoryException
     */
    private function readStateRecord(string $kind, string $id): array
    {
        $result = $this->evaluateLuaScript(self::READ_RECORD_LUA, [$this->stateKey], [$kind, $id]);

        if (!is_array($result) || $result === []) {
            throw new RepositoryException('Redis repository storage error: repository state record returned an unexpected result.');
        }

        $status = (int) $result[0];

        if ($status === -2) {
            throw new RepositoryException('Redis repository storage error: unknown repository state record kind.');
        }

        if ($status === -1) {
            throw new RepositoryException(self::COUNTERS_INVALID_OR_MISSING);
        }

        if (!in_array($status, [0, 1, 2], true) || count($result) !== 13) {
            throw new RepositoryException('Redis repository storage error: repository state record returned malformed fields.');
        }

        $exists = $status !== 0;
        $core   = $exists ? $this->decodeStateCoreValues(array_slice($result, 1, 11), true) : $this->defaultStateCore();
        $raw    = $status === 2 ? (string) $result[12] : null;

        return [$core, $raw];
    }

    /**
     * Decodes the reserved counters from an already-read state hash snapshot.
     *
     * @param array<string, string> $raw
     * @return array<string, bool|int>
     * @throws RepositoryException
     */
    private function decodeStateCoreFromRaw(array $raw): array
    {
        if ($raw === []) {
            return $this->defaultStateCore();
        }

        $fields = [
            self::FIELD_PACKET_ID_CURSOR,
            self::FIELD_NEXT_SEQUENCE,
            self::FIELD_MAX_SEQUENCE,
            self::FIELD_PENDING_COUNT,
            self::FIELD_PENDING_COUNT_CHECK,
            self::FIELD_INCOMING_COUNT,
            self::FIELD_SUBSCRIPTION_COUNT,
            self::FIELD_OUT_GENERATION,
            self::FIELD_IN_GENERATION,
            self::FIELD_SUB_GENERATION,
            self::FIELD_SEQUENCE_INDEX_COUNT,
        ];
        $values = [];

        foreach ($fields as $field) {
            if (!array_key_exists($field, $raw) || !is_string($raw[$field])) {
                throw new RepositoryException(self::COUNTERS_INVALID_OR_MISSING);
            }

            $values[] = $raw[$field];
        }

        return $this->decodeStateCoreValues($values, true);
    }

    /**
     * Decodes the eight persisted state counters and validates their ranges.
     *
     * @param list<mixed> $values
     * @return array<string, bool|int>
     * @throws RepositoryException
     */
    private function decodeStateCoreValues(array $values, bool $exists): array
    {
        if (count($values) !== 11) {
            throw new RepositoryException('Redis repository storage error: repository state counters are malformed.');
        }

        foreach ($values as $value) {
            if (!is_string($value)) {
                throw new RepositoryException('Redis repository storage error: repository state counters are malformed.');
            }
        }

        $cursor             = $this->decodeStoredCounterValue($values[0], self::FIELD_PACKET_ID_CURSOR, self::MAX_PACKET_IDENTIFIER);
        $nextSequence       = $this->decodeStoredCounterValue($values[1], self::FIELD_NEXT_SEQUENCE, self::MAX_LUA_SAFE_INTEGER);
        $maxSequence        = $this->decodeStoredCounterValue($values[2], self::FIELD_MAX_SEQUENCE, self::MAX_LUA_SAFE_INTEGER);
        $pendingCount       = $this->decodeStoredCounterValue($values[3], self::FIELD_PENDING_COUNT, self::MAX_PACKET_IDENTIFIER);
        $pendingCountCheck  = $this->decodeStoredCounterValue($values[4], self::FIELD_PENDING_COUNT_CHECK, self::MAX_PACKET_IDENTIFIER);
        $incomingCount      = $this->decodeStoredCounterValue($values[5], self::FIELD_INCOMING_COUNT, self::MAX_PACKET_IDENTIFIER);
        $subscriptionCount  = $this->decodeStoredCounterValue($values[6], self::FIELD_SUBSCRIPTION_COUNT, self::MAX_LUA_SAFE_INTEGER);
        $outGeneration      = $this->decodeStoredCounterValue($values[7], self::FIELD_OUT_GENERATION, self::MAX_LUA_SAFE_INTEGER);
        $inGeneration       = $this->decodeStoredCounterValue($values[8], self::FIELD_IN_GENERATION, self::MAX_LUA_SAFE_INTEGER);
        $subGeneration      = $this->decodeStoredCounterValue($values[9], self::FIELD_SUB_GENERATION, self::MAX_LUA_SAFE_INTEGER);
        $sequenceIndexCount = $this->decodeStoredCounterValue($values[10], self::FIELD_SEQUENCE_INDEX_COUNT, self::MAX_LUA_SAFE_INTEGER);

        if ($nextSequence !== $maxSequence || $pendingCount !== $pendingCountCheck) {
            throw new RepositoryException('Corrupt Redis repository data: repository counters are inconsistent.');
        }

        foreach ([$outGeneration, $inGeneration, $subGeneration] as $generation) {
            if ($generation < 1) {
                throw new RepositoryException(self::GENERATION_OUT_OF_RANGE);
            }
        }

        return [
            'exists'            => $exists,
            'cursor'            => $cursor,
            'nextSequence'      => $nextSequence,
            'maxSequence'       => $maxSequence,
            'pendingCount'      => $pendingCount,
            'pendingCountCheck' => $pendingCountCheck,
            'incomingCount'     => $incomingCount,
            'subscriptionCount' => $subscriptionCount,
            'outGeneration'     => $outGeneration,
            'inGeneration'      => $inGeneration,
            'subGeneration'     => $subGeneration,
            'sequenceIndexCount' => $sequenceIndexCount,
        ];
    }

    /**
     * Returns the default state counters used when the session state hash does not exist yet.
     *
     * @return array<string, bool|int>
     */
    private function defaultStateCore(): array
    {
        return [
            'exists'            => false,
            'cursor'            => 0,
            'nextSequence'      => 0,
            'maxSequence'       => 0,
            'pendingCount'      => 0,
            'pendingCountCheck' => 0,
            'incomingCount'     => 0,
            'subscriptionCount' => 0,
            'outGeneration'     => 1,
            'inGeneration'      => 1,
            'subGeneration'     => 1,
            'sequenceIndexCount' => 0,
        ];
    }

    /**
     * Builds the field map for a single state hash write, preserving all reserved counters.
     *
     * @param array<string, bool|int> $core
     * @param array<string, string> $changes
     * @return array<string, string>
     */
    private function buildStateWrite(array $core, array $changes = []): array
    {
        return array_merge([
            self::FIELD_PACKET_ID_CURSOR    => (string) $core['cursor'],
            self::FIELD_NEXT_SEQUENCE       => (string) $core['nextSequence'],
            self::FIELD_MAX_SEQUENCE        => (string) $core['maxSequence'],
            self::FIELD_PENDING_COUNT       => (string) $core['pendingCount'],
            self::FIELD_PENDING_COUNT_CHECK => (string) $core['pendingCountCheck'],
            self::FIELD_INCOMING_COUNT      => (string) $core['incomingCount'],
            self::FIELD_SUBSCRIPTION_COUNT  => (string) $core['subscriptionCount'],
            self::FIELD_OUT_GENERATION      => (string) $core['outGeneration'],
            self::FIELD_IN_GENERATION       => (string) $core['inGeneration'],
            self::FIELD_SUB_GENERATION      => (string) $core['subGeneration'],
            self::FIELD_SEQUENCE_INDEX_COUNT => (string) $core['sequenceIndexCount'],
        ], $changes);
    }

    /**
     * Determines whether a session has no durable wire state by checking counters and live collection fields.
     *
     * @throws RepositoryException
     */
    private function hasEmptySessionState(): bool
    {
        $core = $this->readStateCore();

        if (!$core['exists']) {
            return true;
        }

        if ($core['cursor'] !== 0
            || $core['nextSequence'] !== 0
            || $core['pendingCount'] !== 0
            || $core['incomingCount'] !== 0
            || $core['subscriptionCount'] !== 0
        ) {
            return false;
        }

        $raw = $this->hGetAllValues($this->stateKey);

        foreach ($raw as $field => $value) {
            if ($this->isLiveStateCollectionField((string) $field, (string) $value, $core)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Determines whether a state hash field represents a live record or index for the current generations.
     *
     * @param array<string, bool|int> $core
     * @throws RepositoryException
     */
    private function isLiveStateCollectionField(string $field, string $value, array $core): bool
    {
        if (in_array($field, self::RESERVED_STATE_FIELDS, true) || $value === '') {
            return false;
        }

        if (str_starts_with($field, 'out:')) {
            [$generation] = $this->parseCollectionField($field, 'out:');

            return $generation === $core['outGeneration'];
        }

        if (str_starts_with($field, 'in:')) {
            [$generation] = $this->parseCollectionField($field, 'in:');

            return $generation === $core['inGeneration'];
        }

        if (str_starts_with($field, 'seq:')) {
            [$generation, $seqIdentifier] = $this->parseCollectionField($field, 'seq:');
            $this->assertPositiveIntegerIdentifier($seqIdentifier, $field);

            return $generation === $core['outGeneration'];
        }

        if (str_starts_with($field, 'sub:')) {
            [$generation] = $this->parseCollectionField($field, 'sub:');

            return $generation === $core['subGeneration'];
        }

        throw new RepositoryException(sprintf(self::UNKNOWN_STATE_FIELD_FORMAT, $field));
    }

    /**
     * Validates a positive integer collection identifier and throws a corruption error when malformed.
     *
     * @throws RepositoryException
     */
    private function assertPositiveIntegerIdentifier(string $identifier, string $field): void
    {
        if (preg_match(self::NON_NEGATIVE_INTEGER_REGEX, $identifier) !== 1) {
            throw new RepositoryException(sprintf(self::STATE_FIELD_MALFORMED_FORMAT, $field));
        }
    }

    /**
     * Returns a state generation increment, rejecting overflow beyond the Lua-safe integer range.
     *
     * @throws RepositoryException
     */
    private function incrementGeneration(int $generation): int
    {
        if ($generation >= self::MAX_LUA_SAFE_INTEGER) {
            throw new RepositoryException(self::GENERATION_OUT_OF_RANGE);
        }

        return $generation + 1;
    }

    /**
     * Advances a sequence counter and rejects values that would exceed the Lua-safe integer range.
     *
     * @throws RepositoryException
     */
    private function incrementSequence(int $sequence): int
    {
        if ($sequence >= self::MAX_LUA_SAFE_INTEGER) {
            throw new RepositoryException('Corrupt Redis repository data: session sequence counter is out of range.');
        }

        return $sequence + 1;
    }

    /**
     * Decodes a persisted non-negative integer counter value.
     *
     * @throws RepositoryException
     */
    private function decodeStoredCounterValue(string $raw, string $field, int $maximum): int
    {
        if ($raw === '0') {
            return 0;
        }

        if (preg_match(self::NON_NEGATIVE_INTEGER_REGEX, $raw) !== 1
            || strlen($raw) > 19
            || (strlen($raw) === 19 && strcmp($raw, (string) PHP_INT_MAX) > 0)
        ) {
            throw new RepositoryException(sprintf(
                'Corrupt Redis repository data: repository counter [%s] must be a non-negative integer.',
                $field
            ));
        }

        $value = (int) $raw;

        if ($value > $maximum) {
            throw new RepositoryException(sprintf(
                'Corrupt Redis repository data: repository counter [%s] is out of range.',
                $field
            ));
        }

        return $value;
    }

    /**
     * Builds the hash field name for a pending outgoing record.
     */
    private function outField(int $generation, int $messageId): string
    {
        return sprintf('out:%d:%d', $generation, $messageId);
    }

    /**
     * Builds the hash field name for a live sequence index.
     */
    private function seqField(int $generation, int $sequence): string
    {
        return sprintf('seq:%d:%d', $generation, $sequence);
    }

    /**
     * Rejects sequence allocation when a live sequence index for that number already exists.
     *
     * @throws RepositoryException
     */
    private function assertSequenceAvailable(int $generation, int $sequence): void
    {
        if ($this->hGetValue($this->stateKey, $this->seqField($generation, $sequence)) !== null) {
            throw new RepositoryException('Corrupt Redis repository data: sequence index is already in use.');
        }
    }

    /**
     * Builds the hash field name for a pending incoming record.
     */
    private function inField(int $generation, int $messageId): string
    {
        return sprintf('in:%d:%d', $generation, $messageId);
    }

    /**
     * Builds the hash field name for an active subscription.
     */
    private function subField(int $generation, string $topicFilter): string
    {
        return sprintf('sub:%d:', $generation) . $topicFilter;
    }

    /**
     * Validates a collection field pattern and returns its generation and identifier component.
     *
     * @return array{0: int, 1: string}
     * @throws RepositoryException
     */
    private function parseCollectionField(string $field, string $prefix): array
    {
        if (preg_match('/^' . preg_quote($prefix, '/') . '(\d+):(.*)$/s', $field, $matches) !== 1) {
            throw new RepositoryException(sprintf(self::STATE_FIELD_MALFORMED_FORMAT, $field));
        }

        $generation = $this->decodeStoredCounterValue($matches[1], self::FIELD_GENERATION_NAME, self::MAX_LUA_SAFE_INTEGER);

        if ($generation < 1) {
            throw new RepositoryException(self::GENERATION_OUT_OF_RANGE);
        }

        return [$generation, $matches[2]];
    }

    /**
     * Decodes the live pending outgoing records from a single state hash snapshot.
     *
     * @param array<string, string> $raw
     * @param array<string, bool|int> $core
     * @return list<PendingOutgoing>
     * @throws RepositoryException
     */
    private function decodePendingOutgoingFromStateRaw(array $raw, array $core): array
    {
        $records   = [];
        $sequences = [];
        $seqIndex  = [];
        $seqCount  = 0;

        foreach ($raw as $field => $value) {
            $this->collectPendingOutgoingField((string) $field, (string) $value, $core, $records, $sequences, $seqIndex, $seqCount);
        }

        if (count($records) !== $core['pendingCount']) {
            throw new RepositoryException('Corrupt Redis repository data: pending outgoing count does not match stored records.');
        }

        if ($seqCount !== $core['sequenceIndexCount']) {
            throw new RepositoryException('Corrupt Redis repository data: sequence index count does not match stored indices.');
        }

        $this->assertPendingOutgoingSequenceConsistency($records, $seqIndex, $core);

        usort($records, static function (PendingOutgoing $left, PendingOutgoing $right): int {
            $comparison = $left->sequence <=> $right->sequence;

            return $comparison !== 0 ? $comparison : $left->messageId <=> $right->messageId;
        });

        return $records;
    }

    /**
     * Processes one state hash field while decoding pending outgoing records and sequence indices.
     *
     * @param array<string, bool|int> $core
     * @param list<PendingOutgoing> $records
     * @param array<int, bool> $sequences
     * @param array<string, string> $seqIndex
     * @throws RepositoryException
     */
    private function collectPendingOutgoingField(
        string $field,
        string $value,
        array $core,
        array &$records,
        array &$sequences,
        array &$seqIndex,
        int &$seqCount
    ): void
    {
        if (in_array($field, self::RESERVED_STATE_FIELDS, true)) {
            return;
        }

        if (str_starts_with($field, 'out:')) {
            $this->collectPendingOutgoingRecordField($field, $value, $core, $records, $sequences);

            return;
        }

        if (str_starts_with($field, 'seq:')) {
            $this->decodeSequenceIndexEntry($field, $value, $core['outGeneration'], $seqIndex, $seqCount);

            return;
        }

        if (str_starts_with($field, 'sub:') || str_starts_with($field, 'in:')) {
            $this->parseCollectionField($field, str_starts_with($field, 'sub:') ? 'sub:' : 'in:');

            return;
        }

        throw new RepositoryException(sprintf(self::UNKNOWN_STATE_FIELD_FORMAT, $field));
    }

    /**
     * Decodes one pending outgoing record field from a state hash snapshot.
     *
     * @param array<string, bool|int> $core
     * @param list<PendingOutgoing> $records
     * @param array<int, bool> $sequences
     * @throws RepositoryException
     */
    private function collectPendingOutgoingRecordField(
        string $field,
        string $value,
        array $core,
        array &$records,
        array &$sequences
    ): void
    {
        [$generation, $identifier] = $this->parseCollectionField($field, 'out:');
        $this->assertPositiveIntegerIdentifier($identifier, $field);

        $messageId = (int) $identifier;

        if ($messageId < 1 || $messageId > self::MAX_PACKET_IDENTIFIER) {
            throw new RepositoryException('Corrupt Redis repository data: pending outgoing packet identifier is out of range.');
        }

        if ($generation !== $core['outGeneration'] || $value === '') {
            return;
        }

        $record = $this->decodePendingOutgoing($value, $messageId);

        if (isset($sequences[$record->sequence])) {
            throw new RepositoryException('Corrupt Redis repository data: duplicate pending outgoing sequence.');
        }

        $sequences[$record->sequence] = true;
        $records[]                    = $record;
    }

    /**
     * Decodes one sequence index field and verifies its value and generation.
     *
     * @param array<string, string> $seqIndex
     * @throws RepositoryException
     */
    private function decodeSequenceIndexEntry(
        string $field,
        string $value,
        int $generation,
        array &$seqIndex,
        int &$seqCount
    ): void
    {
        [$fieldGeneration, $seqIdentifier] = $this->parseCollectionField($field, 'seq:');
        $this->assertPositiveIntegerIdentifier($seqIdentifier, $field);

        if ((int) $seqIdentifier > self::MAX_LUA_SAFE_INTEGER) {
            throw new RepositoryException('Corrupt Redis repository data: sequence index is out of range.');
        }

        if ($fieldGeneration !== $generation || $value === '') {
            return;
        }

        if (!in_array($value, ['o', 'p', 's'], true)) {
            throw new RepositoryException('Corrupt Redis repository data: sequence index value is invalid.');
        }

        $seqIndex[$seqIdentifier] = $value;
        $seqCount++;
    }

    /**
     * Verifies that pending outgoing sequences and PUBREC sequences match the decoded sequence indices.
     *
     * @param list<PendingOutgoing> $records
     * @param array<string, string> $seqIndex
     * @param array<string, bool|int> $core
     * @throws RepositoryException
     */
    private function assertPendingOutgoingSequenceConsistency(array $records, array $seqIndex, array $core): void
    {
        foreach ($records as $record) {
            if ($record->sequence > $core['nextSequence']) {
                throw new RepositoryException('Corrupt Redis repository data: pending outgoing sequence exceeds the session sequence counter.');
            }

            if (($seqIndex[(string) $record->sequence] ?? null) !== 'o') {
                throw new RepositoryException('Corrupt Redis repository data: pending outgoing sequence index is inconsistent.');
            }

            if ($record->pubRecSequence !== null && ($seqIndex[(string) $record->pubRecSequence] ?? null) !== 'p') {
                throw new RepositoryException('Corrupt Redis repository data: pending PUBREC sequence index is inconsistent.');
            }
        }
    }

    /**
     * Decodes the live active subscriptions from a single state hash snapshot.
     *
     * @param array<string, string> $raw
     * @param array<string, bool|int> $core
     * @return list<array{record: SubscriptionRecord, sequence: int, sourceSequence: ?int, provisional: bool}>
     * @throws RepositoryException
     */
    private function decodeSubscriptionsFromStateRaw(array $raw, array $core): array
    {
        $entries   = [];
        $sequences = [];
        $seqIndex  = [];
        $seqCount  = 0;

        foreach ($raw as $field => $value) {
            $this->collectSubscriptionField((string) $field, (string) $value, $core, $entries, $sequences, $seqIndex, $seqCount);
        }

        if (count($entries) !== $core['subscriptionCount']) {
            throw new RepositoryException('Corrupt Redis repository data: subscription count does not match stored subscriptions.');
        }

        if ($seqCount !== $core['sequenceIndexCount']) {
            throw new RepositoryException('Corrupt Redis repository data: sequence index count does not match stored indices.');
        }

        foreach ($entries as $entry) {
            if (($seqIndex[(string) $entry['sequence']] ?? null) !== 's') {
                throw new RepositoryException('Corrupt Redis repository data: active subscription sequence index is inconsistent.');
            }
        }

        usort($entries, static function (array $left, array $right): int {
            $comparison = $left['sequence'] <=> $right['sequence'];

            return $comparison !== 0 ? $comparison : strcmp($left['record']->topicFilter, $right['record']->topicFilter);
        });

        return $entries;
    }

    /**
     * Processes one state hash field while decoding active subscriptions and sequence indices.
     *
     * @param array<string, bool|int> $core
     * @param list<array{record: SubscriptionRecord, sequence: int, sourceSequence: ?int, provisional: bool}> $entries
     * @param array<int, bool> $sequences
     * @param array<string, string> $seqIndex
     * @throws RepositoryException
     */
    private function collectSubscriptionField(
        string $field,
        string $value,
        array $core,
        array &$entries,
        array &$sequences,
        array &$seqIndex,
        int &$seqCount
    ): void
    {
        if (in_array($field, self::RESERVED_STATE_FIELDS, true)) {
            return;
        }

        if (str_starts_with($field, 'sub:')) {
            $this->collectSubscriptionEntryField($field, $value, $core, $entries, $sequences);

            return;
        }

        if (str_starts_with($field, 'seq:')) {
            $this->decodeSequenceIndexEntry($field, $value, $core['outGeneration'], $seqIndex, $seqCount);

            return;
        }

        if (str_starts_with($field, 'out:') || str_starts_with($field, 'in:')) {
            $this->parseCollectionField($field, str_starts_with($field, 'out:') ? 'out:' : 'in:');

            return;
        }

        throw new RepositoryException(sprintf(self::UNKNOWN_STATE_FIELD_FORMAT, $field));
    }

    /**
     * Decodes one active subscription field from a state hash snapshot.
     *
     * @param array<string, bool|int> $core
     * @param list<array{record: SubscriptionRecord, sequence: int, sourceSequence: ?int, provisional: bool}> $entries
     * @param array<int, bool> $sequences
     * @throws RepositoryException
     */
    private function collectSubscriptionEntryField(
        string $field,
        string $value,
        array $core,
        array &$entries,
        array &$sequences
    ): void
    {
        [$generation, $topicFilter] = $this->parseCollectionField($field, 'sub:');

        if ($generation !== $core['subGeneration'] || $value === '') {
            return;
        }

        $decoded = $this->decodeActiveSubscription($topicFilter, $value);

        if (isset($sequences[$decoded['sequence']])) {
            throw new RepositoryException('Corrupt Redis repository data: duplicate active subscription sequence.');
        }

        if ($decoded['sequence'] > $core['nextSequence']
            || ($decoded['sourceSequence'] !== null && $decoded['sourceSequence'] > $core['nextSequence'])
        ) {
            throw new RepositoryException(
                'Corrupt Redis repository data: active subscription sequence exceeds the session sequence counter.'
            );
        }

        $sequences[$decoded['sequence']] = true;
        $entries[]                       = [
            'record'         => $decoded['record'],
            'sequence'       => $decoded['sequence'],
            'sourceSequence' => $decoded['sourceSequence'],
            'provisional'    => $decoded['provisional'],
        ];
    }

    /**
     * Deletes specific obsolete hash fields after a committed transition (best effort cleanup).
     *
     * @param string[] $fields
     */
    private function deleteStateFieldsBestEffort(array $fields): void
    {
        foreach (array_unique($fields) as $field) {
            if ($field === '') {
                continue;
            }

            try {
                $this->evaluateLuaScript(self::DELETE_IF_EQUAL_LUA, [$this->stateKey], [$field, '']);
            } catch (\Throwable) {
                // Obsolete fields are ignored by readers; a failed cleanup must not fail the transition.
            }
        }
    }

       /**
        * Reclaims obsolete generation and tombstone fields after discard/clear transitions (best effort).
        */
    private function cleanupObsoleteStateFields(): void
    {
        try {
            $this->evaluateLuaScript(self::CLEANUP_OBSOLETE_LUA, [$this->stateKey], []);
        } catch (\Throwable) {
            // Cleanup is an optimization; ignored obsolete fields remain readable via generation checks.
        }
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
}
