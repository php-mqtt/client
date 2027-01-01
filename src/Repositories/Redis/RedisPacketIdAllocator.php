<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Repositories\Redis;

use PhpMqtt\Client\Exceptions\RepositoryException;
use PhpMqtt\Client\Persistence\PendingOutgoing;

/**
 * Atomic packet-identifier and FIFO sequence allocator for RedisRepository.
 *
 * @internal
 * @package PhpMqtt\Client\Repositories\Redis
 */
final class RedisPacketIdAllocator
{
    private const MAX_PACKET_IDENTIFIER = 65535;

    private const CORRUPT_PREFIX = 'Corrupt Redis repository data: ';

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


    private RedisConnection $connection;

    private RedisRecordCodec $codec;

    private string $outgoingKey;

    private string $stateKey;

    private string $subscriptionsKey;

    private string $sequencesKey;

    public function __construct(
        RedisConnection $connection,
        RedisRecordCodec $codec,
        string $outgoingKey,
        string $stateKey,
        string $subscriptionsKey,
        string $sequencesKey,
    )
    {
        $this->connection       = $connection;
        $this->codec            = $codec;
        $this->outgoingKey      = $outgoingKey;
        $this->stateKey         = $stateKey;
        $this->subscriptionsKey = $subscriptionsKey;
        $this->sequencesKey     = $sequencesKey;
    }

    /**
     * Allocates the next free packet identifier and FIFO sequence and inserts the pending record atomically.
     *
     * @return array{0: int, 1: int}
     * @throws RepositoryException
     */
    public function allocate(PendingOutgoing $template): array
    {
        $data              = $this->codec->encodePendingOutgoingData($template);
        $data['messageId'] = null;
        $data['sequence']  = null;

        $result = $this->connection->evaluateLuaScript(
            self::ALLOCATE_PENDING_LUA,
            [$this->outgoingKey, $this->stateKey, $this->subscriptionsKey, $this->sequencesKey],
            [$this->codec->encodeJson($data)]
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
}
