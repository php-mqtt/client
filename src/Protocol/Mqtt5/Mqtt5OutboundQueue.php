<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\AcknowledgementHandle;
use PhpMqtt\Client\AcknowledgementResult;
use PhpMqtt\Client\ConnectionInfo;
use PhpMqtt\Client\Contracts\Repository;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Exceptions\UnsupportedFeatureException;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Persistence\OutgoingKind;
use PhpMqtt\Client\Persistence\OutgoingState;
use PhpMqtt\Client\Persistence\PendingPublish;
use PhpMqtt\Client\Persistence\PendingSubscribe;
use PhpMqtt\Client\Persistence\PendingUnsubscribe;
use PhpMqtt\Client\Persistence\UtcTime;
use PhpMqtt\Client\Protocol\Session;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\PublishProperties;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\Runtime\ClientRuntime;

/**
 * Outbound publish queue, replay, expiry and flow control for MQTT 5.
 *
 * Owns the receive-maximum publish credit checks, connection-scoped outbound
 * topic aliases, queued publish expiry and reconnect replay of durable pending
 * outgoing operations.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class Mqtt5OutboundQueue
{
    /** @var array<int, AcknowledgementHandle> */
    private array $pendingPublishHandles = [];

    /** @var \SplQueue<int> Packet ids of pending outgoing publishes awaiting transmission or replay. */
    private \SplQueue $pendingPublishQueue;

    /** @var array<int, true> Pending outgoing publish packet ids which carry a message-expiry deadline. */
    private array $expiringPublishIds = [];

    /**
     * Creates a new outbound queue.
     */
    public function __construct(
        private Mqtt5DriverContext $context,
        private Mqtt5PacketGateway $gateway,
        private Mqtt5SubscriptionManager $subscriptions,
    )
    {
        $this->pendingPublishQueue = new \SplQueue();
    }

    /**
     * {@inheritDoc}
     */
    public function publish(
        Session $session,
        ClientRuntime $runtime,
        string $topic,
        string $message,
        int $qualityOfService,
        bool $retain,
        ?PublishOptions $options = null,
    ): ?AcknowledgementHandle
    {
        $repository = $this->context->getRepository();
        $session    = $this->context->getSession($session);

        $connectionInfo = $session->getConnectionInfo();

        if ($connectionInfo !== null) {
            if ($qualityOfService > $connectionInfo->maximumQos) {
                throw new UnsupportedFeatureException(sprintf(
                    'The broker supports a maximum QoS of %d, but QoS %d was requested.',
                    $connectionInfo->maximumQos,
                    $qualityOfService
                ));
            }

            if ($retain && !$connectionInfo->retainAvailable) {
                throw new UnsupportedFeatureException(
                    'The broker does not support retained messages, but a retained publish was requested.'
                );
            }
        }

        $this->assertOutboundTopicAliasAllowed($session, $options?->topicAlias);

        $pendingTopic = $topic;

        if ($topic === '') {
            if ($options?->topicAlias === null) {
                throw new ProtocolViolationException('An empty topic name requires a topic alias');
            }

            $resolvedTopic = $session->resolveOutboundTopicAlias($options->topicAlias);

            if ($resolvedTopic === null) {
                throw new ProtocolViolationException(sprintf(
                    'The outbound topic alias [%d] has not been established on this connection.',
                    $options->topicAlias
                ));
            }

            // Topic alias mappings are connection-scoped. Store the full topic with the
            // pending message so reconnect replay can re-establish the alias mapping.
            $pendingTopic = $resolvedTopic;
        }

        $packetId  = null;
        $pending   = null;
        $handle    = null;
        $expiresAt = null;

        if ($options?->messageExpiryInterval !== null) {
            $expiresAt = UtcTime::fromDateTimeImmutable($runtime->currentDateTimeImmutable())
                ->plusSeconds($options->messageExpiryInterval)
                ->toDateTimeImmutable();
        }

        if ($qualityOfService > QualityOfService::AT_MOST_ONCE) {
            $pending  = $repository->createPendingPublish(
                topicName: $pendingTopic,
                payload: $message,
                qualityOfService: $qualityOfService,
                retain: $retain,
                publishOptions: $options,
                expiresAt: $expiresAt
            );
            $packetId = $pending->messageId;
            $handle   = new AcknowledgementHandle(
                packetIdentifier: $packetId,
                messageType: $qualityOfService === QualityOfService::AT_LEAST_ONCE
                    ? MessageType::PUBLISH_ACKNOWLEDGEMENT
                    : MessageType::PUBLISH_COMPLETE
            );
        }

        $packet = new PublishPacket(
            topic: $topic,
            payload: $message,
            qualityOfService: $qualityOfService,
            duplicate: false,
            retain: $retain,
            packetId: $packetId,
            properties: $this->buildPublishProperties($options)
        );

        // Validate the outbound packet size before firing hooks or transmitting. On failure,
        // remove the freshly created queued record without sending anything.
        try {
            $encoded = $this->gateway->encodeOutboundPacket($session, $packet);
        } catch (\Throwable $e) {
            if ($pending !== null) {
                $repository->removePendingOutgoing($pending->messageId, OutgoingKind::PUBLISH, OutgoingState::QUEUED);
            }

            throw $e;
        }

        if ($pending !== null && $handle !== null) {
            $this->pendingPublishHandles[$pending->messageId] = $handle;
        }

        if (($client = $runtime->getClient()) !== null) {
            $runtime->getHooks()->runPublishEventHandlers(
                client: $client,
                topic: $topic,
                message: $message,
                messageId: $packetId,
                qualityOfService: $qualityOfService,
                retain: $retain
            );
        }

        if ($qualityOfService === QualityOfService::AT_MOST_ONCE) {
            $this->registerOutboundTopicAlias($session, $packet);
            $this->gateway->writePublishPacket(runtime: $runtime, encoded: $encoded, packet: $packet);
        } elseif ($this->hasPublishCredit($session)) {
            $repository->recordOutgoingTransmission($packetId, $runtime->currentDateTimeImmutable());
            $session->markPublishInFlight($packetId);
            $this->registerOutboundTopicAlias($session, $packet);

            $this->gateway->writePublishPacket(runtime: $runtime, encoded: $encoded, packet: $packet);
        } else {
            $this->pendingPublishQueue->enqueue($packetId);

            if ($pending?->expiresAt !== null) {
                $this->expiringPublishIds[$packetId] = true;
            }
        }

        return $handle;
    }

    /**
     * Maps the public publish options to typed MQTT 5 publish properties.
     */
    public function buildPublishProperties(
        ?PublishOptions $options,
        ?int $messageExpiryInterval = null,
        bool $omitTopicAlias = false,
    ): PublishProperties
    {
        if ($options === null) {
            return new PublishProperties();
        }

        return new PublishProperties(
            payloadFormatIndicator: $options->payloadFormatIndicator,
            messageExpiryInterval: $messageExpiryInterval ?? $options->messageExpiryInterval,
            contentType: $options->contentType,
            responseTopic: $options->responseTopic,
            correlationData: $options->correlationData,
            userProperties: $options->userProperties,
            topicAlias: $omitTopicAlias ? null : $options->topicAlias
        );
    }

    /**
     * Ensures the outbound topic alias is permitted by the negotiated broker maximum.
     *
     * @throws ProtocolViolationException
     */
    public function assertOutboundTopicAliasAllowed(Mqtt5Session $session, ?int $topicAlias): void
    {
        if ($topicAlias === null) {
            return;
        }

        if ($topicAlias < 1) {
            throw new ProtocolViolationException('The topic alias must not be zero');
        }

        $maximum = $session->getConnectionInfo()?->topicAliasMaximum ?? 0;

        if ($topicAlias > $maximum) {
            throw new ProtocolViolationException(sprintf(
                'The topic alias [%d] exceeds the maximum topic alias [%d] negotiated by the broker',
                $topicAlias,
                $maximum
            ));
        }
    }

    /**
     * Records a client-to-broker topic alias mapping for the active connection.
     *
     * Alias-only publishes carry an empty topic and must not replace the topic
     * established for the alias on this connection.
     */
    public function registerOutboundTopicAlias(Mqtt5Session $session, PublishPacket $packet): void
    {
        if ($packet->properties->topicAlias !== null && $packet->topic !== '') {
            $session->registerOutboundTopicAlias($packet->properties->topicAlias, $packet->topic);
        }
    }

    /**
     * Determines whether the session can start another outgoing QoS 1/2 publish.
     */
    public function hasPublishCredit(Mqtt5Session $session): bool
    {
        $maximum = $session->getConnectionInfo()?->receiveMaximum ?? 65535;

        return $session->countInFlightPublishes() < $maximum;
    }

    /**
     * Checks PUBLISH packets against the new connection before replay starts.
     *
     * @throws ConnectingToBrokerFailedException
     */
    public function checkPendingPublishCapabilities(ConnectionInfo $info, Repository $repository): void
    {
        if ($info->maximumQos === QualityOfService::EXACTLY_ONCE && $info->retainAvailable) {
            return;
        }

        foreach ($repository->getPendingOutgoingMessages() as $pending) {
            if (!$pending instanceof PendingPublish || $pending->isAwaitingPubComp()) {
                // PUBREL is independent of the broker's PUBLISH capabilities.
                continue;
            }

            $reason = match (true) {
                $pending->qualityOfService > $info->maximumQos => ReasonCode::QOS_NOT_SUPPORTED,
                $pending->retain && !$info->retainAvailable => ReasonCode::RETAIN_NOT_SUPPORTED,
                default => null,
            };
            if ($reason === null) {
                continue;
            }

            // An in-flight identifier must remain reserved until the exchange completes.
            if ($pending->hasBeenSent()) {
                throw new ConnectingToBrokerFailedException(
                    code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED,
                    error: sprintf('Cannot resume PUBLISH [%d] on this connection (%s).', $pending->messageId, $reason->name)
                );
            }

            $id = $pending->messageId;

            if ($repository->removePendingOutgoing($id, OutgoingKind::PUBLISH, OutgoingState::QUEUED) === null) {
                continue;
            }

            $this->settlePublishHandle(packetId: $id, result: new AcknowledgementResult(
                reasonCode: $reason,
                reasonString: 'The queued publish is unsupported on the resumed connection.',
                userProperties: [],
                packetId: $id
            ));
        }
    }

    /**
     * Replays pending outgoing messages from durable repository state after connecting.
     *
     * QoS 2 messages which already received PUBREC are replayed as PUBREL, all other
     * QoS 1/2 messages are encoded again as duplicate PUBLISH packets. Replay respects
     * the negotiated receive maximum and message-expiry deadlines.
     *
     * @throws ConnectingToBrokerFailedException
     * @throws DataTransferException
     */
    public function replayPendingOutgoingMessages(Mqtt5Session $session, ClientRuntime $runtime, Repository $repository): void
    {
        $this->checkPendingPublishCapabilities($session->getConnectionInfo(), $repository);
        $this->rebuildPendingPublishQueue($repository);

        // Replay order per RFC §7.2/§8.3: PUBREL-pending publishes first by pubRecSequence,
        // then all remaining pending outgoing operations in ascending sequence order.
        $pubRelPending = [];
        $otherPending  = [];

        foreach ($repository->getPendingOutgoingMessages() as $pending) {
            if ($pending instanceof PendingPublish && $pending->isAwaitingPubComp()) {
                $pubRelPending[] = $pending;
            } else {
                $otherPending[] = $pending;
            }
        }

        usort(
            array: $pubRelPending,
            callback: static fn (PendingPublish $left, PendingPublish $right): int => ($left->pubRecSequence ?? PHP_INT_MAX)
                <=> ($right->pubRecSequence ?? PHP_INT_MAX)
        );

        foreach (array_merge($pubRelPending, $otherPending) as $pending) {
            if ($pending instanceof PendingPublish) {
                $this->replayPendingPublishRecord($session, $runtime, $repository, $pending);

                continue;
            }

            if ($pending instanceof PendingSubscribe) {
                $this->subscriptions->ensurePendingSubscribeOperationFromRecord($pending, $runtime);
                $encoded = $this->gateway->encodeOutboundPacket($session, $this->subscriptions->buildSubscribePacketFromRecord($pending));
            } elseif ($pending instanceof PendingUnsubscribe) {
                $this->subscriptions->ensurePendingUnsubscribeFromRecord($pending);
                $encoded = $this->gateway->encodeOutboundPacket(session: $session, packet: new UnsubscribePacket(
                    packetId: $pending->messageId,
                    topicFilters: $pending->topicFilters,
                    userProperties: $pending->userProperties
                ));
            } else {
                continue;
            }

            if ($repository->recordOutgoingTransmission($pending->messageId, $runtime->currentDateTimeImmutable()) === null) {
                continue;
            }

            $runtime->writeToSocket($encoded);
        }
    }

    /**
     * Replays one durable pending publish record without reordering across other record kinds.
     *
     * @throws ConnectingToBrokerFailedException
     * @throws DataTransferException
     */
    public function replayPendingPublishRecord(
        Mqtt5Session $session,
        ClientRuntime $runtime,
        Repository $repository,
        PendingPublish $pending,
    ): void
    {
        $packetId = $pending->messageId;

        if ($session->isPublishInFlight($packetId) || $session->isPubRelInFlight($packetId)) {
            return;
        }

        $isPubRel = $pending->isAwaitingPubComp();

        // PUBREL is not a PUBLISH and does not consume Receive Maximum credit; replaying
        // all PUBREL-pending records first must not stop at the credit limit.
        if (!$isPubRel && !$this->hasPublishCredit($session)) {
            return;
        }

        $now       = $runtime->currentDateTimeImmutable();
        $nowMicros = UtcTime::fromDateTimeImmutable($now)->toMicroseconds();

        if ($isPubRel) {
            $encoded = $this->gateway->encodeOutboundPacket($session, new PubRelPacket($packetId));

            $session->markPubRelInFlight($packetId);
            $repository->recordOutgoingTransmission($packetId, $now);
            $runtime->writeToSocket($encoded);
            unset($this->expiringPublishIds[$packetId]);

            return;
        }

        if (!$pending->hasBeenSent() && $pending->expiresAt !== null && $this->isPendingPublishExpired($pending, $nowMicros)) {
            $this->discardExpiredPublish($session, $packetId);
            unset($this->expiringPublishIds[$packetId]);

            return;
        }

        $options    = $pending->publishOptions;
        $properties = $this->buildPublishProperties(
            options: $options,
            messageExpiryInterval: $this->effectiveExpiryInterval($pending, $nowMicros),
            omitTopicAlias: $this->shouldOmitTopicAliasOnReplay($session, $options)
        );

        $packet = new PublishPacket(
            topic: $pending->topicName,
            payload: $pending->payload,
            qualityOfService: $pending->qualityOfService,
            duplicate: $pending->hasBeenSent(),
            retain: $pending->retain,
            packetId: $packetId,
            properties: $properties
        );

        $encoded = $this->context->codec->encode($packet);
        $maximum = $session->getConnectionInfo()?->maximumPacketSize;

        if ($maximum !== null && strlen($encoded) > $maximum) {
            if ($pending->hasBeenSent()) {
                // Never delete an unacknowledged in-flight record: it remains durable and
                // recovery aborts rather than silently dropping the QoS exchange.
                throw new ConnectingToBrokerFailedException(
                    code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED,
                    error: sprintf(
                        'Cannot resume PUBLISH [%d] because it exceeds the maximum packet size [%d] negotiated by the broker.',
                        $packetId,
                        $maximum
                    )
                );
            }

            $repository->removePendingOutgoing($packetId, OutgoingKind::PUBLISH, $pending->state);
            $this->settlePublishHandle(packetId: $packetId, result: new AcknowledgementResult(
                reasonCode: ReasonCode::PACKET_TOO_LARGE,
                reasonString: 'The pending message exceeds the maximum packet size negotiated by the broker.',
                userProperties: [],
                packetId: $packetId
            ));
            unset($this->expiringPublishIds[$packetId]);

            return;
        }

        $this->registerOutboundTopicAlias($session, $packet);
        $session->markPublishInFlight($packetId);
        $repository->recordOutgoingTransmission($packetId, $now);
        $runtime->writeToSocket($encoded);
        unset($this->expiringPublishIds[$packetId]);
    }

    /**
     * Starts queued or pending QoS 1/2 publishes while the server receive maximum allows it.
     *
     * @throws DataTransferException
     */
    public function flushPendingOutgoingMessages(Mqtt5Session $session, ClientRuntime $runtime, bool $allowReconnect = true): void
    {
        $repository = $this->context->getRepository();

        while (!$this->pendingPublishQueue->isEmpty()) {
            $session  = $this->context->getSession($session);
            $packetId = $this->pendingPublishQueue->bottom();
            $pending  = $repository->getPendingOutgoing($packetId);

            if (!$pending instanceof PendingPublish) {
                $this->pendingPublishQueue->dequeue();
                unset($this->expiringPublishIds[$packetId]);

                continue;
            }

            if ($session->isPublishInFlight($packetId) || $session->isPubRelInFlight($packetId)) {
                $this->pendingPublishQueue->dequeue();

                continue;
            }

            if (!$pending->isAwaitingPubComp() && !$this->hasPublishCredit($session)) {
                break;
            }

            $now       = $runtime->currentDateTimeImmutable();
            $nowMicros = UtcTime::fromDateTimeImmutable($now)->toMicroseconds();

            if ($pending->isAwaitingPubComp()) {
                $encoded = $this->gateway->encodeOutboundPacket($session, new PubRelPacket($packetId));

                $session->markPubRelInFlight($packetId);
                $repository->recordOutgoingTransmission($packetId, $now);

                if (!$this->gateway->writeFlushedPacket($runtime, $encoded, $allowReconnect)) {
                    return;
                }

                $this->pendingPublishQueue->dequeue();

                continue;
            }

            if (!$pending->hasBeenSent() && $pending->expiresAt !== null && $this->isPendingPublishExpired($pending, $nowMicros)) {
                $this->discardExpiredPublish($session, $packetId);
                $this->pendingPublishQueue->dequeue();

                continue;
            }

            $options    = $pending->publishOptions;
            $properties = $this->buildPublishProperties(
                options: $options,
                messageExpiryInterval: $this->effectiveExpiryInterval($pending, $nowMicros),
                omitTopicAlias: $this->shouldOmitTopicAliasOnReplay($session, $options)
            );

            $packet = new PublishPacket(
                topic: $pending->topicName,
                payload: $pending->payload,
                qualityOfService: $pending->qualityOfService,
                duplicate: $pending->hasBeenSent(),
                retain: $pending->retain,
                packetId: $packetId,
                properties: $properties
            );

            $encoded = $this->context->codec->encode($packet);
            $maximum = $session->getConnectionInfo()?->maximumPacketSize;

            if ($maximum !== null && strlen($encoded) > $maximum) {
                if ($pending->hasBeenSent()) {
                    throw new ConnectingToBrokerFailedException(
                        code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED,
                        error: sprintf(
                            'Cannot resume PUBLISH [%d] because it exceeds the maximum packet size [%d] negotiated by the broker.',
                            $packetId,
                            $maximum
                        )
                    );
                }

                $repository->removePendingOutgoing($packetId, OutgoingKind::PUBLISH, $pending->state);
                $this->settlePublishHandle(packetId: $packetId, result: new AcknowledgementResult(
                    reasonCode: ReasonCode::PACKET_TOO_LARGE,
                    reasonString: 'The pending message exceeds the maximum packet size negotiated by the broker.',
                    userProperties: [],
                    packetId: $packetId
                ));
                $this->pendingPublishQueue->dequeue();

                continue;
            }

            $this->registerOutboundTopicAlias($session, $packet);
            $session->markPublishInFlight($packetId);
            $repository->recordOutgoingTransmission($packetId, $now);

            if (!$this->gateway->writeFlushedPacket($runtime, $encoded, $allowReconnect)) {
                return;
            }

            $this->pendingPublishQueue->dequeue();
            unset($this->expiringPublishIds[$packetId]);
        }
    }

    /**
     * Rebuilds the ordered pending-publish queue from repository state, e.g. after reconnect.
     */
    public function rebuildPendingPublishQueue(Repository $repository): void
    {
        $this->pendingPublishQueue = new \SplQueue();
        $this->expiringPublishIds  = [];

        $pubRelMessages = [];
        $otherMessages  = [];

        foreach ($repository->getPendingOutgoingMessages() as $pending) {
            if (!$pending instanceof PendingPublish) {
                continue;
            }

            if ($pending->expiresAt !== null) {
                $this->expiringPublishIds[$pending->messageId] = true;
            }

            if ($pending->isAwaitingPubComp()) {
                $pubRelMessages[] = $pending;
            } else {
                $otherMessages[] = $pending;
            }
        }

        usort(
            array: $pubRelMessages,
            callback: static fn (PendingPublish $left, PendingPublish $right): int => ($left->pubRecSequence ?? PHP_INT_MAX)
                <=> ($right->pubRecSequence ?? PHP_INT_MAX)
        );

        foreach (array_merge($pubRelMessages, $otherMessages) as $pending) {
            $this->pendingPublishQueue->enqueue($pending->messageId);
        }
    }

    /**
     * Discards queued outgoing messages whose absolute message-expiry deadline has passed.
     */
    public function expireQueuedPublishes(Mqtt5Session $session, ClientRuntime $runtime): void
    {
        if ($this->expiringPublishIds === []) {
            return;
        }

        $nowMicros  = UtcTime::fromDateTimeImmutable($runtime->currentDateTimeImmutable())->toMicroseconds();
        $repository = $this->context->getRepository();

        foreach (array_keys($this->expiringPublishIds) as $packetId) {
            $pending = $repository->getPendingOutgoing($packetId);

            if (!$pending instanceof PendingPublish) {
                unset($this->expiringPublishIds[$packetId]);

                continue;
            }

            if ($session->isPublishInFlight($packetId)) {
                continue;
            }

            if ($pending->isAwaitingPubComp()) {
                continue;
            }

            if ($pending->hasBeenSent()) {
                continue;
            }

            if ($this->isPendingPublishExpired($pending, $nowMicros)) {
                $this->discardExpiredPublish($session, $packetId);
                unset($this->expiringPublishIds[$packetId]);
            }
        }
    }

    /**
     * Determines whether the absolute message-expiry deadline of a pending publish has passed.
     */
    public function isPendingPublishExpired(PendingPublish $message, int $nowMicros): bool
    {
        if ($message->expiresAt === null) {
            return false;
        }

        return UtcTime::fromDateTimeImmutable($message->expiresAt)->toMicroseconds() <= $nowMicros;
    }

    /**
     * Returns the remaining message-expiry interval in whole seconds, if the message expires.
     */
    public function effectiveExpiryInterval(PendingPublish $message, int $nowMicros): ?int
    {
        if ($message->expiresAt === null) {
            return null;
        }

        $original  = $message->publishOptions?->messageExpiryInterval;
        $remaining = UtcTime::fromDateTimeImmutable($message->expiresAt)->toMicroseconds() - $nowMicros;

        if ($remaining <= 0) {
            return 0;
        }

        $seconds = intdiv($remaining + 999_999, 1_000_000);

        return $original !== null ? min($original, $seconds) : $seconds;
    }

    /**
     * Determines whether a replayed topic alias exceeds the newly negotiated broker maximum.
     */
    public function shouldOmitTopicAliasOnReplay(Mqtt5Session $session, ?PublishOptions $options): bool
    {
        $topicAlias = $options?->topicAlias;

        if ($topicAlias === null) {
            return false;
        }

        $maximum = $session->getConnectionInfo()?->topicAliasMaximum ?? 0;

        return $topicAlias > $maximum;
    }

    /**
     * Removes and settles an expired queued publish.
     */
    public function discardExpiredPublish(Mqtt5Session $session, int $packetId): void
    {
        $this->context->getRepository()->removePendingOutgoing($packetId, OutgoingKind::PUBLISH);
        $session->releasePublishCredit($packetId);

        $this->settlePublishHandle(packetId: $packetId, result: new AcknowledgementResult(
            reasonCode: ReasonCode::UNSPECIFIED_ERROR,
            reasonString: 'The message expired before it could be sent.',
            userProperties: [],
            packetId: $packetId
        ));
    }

    /**
     * Settles and forgets the acknowledgement handle belonging to the given packet identifier.
     */
    public function settlePublishHandle(int $packetId, AcknowledgementResult $result): void
    {
        unset($this->expiringPublishIds[$packetId]);

        $handle = $this->pendingPublishHandles[$packetId] ?? null;
        unset($this->pendingPublishHandles[$packetId]);

        if ($handle !== null && !$handle->isSettled()) {
            $handle->settle($result);
        }
    }

    /**
     * Clears the pending publish queue and its expiry bookkeeping.
     */
    public function resetQueue(): void
    {
        $this->pendingPublishQueue = new \SplQueue();
        $this->expiringPublishIds  = [];
    }

    /**
     * Settles all runtime publish acknowledgement handles.
     */
    public function settlePendingPublishHandles(string $message): void
    {
        foreach ($this->pendingPublishHandles as $packetId => $handle) {
            if (!$handle->isSettled()) {
                try {
                    $handle->settle(new AcknowledgementResult(
                        reasonCode: ReasonCode::UNSPECIFIED_ERROR,
                        reasonString: $message,
                        userProperties: [],
                        packetId: $packetId
                    ));
                } catch (\Throwable) {
                    // User callbacks must not prevent the client from discarding stale session state.
                }
            }
        }
        $this->pendingPublishHandles = [];
    }
}
