<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\AcknowledgementHandle;
use PhpMqtt\Client\AcknowledgementResult;
use PhpMqtt\Client\ConnectionInfo;
use PhpMqtt\Client\Contracts\Repository;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Exceptions\UnsupportedFeatureException;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Persistence\OutgoingKind;
use PhpMqtt\Client\Persistence\OutgoingState;
use PhpMqtt\Client\Persistence\PendingSubscribe;
use PhpMqtt\Client\Persistence\PendingUnsubscribe;
use PhpMqtt\Client\Persistence\SubscriptionRecord;
use PhpMqtt\Client\Protocol\Session;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\ReceivedMessage;
use PhpMqtt\Client\Runtime\ClientRuntime;
use PhpMqtt\Client\Runtime\SubscriptionRegistry;
use PhpMqtt\Client\SubscribeOptions;
use PhpMqtt\Client\Subscription;
use PhpMqtt\Client\SubscriptionOptions;
use PhpMqtt\Client\TopicFilterResult;
use PhpMqtt\Client\UnsubscribeOptions;
use PhpMqtt\Client\UserProperty;

/**
 * Subscription lifecycle, reconciliation and inbound matching for MQTT 5.
 *
 * Tracks pending SUBSCRIBE/UNSUBSCRIBE operations across reconnects, reconciles
 * SUBACK and UNSUBACK results with durable subscription records and resolves
 * which local subscriptions receive an incoming PUBLISH.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class Mqtt5SubscriptionManager
{
    /** @var array<int, PendingSubscribeOperation> */
    private array $pendingSubscribeOperations = [];

    /**
     * Latest pending subscription per topic filter, used for early delivery and SUBACK reconciliation.
     *
     * @var array<string, array{
     *     subscription: Subscription,
     *     record: SubscriptionRecord,
     *     operation: PendingSubscribeOperation,
     *     packetId: int,
     *     callback: ?\Closure,
     *     priorExists: bool,
     *     priorCallback: ?\Closure,
     *     bindNow: bool,
     *     isNew: bool,
     *     isChanged: bool,
     * }>
     */
    private array $pendingSubscriptionBindings = [];

    /** @var array<int, true> */
    private array $knownSubscriptionIdentifiers = [];

    /** @var array<string, true> */
    private array $verifiedSubscriptionFilters = [];

    /** @var array<int, array{handle: AcknowledgementHandle, filters: string[], replaced?: array<string, true>}> */
    private array $pendingUnsubscribes = [];

    /**
     * Creates a new subscription manager.
     */
    public function __construct(
        private Mqtt5DriverContext $context,
        private Mqtt5PacketGateway $gateway,
    )
    {
    }

    /**
     * {@inheritDoc}
     */
    public function subscribe(
        Session $session,
        ClientRuntime $runtime,
        SubscribeOptions $options,
    ): ?AcknowledgementHandle
    {
        $session        = $this->context->getSession($session);
        $connectionInfo = $session->getConnectionInfo();
        $repository     = $this->context->getRepository();
        $registry       = $runtime->getSubscriptionRegistry();

        /** @var array<int, array{subscription: Subscription, record: SubscriptionRecord, staging: array<string, mixed>}> $wireSubscriptions */
        $wireSubscriptions = [];

        foreach ($options->subscriptions as $subscriptionOptions) {
            $this->assertSubscriptionSupported($connectionInfo, $subscriptionOptions);

            $requestedRecord = new SubscriptionRecord(
                topicFilter: $subscriptionOptions->topicFilter,
                qualityOfService: $subscriptionOptions->qualityOfService,
                subscriptionIdentifier: $subscriptionOptions->subscriptionIdentifier,
                userProperties: $subscriptionOptions->userProperties,
                noLocal: $subscriptionOptions->noLocal,
                retainAsPublished: $subscriptionOptions->retainAsPublished,
                retainHandling: $subscriptionOptions->retainHandling
            );

            if ($subscriptionOptions->subscriptionIdentifier !== null) {
                $this->knownSubscriptionIdentifiers[$subscriptionOptions->subscriptionIdentifier] = true;
            }

            $filter             = $requestedRecord->topicFilter;
            $activeRecord       = $this->findActiveSubscription($filter);
            $matchesActive      = $activeRecord !== null && $activeRecord->matchesRequest($requestedRecord);
            $equivalentPending  = $this->findEquivalentPendingSubscribe($filter, $requestedRecord);
            $pendingUnsubscribe = $this->findPendingUnsubscribeForFilter($filter);
            $verified           = isset($this->verifiedSubscriptionFilters[$filter]);

            if ($this->shouldBindWithoutWire($equivalentPending, $pendingUnsubscribe, $matchesActive, $verified)) {
                $this->bindExistingSubscriptionWithoutWire(
                    registry: $registry,
                    filter: $filter,
                    activeRecord: $activeRecord,
                    matchesActive: $matchesActive,
                    subscriptionOptions: $subscriptionOptions,
                    requestedRecord: $requestedRecord,
                );

                continue;
            }

            if ($pendingUnsubscribe !== null) {
                $this->pendingUnsubscribes[$pendingUnsubscribe]['replaced'][$filter] = true;
            }

            $wireSubscriptions[] = $this->buildWireSubscriptionEntry(
                registry: $registry,
                filter: $filter,
                activeRecord: $activeRecord,
                matchesActive: $matchesActive,
                subscriptionOptions: $subscriptionOptions,
                requestedRecord: $requestedRecord,
            );
        }

        if ($wireSubscriptions === []) {
            return null;
        }

        $subscriptions = array_map(static fn (array $entry): Subscription => $entry['subscription'], $wireSubscriptions);
        $groups        = $this->groupSubscriptionsForPackets($subscriptions);

        $handle    = null;
        $operation = null;

        foreach ($groups as $group) {
            $session = $this->context->getSession($session);
            $indices = $group['indices'];

            $records = [];
            foreach ($indices as $wireIndex) {
                $records[] = $wireSubscriptions[$wireIndex]['record'];
            }

            $pending  = $repository->createPendingSubscribe($records);
            $packetId = $pending->messageId;

            if ($handle === null) {
                $handle                          = new AcknowledgementHandle(
                    packetIdentifier: $packetId,
                    messageType: MessageType::SUBSCRIBE_ACKNOWLEDGEMENT
                );
                $operation                       = new PendingSubscribeOperation(handle: $handle, firstPacketId: $packetId);
                $operation->subscriptionsByIndex = $subscriptions;
            }

            $topics = [];
            foreach ($records as $record) {
                $topics[] = new SubscriptionTopic(
                    topicFilter: $record->topicFilter,
                    qualityOfService: $record->qualityOfService,
                    noLocal: $record->noLocal,
                    retainAsPublished: $record->retainAsPublished,
                    retainHandling: $record->retainHandling
                );
            }

            $firstRecord = $records[0];

            $packet = new SubscribePacket(
                packetId: $packetId,
                subscriptions: $topics,
                subscriptionIdentifier: $firstRecord->subscriptionIdentifier,
                userProperties: $firstRecord->userProperties
            );

            try {
                $encoded = $this->gateway->encodeOutboundPacket($session, $packet);
            } catch (\Throwable $e) {
                $repository->removePendingOutgoing($packetId, OutgoingKind::SUBSCRIBE, OutgoingState::QUEUED);

                throw $e;
            }

            $operation->packetIndices[$packetId]         = $indices;
            $this->pendingSubscribeOperations[$packetId] = $operation;

            $repository->recordOutgoingTransmission($packetId, $runtime->currentDateTimeImmutable());

            foreach ($indices as $wireIndex) {
                $entry   = $wireSubscriptions[$wireIndex];
                $filter  = $entry['record']->topicFilter;
                $staging = $entry['staging'];

                if ($staging['bindNow']) {
                    $registry->bind($filter, $staging['callback']);
                }

                $this->pendingSubscriptionBindings[$filter] = [
                    'subscription' => $entry['subscription'],
                    'record' => $entry['record'],
                    'operation' => $operation,
                    'packetId' => $packetId,
                    'callback' => $staging['callback'],
                    'priorExists' => $staging['priorExists'],
                    'priorCallback' => $staging['priorCallback'],
                    'bindNow' => $staging['bindNow'],
                    'isNew' => $staging['isNew'],
                    'isChanged' => $staging['isChanged'],
                ];
            }

            $this->gateway->writeFlushedPacket(runtime: $runtime, encoded: $encoded);
        }

        return $handle;
    }

    /**
     * Determines whether a subscription request can be reconciled without wire traffic.
     */
    public function shouldBindWithoutWire(
        ?PendingSubscribe $equivalentPending,
        ?int $pendingUnsubscribe,
        bool $matchesActive,
        bool $verified,
    ): bool
    {
        return $pendingUnsubscribe === null && ($equivalentPending !== null || ($matchesActive && $verified));
    }

    /**
     * Builds a wire SUBSCRIBE entry and its staged callback binding state.
     *
     * @return array{subscription: Subscription, record: SubscriptionRecord, staging: array<string, mixed>}
     */
    public function buildWireSubscriptionEntry(
        SubscriptionRegistry $registry,
        string $filter,
        ?SubscriptionRecord $activeRecord,
        bool $matchesActive,
        SubscriptionOptions $subscriptionOptions,
        SubscriptionRecord $requestedRecord,
    ): array
    {
        $isNew     = $activeRecord === null;
        $isChanged = $activeRecord !== null && !$matchesActive;
        $bindNow   = !$isChanged;

        return [
            'subscription' => new Subscription(
                topicFilter: $subscriptionOptions->topicFilter,
                qualityOfService: $subscriptionOptions->qualityOfService,
                callback: $subscriptionOptions->callback,
                subscriptionIdentifier: $subscriptionOptions->subscriptionIdentifier,
                userProperties: $subscriptionOptions->userProperties,
                noLocal: $subscriptionOptions->noLocal,
                retainAsPublished: $subscriptionOptions->retainAsPublished,
                retainHandling: $subscriptionOptions->retainHandling
            ),
            'record' => $requestedRecord,
            'staging' => [
                'callback' => $subscriptionOptions->callback,
                'priorExists' => $registry->has($filter),
                'priorCallback' => $registry->getCallback($filter),
                'bindNow' => $bindNow,
                'isNew' => $isNew,
                'isChanged' => $isChanged,
            ],
        ];
    }

    /**
     * Binds or updates the callback for a subscription that needs no wire SUBSCRIBE packet.
     */
    public function bindExistingSubscriptionWithoutWire(
        SubscriptionRegistry $registry,
        string $filter,
        ?SubscriptionRecord $activeRecord,
        bool $matchesActive,
        SubscriptionOptions $subscriptionOptions,
        SubscriptionRecord $requestedRecord,
    ): void
    {
        $isChanged = $activeRecord !== null && !$matchesActive;
        $bindNow   = !$isChanged;

        if ($bindNow) {
            $registry->bind($filter, $subscriptionOptions->callback);
        }

        if (isset($this->pendingSubscriptionBindings[$filter])
            && $this->pendingSubscriptionBindings[$filter]['record']->matchesRequest($requestedRecord)
        ) {
            $this->pendingSubscriptionBindings[$filter]['callback'] = $subscriptionOptions->callback;
            $this->pendingSubscriptionBindings[$filter]['bindNow']  = $bindNow;
        }
    }

    /**
     * {@inheritDoc}
     */
    public function unsubscribe(
        Session $session,
        ClientRuntime $runtime,
        UnsubscribeOptions $options,
    ): ?AcknowledgementHandle
    {
        $session    = $this->context->getSession($session);
        $repository = $this->context->getRepository();

        $pending  = $repository->createPendingUnsubscribe($options->topicFilters, $options->userProperties);
        $packetId = $pending->messageId;

        $handle = new AcknowledgementHandle(
            packetIdentifier: $packetId,
            messageType: MessageType::UNSUBSCRIBE_ACKNOWLEDGEMENT
        );

        try {
            $encoded = $this->gateway->encodeOutboundPacket(session: $session, packet: new UnsubscribePacket(
                packetId: $packetId,
                topicFilters: $options->topicFilters,
                userProperties: $options->userProperties
            ));
        } catch (\Throwable $e) {
            $repository->removePendingOutgoing($packetId, OutgoingKind::UNSUBSCRIBE, OutgoingState::QUEUED);

            throw $e;
        }

        $this->pendingUnsubscribes[$packetId] = [
            'handle'  => $handle,
            'filters' => $options->topicFilters,
        ];

        $repository->recordOutgoingTransmission($packetId, $runtime->currentDateTimeImmutable());

        $this->gateway->writeFlushedPacket(runtime: $runtime, encoded: $encoded);

        return $handle;
    }

    /**
     * Finds an active durable subscription record for the exact topic filter.
     */
    public function findActiveSubscription(string $topicFilter): ?SubscriptionRecord
    {
        foreach ($this->context->getRepository()->getSubscriptions() as $subscription) {
            if ($subscription->topicFilter === $topicFilter) {
                return $subscription;
            }
        }

        return null;
    }

    /**
     * Finds a pending SUBSCRIBE message containing a record equivalent to the requested one.
     */
    public function findEquivalentPendingSubscribe(string $topicFilter, SubscriptionRecord $requested): ?PendingSubscribe
    {
        foreach ($this->context->getRepository()->getPendingOutgoingMessages() as $pending) {
            if (!$pending instanceof PendingSubscribe) {
                continue;
            }

            foreach ($pending->subscriptions as $subscription) {
                if ($subscription->topicFilter === $topicFilter && $subscription->matchesRequest($requested)) {
                    return $pending;
                }
            }
        }

        return null;
    }

    /**
     * Finds the packet identifier of a pending UNSUBSCRIBE request containing the exact topic filter.
     */
    public function findPendingUnsubscribeForFilter(string $topicFilter): ?int
    {
        foreach ($this->context->getRepository()->getPendingOutgoingMessages() as $pending) {
            if ($pending instanceof PendingUnsubscribe && in_array($topicFilter, $pending->topicFilters, true)) {
                return $pending->messageId;
            }
        }

        return null;
    }

    /**
     * Checks the negotiated broker capabilities against a requested subscription.
     *
     * @throws UnsupportedFeatureException
     */
    public function assertSubscriptionSupported(
        ?ConnectionInfo $connectionInfo,
        SubscriptionOptions $options,
    ): void
    {
        if ($connectionInfo === null) {
            return;
        }

        if (str_starts_with(haystack: $options->topicFilter, needle: '$share/') && !$connectionInfo->sharedSubscriptionAvailable) {
            throw new UnsupportedFeatureException(sprintf(
                'The broker does not support shared subscriptions, but [%s] was requested.',
                $options->topicFilter
            ));
        }

        if ((str_contains(haystack: $options->topicFilter, needle: '+') || str_contains(haystack: $options->topicFilter, needle: '#'))
            && !$connectionInfo->wildcardSubscriptionAvailable
        ) {
            throw new UnsupportedFeatureException(sprintf(
                'The broker does not support wildcard subscriptions, but [%s] was requested.',
                $options->topicFilter
            ));
        }

        if ($options->subscriptionIdentifier !== null && !$connectionInfo->subscriptionIdentifiersAvailable) {
            throw new UnsupportedFeatureException(
                'The broker does not support subscription identifiers, but a subscription identifier was requested.'
            );
        }
    }

    /**
     * Groups subscriptions into SUBSCRIBE packets by packet-level subscription identifier and user properties.
     *
     * @param array<int, Subscription> $subscriptions
     *
     * @return array<int, array{indices: int[], subscriptions: Subscription[]}>
     */
    public function groupSubscriptionsForPackets(array $subscriptions): array
    {
        $groups = [];

        foreach ($subscriptions as $index => $subscription) {
            $userProperties = array_map(
                callback: static fn ($property): array => [$property->name, $property->value],
                array: $subscription->getUserProperties()
            );

            $key = serialize([$subscription->getSubscriptionIdentifier(), $userProperties]);

            if (!isset($groups[$key])) {
                $groups[$key] = ['indices' => [], 'subscriptions' => []];
            }

            $groups[$key]['indices'][]       = $index;
            $groups[$key]['subscriptions'][] = $subscription;
        }

        return array_values($groups);
    }

    /**
     * Restores local subscriptions when a reconnect reports that no broker session is present.
     *
     * @throws DataTransferException
     */
    public function restoreSubscriptionsAfterSessionLoss(
        Mqtt5Session $session,
        ClientRuntime $runtime,
        Repository $repository,
    ): void
    {
        $pendingFilters = [];

        foreach ($repository->getPendingOutgoingMessages() as $pending) {
            if ($pending instanceof PendingSubscribe) {
                foreach ($pending->subscriptions as $subscription) {
                    $pendingFilters[$subscription->topicFilter] = true;
                }
            } elseif ($pending instanceof PendingUnsubscribe) {
                foreach ($pending->topicFilters as $topicFilter) {
                    $pendingFilters[$topicFilter] = true;
                }
            }
        }

        $subscriptions = [];

        foreach ($repository->getSubscriptions() as $subscription) {
            if (isset($pendingFilters[$subscription->topicFilter])) {
                continue;
            }

            $subscriptions[] = $subscription;
        }

        if ($subscriptions === []) {
            return;
        }

        $groups    = $this->groupSubscriptionRecordsForPackets($subscriptions);
        $operation = null;
        $registry  = $runtime->getSubscriptionRegistry();

        foreach ($groups as $group) {
            $session = $this->context->getSession($session);
            $records = $group['records'];

            $pending  = $repository->createPendingSubscribe($records);
            $packetId = $pending->messageId;

            if ($operation === null) {
                $handle = new AcknowledgementHandle(
                    packetIdentifier: $packetId,
                    messageType: MessageType::SUBSCRIBE_ACKNOWLEDGEMENT
                );

                $operation = new PendingSubscribeOperation(handle: $handle, firstPacketId: $packetId);

                $runtimeSubscriptions = [];
                foreach ($subscriptions as $record) {
                    $runtimeSubscriptions[] = $this->subscriptionFromRecord($record);
                }

                $operation->subscriptionsByIndex = $runtimeSubscriptions;
            }

            $firstRecord = $records[0];
            $topics      = [];

            foreach ($records as $record) {
                $topics[] = new SubscriptionTopic(
                    topicFilter: $record->topicFilter,
                    qualityOfService: $record->qualityOfService,
                    noLocal: $record->noLocal,
                    retainAsPublished: $record->retainAsPublished,
                    retainHandling: $record->retainHandling
                );
            }

            $packet = new SubscribePacket(
                packetId: $packetId,
                subscriptions: $topics,
                subscriptionIdentifier: $firstRecord->subscriptionIdentifier,
                userProperties: $firstRecord->userProperties
            );

            $encoded = $this->gateway->encodeOutboundPacket($session, $packet);

            $operation->packetIndices[$packetId]         = $group['indices'];
            $this->pendingSubscribeOperations[$packetId] = $operation;

            $repository->recordOutgoingTransmission($packetId, $runtime->currentDateTimeImmutable());

            foreach ($group['indices'] as $index) {
                $record = $operation->subscriptionsByIndex[$index]->toRecord();
                $filter = $record->topicFilter;

                $this->pendingSubscriptionBindings[$filter] = [
                    'subscription' => $operation->subscriptionsByIndex[$index],
                    'record' => $record,
                    'operation' => $operation,
                    'packetId' => $packetId,
                    'callback' => $registry->getCallback($filter),
                    'priorExists' => $registry->has($filter),
                    'priorCallback' => $registry->getCallback($filter),
                    'bindNow' => false,
                    'isNew' => false,
                    'isChanged' => false,
                ];
            }

            $runtime->writeToSocket($encoded);
        }
    }

    /**
     * Builds a runtime subscription DTO without a callback from a durable record.
     */
    public function subscriptionFromRecord(SubscriptionRecord $record): Subscription
    {
        return new Subscription(
            topicFilter: $record->topicFilter,
            qualityOfService: $record->qualityOfService,
            callback: null,
            subscriptionIdentifier: $record->subscriptionIdentifier,
            userProperties: $record->userProperties,
            noLocal: $record->noLocal,
            retainAsPublished: $record->retainAsPublished,
            retainHandling: $record->retainHandling
        );
    }

    /**
     * Groups durable subscription records into SUBSCRIBE packets by packet-level subscription identifier and user properties.
     *
     * @param SubscriptionRecord[] $records
     *
     * @return array<int, array{indices: int[], records: SubscriptionRecord[]}>
     */
    public function groupSubscriptionRecordsForPackets(array $records): array
    {
        $records = array_values($records);
        $groups  = [];

        foreach ($records as $index => $record) {
            $userProperties = array_map(
                callback: static fn (UserProperty $property): array => [$property->name, $property->value],
                array: $record->userProperties
            );

            $key = serialize([$record->subscriptionIdentifier, $userProperties]);

            if (!isset($groups[$key])) {
                $groups[$key] = ['indices' => [], 'records' => []];
            }

            $groups[$key]['indices'][] = $index;
            $groups[$key]['records'][] = $record;
        }

        return array_values($groups);
    }

    /**
     * Rebuilds driver-owned pending state for a subscribe request restored from the repository.
     */
    public function ensurePendingSubscribeOperationFromRecord(PendingSubscribe $pending, ClientRuntime $runtime): void
    {
        $packetId = $pending->messageId;

        if (isset($this->pendingSubscribeOperations[$packetId])) {
            return;
        }

        $records        = $pending->subscriptions;
        $runtimeRecords = [];
        $subscriptions  = [];
        $registry       = $runtime->getSubscriptionRegistry();

        foreach ($records as $index => $record) {
            $subscriptions[$index]  = $this->subscriptionFromRecord($record);
            $runtimeRecords[$index] = $record;
        }

        $operation = new PendingSubscribeOperation(
            handle: new AcknowledgementHandle($packetId, MessageType::SUBSCRIBE_ACKNOWLEDGEMENT),
            firstPacketId: $packetId
        );

        $operation->subscriptionsByIndex     = $subscriptions;
        $operation->packetIndices[$packetId] = array_keys($subscriptions);

        $this->pendingSubscribeOperations[$packetId] = $operation;

        foreach ($runtimeRecords as $index => $record) {
            $filter    = $record->topicFilter;
            $active    = $this->findActiveSubscription($filter);
            $isNew     = $active === null;
            $isChanged = $active !== null && !$active->matchesRequest($record);

            foreach ($this->pendingUnsubscribes as $unsubscribePacketId => $pendingUnsubscribe) {
                if (in_array($filter, $pendingUnsubscribe['filters'], true)) {
                    $this->pendingUnsubscribes[$unsubscribePacketId]['replaced'][$filter] = true;
                }
            }

            $this->pendingSubscriptionBindings[$filter] = [
                'subscription' => $subscriptions[$index],
                'record' => $record,
                'operation' => $operation,
                'packetId' => $packetId,
                'callback' => $registry->getCallback($filter),
                'priorExists' => $registry->has($filter),
                'priorCallback' => $registry->getCallback($filter),
                'bindNow' => false,
                'isNew' => $isNew,
                'isChanged' => $isChanged,
            ];
        }
    }

    /**
     * Rebuilds driver-owned pending state for an unsubscribe request restored from the repository.
     */
    public function ensurePendingUnsubscribeFromRecord(PendingUnsubscribe $pending): void
    {
        $packetId = $pending->messageId;

        if (isset($this->pendingUnsubscribes[$packetId])) {
            return;
        }

        $this->pendingUnsubscribes[$packetId] = [
            'handle'  => new AcknowledgementHandle($packetId, MessageType::UNSUBSCRIBE_ACKNOWLEDGEMENT),
            'filters' => $pending->topicFilters,
        ];
    }

    /**
     * Rebuilds a SUBSCRIBE packet from a durable pending subscribe record.
     */
    public function buildSubscribePacketFromRecord(PendingSubscribe $pending): SubscribePacket
    {
        $subscriptions = $pending->subscriptions;
        $topics        = [];

        foreach ($subscriptions as $subscription) {
            $topics[] = new SubscriptionTopic(
                topicFilter: $subscription->topicFilter,
                qualityOfService: $subscription->qualityOfService,
                noLocal: $subscription->noLocal,
                retainAsPublished: $subscription->retainAsPublished,
                retainHandling: $subscription->retainHandling
            );
        }

        $firstSubscription = $subscriptions[0] ?? null;

        return new SubscribePacket(
            packetId: $pending->messageId,
            subscriptions: $topics,
            subscriptionIdentifier: $firstSubscription?->subscriptionIdentifier,
            userProperties: $firstSubscription?->userProperties ?? []
        );
    }

    /**
     * Handles an incoming SUBACK for a pending SUBSCRIBE request.
     *
     * @throws ProtocolViolationException
     */
    public function handleSubAck(SubAckPacket $packet, ClientRuntime $runtime): void
    {
        $operation = $this->pendingSubscribeOperations[$packet->packetId] ?? null;

        if ($operation === null) {
            return;
        }

        $indices    = $operation->packetIndices[$packet->packetId] ?? [];
        $repository = $this->context->getRepository();
        $durable    = $repository->getPendingOutgoing($packet->packetId);

        if (!$durable instanceof PendingSubscribe) {
            unset($operation->packetIndices[$packet->packetId], $this->pendingSubscribeOperations[$packet->packetId]);

            return;
        }

        $records = $durable->subscriptions;

        if (count($packet->reasonCodes) !== count($indices) || count($records) !== count($indices)) {
            $this->discardPendingSubscriptionsForOperation($operation, $packet->packetId, $records);
            unset($operation->packetIndices[$packet->packetId], $this->pendingSubscribeOperations[$packet->packetId]);

            throw new ProtocolViolationException(sprintf(
                'The broker responded with %d SUBACK reason codes, but %d subscriptions were requested in the packet.',
                count($packet->reasonCodes),
                count($indices)
            ));
        }

        [$accepted, $reasonCodesByIndex] = $this->resolveSubAckAcceptedSubscriptions($operation, $durable, $packet, $indices);

        if ($repository->completeSubscribe($packet->packetId, $accepted) === null) {
            unset($operation->packetIndices[$packet->packetId], $this->pendingSubscribeOperations[$packet->packetId]);

            return;
        }

        $this->applySubAckFilterResults($operation, $durable, $indices, $reasonCodesByIndex, $runtime, $repository);

        unset($operation->packetIndices[$packet->packetId], $this->pendingSubscribeOperations[$packet->packetId]);

        if ($operation->packetIndices !== []) {
            return;
        }

        $filterResults = [];

        foreach ($operation->subscriptionsByIndex as $index => $subscription) {
            $filterResults[] = new TopicFilterResult(
                topicFilter: $subscription->getTopicFilter(),
                reasonCode: $operation->reasonCodesByIndex[$index]
            );
        }

        if (!$operation->handle->isSettled()) {
            $operation->handle->settle(new AcknowledgementResult(
                reasonCode: $this->aggregateFilterReasonCode($operation->reasonCodesByIndex),
                reasonString: $packet->reasonString,
                userProperties: $packet->userProperties,
                packetId: $operation->firstPacketId,
                filterResults: $filterResults
            ));
        }
    }

    /**
     * Resolves accepted durable subscription records from a SUBACK packet.
     *
     * @param int[] $indices
     *
     * @return array{0: SubscriptionRecord[], 1: array<int, ReasonCode>}
     */
    public function resolveSubAckAcceptedSubscriptions(
        PendingSubscribeOperation $operation,
        PendingSubscribe $durable,
        SubAckPacket $packet,
        array $indices,
    ): array
    {
        $records            = $durable->subscriptions;
        $accepted           = [];
        $reasonCodesByIndex = [];

        foreach ($indices as $position => $index) {
            $reasonCode = $packet->reasonCodes[$position];
            $record     = $records[$position];

            $operation->reasonCodesByIndex[$index] = $reasonCode;
            $reasonCodesByIndex[$index]            = $reasonCode;

            if (!$reasonCode->isError() && $reasonCode->value > $record->qualityOfService) {
                throw new ProtocolViolationException(sprintf(
                    'The broker granted QoS %d for topic filter [%s] although only QoS %d was requested.',
                    $reasonCode->value,
                    $record->topicFilter,
                    $record->qualityOfService
                ));
            }

            if (!$reasonCode->isError()) {
                $accepted[] = $record->withQualityOfService($reasonCode->value);
            }
        }

        return [$accepted, $reasonCodesByIndex];
    }

    /**
     * Applies callback and verification transitions for per-filter SUBACK results.
     *
     * @param int[]                 $indices
     * @param array<int, ReasonCode> $reasonCodesByIndex
     */
    public function applySubAckFilterResults(
        PendingSubscribeOperation $operation,
        PendingSubscribe $durable,
        array $indices,
        array $reasonCodesByIndex,
        ClientRuntime $runtime,
        Repository $repository,
    ): void
    {
        $registry = $runtime->getSubscriptionRegistry();
        $records  = $durable->subscriptions;

        foreach ($indices as $position => $index) {
            $subscription = $operation->subscriptionsByIndex[$index];
            $record       = $records[$position];
            $reasonCode   = $reasonCodesByIndex[$index];

            $binding  = $this->pendingSubscriptionBindings[$record->topicFilter] ?? null;
            $isLatest = $binding !== null && $binding['subscription'] === $subscription;

            if (!$isLatest) {
                continue;
            }

            unset($this->pendingSubscriptionBindings[$record->topicFilter]);

            $sourceSequence = $repository->getSubscriptionSourceSequence($record->topicFilter);

            // The repository rejected a stale upsert; do not let the same late SUBACK
            // replace the current callback or verified state either.
            if ($sourceSequence !== null && $sourceSequence > $durable->sequence) {
                continue;
            }

            if (!$reasonCode->isError()) {
                $repository->setSubscriptionProvisional($record->topicFilter, false);

                if (!$binding['bindNow']) {
                    $registry->bind($record->topicFilter, $binding['callback']);
                }

                $this->verifiedSubscriptionFilters[$record->topicFilter] = true;

                continue;
            }

            if ($repository->isSubscriptionProvisional($record->topicFilter)) {
                // The old subscription was already removed by a successful UNSUBACK; rejecting
                // the replacement means the broker has no subscription for this filter at all.
                $repository->setSubscriptionProvisional($record->topicFilter, false);
                $repository->removeSubscription($record->topicFilter);
                unset($this->verifiedSubscriptionFilters[$record->topicFilter]);
                $registry->remove($record->topicFilter);

                continue;
            }

            if ($binding['isNew'] || $binding['bindNow']) {
                if ($binding['priorExists']) {
                    $registry->bind($record->topicFilter, $binding['priorCallback']);
                } else {
                    $registry->remove($record->topicFilter);
                }
            }
        }
    }

    /**
     * Clears staged pending subscription bindings when a SUBACK violates the protocol.
     *
     * @param SubscriptionRecord[] $records
     */
    public function discardPendingSubscriptionsForOperation(PendingSubscribeOperation $operation, int $packetId, array $records): void
    {
        foreach ($records as $record) {
            $binding = $this->pendingSubscriptionBindings[$record->topicFilter] ?? null;

            if ($binding === null || $binding['packetId'] !== $packetId || $binding['operation'] !== $operation) {
                continue;
            }

            unset($this->pendingSubscriptionBindings[$record->topicFilter]);
        }
    }

    /**
     * Determines whether a newer pending SUBSCRIBE supersedes a pending UNSUBSCRIBE for the filter.
     */
    public function hasNewerPendingSubscribeForFilter(
        Repository $repository,
        string $topicFilter,
        int $unsubscribeSequence,
    ): bool
    {
        foreach ($repository->getPendingOutgoingMessages() as $pending) {
            if (!$pending instanceof PendingSubscribe || $pending->sequence <= $unsubscribeSequence) {
                continue;
            }

            foreach ($pending->subscriptions as $subscription) {
                if ($subscription->topicFilter === $topicFilter) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Handles an incoming UNSUBACK for a pending UNSUBSCRIBE request.
     *
     * @throws ProtocolViolationException
     */
    public function handleUnsubAck(UnsubAckPacket $packet): void
    {
        $pending = $this->pendingUnsubscribes[$packet->packetId] ?? null;

        if ($pending === null) {
            return;
        }

        $filters = $pending['filters'];

        if (count($packet->reasonCodes) !== count($filters)) {
            throw new ProtocolViolationException(sprintf(
                'The broker responded with %d UNSUBACK reason codes, but %d topic filters were requested.',
                count($packet->reasonCodes),
                count($filters)
            ));
        }

        $repository         = $this->context->getRepository();
        $filterResults      = [];
        $reasonCodes        = [];
        $keepFilters        = [];
        $pendingRecord      = $repository->getPendingOutgoing($packet->packetId);
        $pendingSequence    = $pendingRecord?->sequence;
        $provisionalFilters = [];

        foreach ($filters as $index => $topicFilter) {
            $reasonCode          = $packet->reasonCodes[$index];
            $reasonCodes[$index] = $reasonCode;
            $filterResults[]     = new TopicFilterResult($topicFilter, $reasonCode);

            $replacedDurably = false;
            if ($pendingSequence !== null) {
                $activeSourceSequence = $repository->getSubscriptionSourceSequence($topicFilter);
                $replacedDurably      = $activeSourceSequence !== null && $activeSourceSequence > $pendingSequence;
            }

            $hasNewerPending = $pendingSequence !== null
                && $this->hasNewerPendingSubscribeForFilter($repository, $topicFilter, $pendingSequence);

            // A merely pending replacement keeps only a provisional active record for early
            // delivery; it is unverified and removed if the newer SUBSCRIBE is rejected.
            if ($reasonCode->isError() || $replacedDurably || $hasNewerPending) {
                $keepFilters[] = $topicFilter;
            }

            if (!$reasonCode->isError() && !$replacedDurably && $hasNewerPending) {
                $provisionalFilters[] = $topicFilter;
            }
        }

        // One atomic transition removes the pending request and only the subscriptions the
        // broker actually removed; rejected or concurrently replaced filters stay intact.
        $repository->completeUnsubscribe($packet->packetId, $keepFilters);

        unset($this->pendingUnsubscribes[$packet->packetId]);

        foreach ($filters as $topicFilter) {
            if (in_array($topicFilter, $provisionalFilters, true)) {
                unset($this->verifiedSubscriptionFilters[$topicFilter]);
                $repository->setSubscriptionProvisional($topicFilter, true);

                continue;
            }

            if (!in_array($topicFilter, $keepFilters, true)) {
                unset($this->verifiedSubscriptionFilters[$topicFilter]);
                $repository->setSubscriptionProvisional($topicFilter, false);
            }
        }

        if (!$pending['handle']->isSettled()) {
            $pending['handle']->settle(new AcknowledgementResult(
                reasonCode: $this->aggregateFilterReasonCode($reasonCodes),
                reasonString: $packet->reasonString,
                userProperties: $packet->userProperties,
                packetId: $packet->packetId,
                filterResults: $filterResults
            ));
        }
    }

    /**
     * Aggregates per-topic-filter reason codes into a single operation-level reason code.
     *
     * The first error reason code wins. If all filters succeeded with the same reason code,
     * that code is used; otherwise the aggregate code is SUCCESS.
     *
     * @param array<int, ReasonCode> $reasonCodes
     */
    public function aggregateFilterReasonCode(array $reasonCodes): ReasonCode
    {
        $firstCode = null;

        foreach ($reasonCodes as $reasonCode) {
            if ($reasonCode->isError()) {
                return $reasonCode;
            }

            $firstCode ??= $reasonCode;
        }

        if ($firstCode === null) {
            return ReasonCode::SUCCESS;
        }

        foreach ($reasonCodes as $reasonCode) {
            if ($reasonCode !== $firstCode) {
                return ReasonCode::SUCCESS;
            }
        }

        return $firstCode;
    }

    /**
     * Resolves all local subscriptions matching a received PUBLISH.
     *
     * Subscription identifiers are metadata attached by the broker. They do not
     * replace local topic-filter matching: each matching local subscription receives
     * the message, including overlapping tagged and untagged subscriptions.
     *
     * @return SubscriptionRecord[]
     */
    public function matchingSubscriptionsForMessage(
        ReceivedMessage $message,
        ?Mqtt5Session $session = null,
        ?ClientRuntime $runtime = null,
    ): array
    {
        $matching = [];

        foreach ($this->context->getRepository()->getSubscriptions() as $subscription) {
            if ($subscription->matchesTopic($message->topic)) {
                $matching[$subscription->topicFilter] = $subscription;
            }
        }

        // Latest pending SUBSCRIBE per filter overrides the established record so early
        // deliveries use the options of the most recent request (MQTT 5 allows PUBLISH before SUBACK).
        foreach ($this->pendingSubscriptionBindings as $filter => $binding) {
            if ($binding['record']->matchesTopic($message->topic)) {
                $matching[$filter] = $binding['record'];
            }
        }

        $wireIdentifiers = $message->properties->subscriptionIdentifiers;

        if ($wireIdentifiers !== []) {
            $known = $this->knownSubscriptionIdentifiers;

            foreach ($matching as $subscription) {
                if ($subscription->subscriptionIdentifier !== null) {
                    $known[$subscription->subscriptionIdentifier] = true;
                }
            }

            foreach ($wireIdentifiers as $identifier) {
                if (!isset($known[$identifier])) {
                    $messageText = sprintf(
                        'The broker sent subscription identifier [%d] which does not belong to an active or historical subscription.',
                        $identifier
                    );

                    if ($session !== null && $runtime !== null) {
                        $this->gateway->failWithDisconnect($session, $runtime, ReasonCode::PROTOCOL_ERROR, $messageText);
                    }

                    throw new ProtocolViolationException($messageText);
                }
            }
        }

        return array_values($matching);
    }

    /**
     * Marks a topic filter as verified by a successful SUBACK.
     */
    public function markVerifiedFilter(string $topicFilter): void
    {
        $this->verifiedSubscriptionFilters[$topicFilter] = true;
    }

    /**
     * Clears the set of broker-verified topic filters.
     */
    public function clearVerifiedFilters(): void
    {
        $this->verifiedSubscriptionFilters = [];
    }

    /**
     * Discards all runtime subscribe and unsubscribe bookkeeping.
     */
    public function resetPendingOperations(): void
    {
        $this->pendingSubscribeOperations  = [];
        $this->pendingSubscriptionBindings = [];
        $this->pendingUnsubscribes         = [];
        $this->verifiedSubscriptionFilters = [];
    }

    /**
     * Rebuilds the set of known subscription identifiers from durable subscription records.
     */
    public function loadKnownSubscriptionIdentifiers(Repository $repository): void
    {
        $this->knownSubscriptionIdentifiers = [];

        foreach ($repository->getSubscriptions() as $subscription) {
            if ($subscription->subscriptionIdentifier !== null) {
                $this->knownSubscriptionIdentifiers[$subscription->subscriptionIdentifier] = true;
            }
        }
    }

    /**
     * Collects topic filters whose pending unsubscribe requests must be discarded with a lost session.
     *
     * @return string[]
     */
    public function pendingUnsubscribeFiltersToDiscard(Repository $repository): array
    {
        $pendingUnsubscribeFilters = [];
        $latestSubscribeSequences  = [];

        foreach ($repository->getPendingOutgoingMessages() as $pending) {
            if (!$pending instanceof PendingSubscribe) {
                continue;
            }

            foreach ($pending->subscriptions as $subscription) {
                $latestSubscribeSequences[$subscription->topicFilter] = max(
                    $latestSubscribeSequences[$subscription->topicFilter] ?? 0,
                    $pending->sequence
                );
            }
        }

        foreach ($repository->getPendingOutgoingMessages() as $pending) {
            if (!$pending instanceof PendingUnsubscribe) {
                continue;
            }

            foreach ($pending->topicFilters as $topicFilter) {
                $activeSourceSequence = $repository->getSubscriptionSourceSequence($topicFilter);
                $replacedDurably      = isset($latestSubscribeSequences[$topicFilter])
                    && $latestSubscribeSequences[$topicFilter] > $pending->sequence;
                $replacedByActive     = $activeSourceSequence !== null && $activeSourceSequence > $pending->sequence;
                $replacedRuntime      = isset($this->pendingUnsubscribes[$pending->messageId]['replaced'][$topicFilter]);

                if (!$replacedDurably && !$replacedByActive && !$replacedRuntime) {
                    $pendingUnsubscribeFilters[$topicFilter] = true;
                }
            }
        }

        return array_keys($pendingUnsubscribeFilters);
    }

    /**
     * Settles all runtime subscribe and unsubscribe acknowledgement handles.
     */
    public function settlePendingSubscriptionHandles(string $message): void
    {
        $settledSubscribeHandles = [];

        foreach ($this->pendingSubscribeOperations as $operation) {
            $handle = $operation->handle;

            if (isset($settledSubscribeHandles[spl_object_id($handle)])) {
                continue;
            }

            $settledSubscribeHandles[spl_object_id($handle)] = true;

            if (!$handle->isSettled()) {
                try {
                    $handle->settle(new AcknowledgementResult(
                        reasonCode: ReasonCode::UNSPECIFIED_ERROR,
                        reasonString: $message,
                        userProperties: [],
                        packetId: $operation->firstPacketId
                    ));
                } catch (\Throwable) {
                    // Continue discarding stale state even if a completion callback throws.
                }
            }
        }

        foreach ($this->pendingUnsubscribes as $pending) {
            if (!$pending['handle']->isSettled()) {
                try {
                    $pending['handle']->settle(new AcknowledgementResult(
                        reasonCode: ReasonCode::UNSPECIFIED_ERROR,
                        reasonString: $message,
                        userProperties: [],
                        packetId: $pending['handle']->packetIdentifier
                    ));
                } catch (\Throwable) {
                    // Continue discarding stale state even if a completion callback throws.
                }
            }
        }
    }
}
