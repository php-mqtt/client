<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Repositories\Redis;

use DateTimeImmutable;
use JsonException;
use PhpMqtt\Client\Exceptions\RepositoryException;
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
 * Explicit JSON record codec and validator for the Redis durable repository.
 *
 * @internal
 * @package PhpMqtt\Client\Repositories\Redis
 */
final class RedisRecordCodec
{
    private const MAX_PACKET_IDENTIFIER = 65535;

    private const MAX_LUA_SAFE_INTEGER = 9007199254740991;

    private const CORRUPT_PREFIX = 'Corrupt Redis repository data: ';

    private const MESSAGE_CONTEXT_SUFFIX = ' message';

    /**
     * Encodes a pending outgoing record as a JSON object.
     */
    public function encodePendingOutgoing(PendingOutgoing $record): string
    {
        return $this->encodeJson($this->encodePendingOutgoingData($record));
    }

    /**
     * Builds the storable field array for a pending outgoing record.
     *
     * @return array<string, mixed>
     */
    public function encodePendingOutgoingData(PendingOutgoing $record): array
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
    public function decodePendingOutgoing(string $json, int $expectedMessageId): PendingOutgoing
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
    public function encodeActiveSubscription(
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
    public function decodeActiveSubscription(string $topicFilter, string $json): array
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
    public function encodePendingIncoming(PendingIncomingPublish $incoming): string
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
    public function decodePendingIncoming(string $json, int $expectedMessageId): PendingIncomingPublish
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
    public function encodeSessionMetadata(SessionMetadata $metadata): string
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
    public function decodeSessionMetadata(string $json): SessionMetadata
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
    public function encodeJson(array $data): string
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
    public function decodeJsonObject(string $json, string $context): array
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
    public function assertAllowedKeys(array $data, array $allowedKeys, string $context): void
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
    public function requireFieldInt(array $data, string $field, string $context): int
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
    public function requireFieldString(array $data, string $field, string $context): string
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
    public function validateQualityOfService(int $qualityOfService, string $context): void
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
    public function validateSubscriptionRecord(mixed $subscription, string $context): SubscriptionRecord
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
    public function validatePendingIncoming(PendingIncomingPublish $incoming): void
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
}
