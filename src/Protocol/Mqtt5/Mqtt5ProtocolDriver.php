<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\AcknowledgementHandle;
use PhpMqtt\Client\AcknowledgementResult;
use PhpMqtt\Client\AuthenticationChallenge;
use PhpMqtt\Client\ConnectionInfo;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Contracts\Repository;
use PhpMqtt\Client\DisconnectOptions;
use PhpMqtt\Client\Exceptions\ConfigurationInvalidException;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\Exceptions\EnhancedAuthenticationException;
use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Exceptions\UnsupportedFeatureException;
use PhpMqtt\Client\MessageContext;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Persistence\OutgoingKind;
use PhpMqtt\Client\Persistence\OutgoingState;
use PhpMqtt\Client\Persistence\PendingIncomingPublish;
use PhpMqtt\Client\Persistence\PendingPublish;
use PhpMqtt\Client\Persistence\PendingSubscribe;
use PhpMqtt\Client\Persistence\PendingUnsubscribe;
use PhpMqtt\Client\Persistence\SubscriptionRecord;
use PhpMqtt\Client\Persistence\UtcTime;
use PhpMqtt\Client\Protocol\Packet;
use PhpMqtt\Client\Protocol\PacketCodec;
use PhpMqtt\Client\Protocol\ProtocolDriver;
use PhpMqtt\Client\Protocol\Session;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\PublishProperties;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\ReceivedMessage;
use PhpMqtt\Client\Runtime\ClientRuntime;
use PhpMqtt\Client\Runtime\SubscriptionRegistry;
use PhpMqtt\Client\ServerDisconnect;
use PhpMqtt\Client\SubscribeOptions;
use PhpMqtt\Client\Subscription;
use PhpMqtt\Client\SubscriptionOptions;
use PhpMqtt\Client\TopicFilterResult;
use PhpMqtt\Client\UnsubscribeOptions;
use PhpMqtt\Client\UserProperty;
use PhpMqtt\Client\WillOptions;

/**
 * MQTT 5 protocol driver.
 *
 * Implements the MQTT 5 CONNECT/CONNACK connection handshake, negotiated
 * connection state, publishing with QoS 0/1/2 acknowledgement flows,
 * subscribing and unsubscribing with MQTT 5 properties and reason codes,
 * inbound message delivery with typed message context, negative
 * acknowledgements, QoS 2 pending state and reconnect replay from logical
 * pending state. It also enforces the negotiated receive maximum flow control
 * quota, maximum packet size in both directions, connection-scoped topic
 * aliases in both directions, absolute message-expiry deadlines, bounded
 * enhanced authentication and re-authentication, client/server DISCONNECT
 * handling, will properties and reconnect session recovery.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class Mqtt5ProtocolDriver implements ProtocolDriver // NOSONAR - single stateful MQTT 5 engine; split tracked on project board.
{
    private PacketCodec $codec;

    private ?Repository $repository = null;

    private ?Mqtt5Session $session = null;

    private ?Mqtt5ConnectionOptions $connectOptions = null;

    private ?ServerDisconnect $lastServerDisconnect = null;

    private ?\Closure $authenticationHandler = null;

    private bool $hasConnectedBefore = false;

    /** @var array<int, AcknowledgementHandle> */
    private array $pendingPublishHandles = [];

    /** @var \SplQueue<int> Packet ids of pending outgoing publishes awaiting transmission or replay. */
    private \SplQueue $pendingPublishQueue;

    /** @var array<int, true> Pending outgoing publish packet ids which carry a message-expiry deadline. */
    private array $expiringPublishIds = [];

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

    private ?int $negotiatedSessionExpiryInterval = null;

    /**
     * Creates a new MQTT 5 protocol driver.
     *
     * The client identifier is supplied at construction time because the frozen
     * {@see ProtocolDriver::connect()} seam does not carry it separately.
     */
    public function __construct(
        private string $clientId = '',
        ?PacketCodec $codec = null,
    )
    {
        $this->codec               = $codec ?? new Mqtt5PacketCodec();
        $this->pendingPublishQueue = new \SplQueue();
    }

    /**
     * {@inheritDoc}
     */
    public function setAuthenticationHandler(?callable $handler): void
    {
        $this->authenticationHandler = $handler === null ? null : \Closure::fromCallable($handler);
    }

    /**
     * {@inheritDoc}
     */
    public function getLastServerDisconnect(): ?ServerDisconnect
    {
        return $this->lastServerDisconnect;
    }

    /**
     * {@inheritDoc}
     */
    public function reauthenticate(Session $session, ClientRuntime $runtime): void
    {
        $session = $this->getSession($session);
        $options = $this->connectOptions ?? $runtime->getSettings()->getMqtt5Options();

        if ($options === null || $options->authenticationMethod === null) {
            throw new ConfigurationInvalidException(
                'Re-authentication requires an authentication method configured in the CONNECT options.'
            );
        }

        $method = $options->authenticationMethod;

        $initialData = $this->authenticationHandler !== null
            ? $this->invokeAuthenticationHandler(
                method: $method,
                serverData: null,
                reasonCode: ReasonCode::REAUTHENTICATE,
                reauthentication: true,
                round: 0,
                reasonString: null,
                userProperties: []
            )
            : $options->authenticationData;

        $encoded = $this->encodeOutboundPacket(
            session: $session,
            packet: new AuthPacket(ReasonCode::REAUTHENTICATE, $method, $initialData)
        );

        $runtime->writeToSocket($encoded);

        $settings  = $runtime->getSettings();
        $startedAt = $runtime->now();
        $rounds    = 0;

        while (true) {
            $packet = $this->readNextPacket(
                runtime: $runtime,
                settings: $settings,
                startedAt: $startedAt,
                maximumPacketSize: $this->maximumInboundPacketSize($runtime)
            );

            if ($packet instanceof AuthPacket) {
                if ($options->requestProblemInformation === false
                    && ($packet->reasonString !== null || $packet->userProperties !== [])
                ) {
                    $this->failWithDisconnect(
                        session: $session,
                        runtime: $runtime,
                        reasonCode: ReasonCode::PROTOCOL_ERROR,
                        message: 'The broker sent Reason String or User Properties on AUTH although Request Problem Information was zero.'
                    );
                }

                if ($packet->authenticationMethod !== $method) {
                    throw new ProtocolViolationException(
                        'The AUTH authentication method is missing or does not match the method used for the connection'
                    );
                }

                if ($packet->reasonCode === ReasonCode::SUCCESS) {
                    return;
                }

                if ($packet->reasonCode !== ReasonCode::CONTINUE_AUTHENTICATION) {
                    throw new ProtocolViolationException(sprintf(
                        'The AUTH reason code [%s] is not valid from the broker during re-authentication',
                        $packet->reasonCode->name
                    ));
                }

                $rounds++;

                if ($rounds > ConnectionHandshake::MAX_AUTH_ROUNDS) {
                    throw new EnhancedAuthenticationException(sprintf(
                        'The broker exceeded the maximum of %d enhanced authentication rounds during re-authentication.',
                        ConnectionHandshake::MAX_AUTH_ROUNDS
                    ));
                }

                $responseData = $this->invokeAuthenticationHandler(
                    method: $method,
                    serverData: $packet->authenticationData,
                    reasonCode: $packet->reasonCode,
                    reauthentication: true,
                    round: $rounds,
                    reasonString: $packet->reasonString,
                    userProperties: $packet->userProperties
                );

                $response = new AuthPacket(ReasonCode::CONTINUE_AUTHENTICATION, $method, $responseData);

                $runtime->writeToSocket($this->encodeOutboundPacket($session, $response));

                continue;
            }

            if ($packet instanceof DisconnectPacket) {
                $serverDisconnect = $this->buildServerDisconnect($packet);

                $this->lastServerDisconnect = $serverDisconnect;
                $this->logServerDisconnect(runtime: $runtime, disconnect: $serverDisconnect, when: 'during re-authentication');

                $session->markDisconnected();
                $runtime->closeTransport();

                throw new EnhancedAuthenticationException(sprintf(
                    'The broker closed the connection during re-authentication with reason code [%s].',
                    $serverDisconnect->reasonCode->name
                ));
            }

            if ($packet instanceof ConnAckPacket) {
                throw new ProtocolViolationException(
                    'The broker must not send a CONNACK packet during re-authentication'
                );
            }

            $this->handleConnectedPacket($session, $runtime, $packet);

            if (!$runtime->isConnected()) {
                throw new EnhancedAuthenticationException('The connection was closed while re-authenticating.');
            }
        }
    }

    /**
     * {@inheritDoc}
     */
    public function connect(
        ClientRuntime $runtime,
        Repository $repository,
        ConnectionSettings $settings,
        Mqtt5ConnectionOptions $options,
    ): Session
    {
        $this->validateConnectionConfiguration($settings, $options);

        $this->repository                      = $repository;
        $this->connectOptions                  = $options;
        $this->lastServerDisconnect            = null;
        $this->knownSubscriptionIdentifiers    = [];
        $this->pendingPublishQueue             = new \SplQueue();
        $this->expiringPublishIds              = [];
        $this->negotiatedSessionExpiryInterval = null;

        if ($options->cleanStart) {
            $this->settlePendingHandles('The session was reset by a clean start.');
            $this->pendingSubscribeOperations  = [];
            $this->pendingSubscriptionBindings = [];
            $this->pendingUnsubscribes         = [];
            $this->verifiedSubscriptionFilters = [];
        }

        foreach ($repository->getSubscriptions() as $subscription) {
            if ($subscription->subscriptionIdentifier !== null) {
                $this->knownSubscriptionIdentifiers[$subscription->subscriptionIdentifier] = true;
            }
        }

        if ($options->will !== null
            && $options->will->willDelayInterval > 0
            && $options->sessionExpiryInterval === 0
        ) {
            $runtime->getLogger()->debug(
                'The will delay interval is ignored by the broker because the session expiry interval is zero.'
            );
        }

        $connectPacket = $this->buildConnectPacket($settings, $options);
        $session       = new Mqtt5Session();
        $session->setInboundTopicAliasMaximum($options->topicAliasMaximum);
        $session->setInboundReceiveMaximum($options->receiveMaximum);

        $this->session = $session;

        $runtime->getReceiveBuffer()->replace('');

        try {
            $runtime->writeToSocket($this->codec->encode($connectPacket));
        } catch (DataTransferException $e) {
            throw new ConnectingToBrokerFailedException(
                code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED,
                error: 'A connection could not be established due to data transfer issues while sending CONNECT.',
                connectionErrorCode: null,
                connectionErrorMessage: $e->getMessage()
            );
        }

        try {
            $connAck = $this->performHandshake($runtime, $settings, $options, $connectPacket);
        } catch (DataTransferException $e) {
            throw new ConnectingToBrokerFailedException(
                code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED,
                error: 'A connection could not be established due to data transfer issues while waiting for CONNACK.',
                connectionErrorCode: null,
                connectionErrorMessage: $e->getMessage()
            );
        }

        $connectionInfo = $this->buildConnectionInfo($connAck);

        if ($connectionInfo->assignedClientIdentifier !== null) {
            $this->clientId = $connectionInfo->assignedClientIdentifier;
        }

        $session->setConnectionInfo($connectionInfo);
        $session->markConnected();

        $negotiatedInterval                    = $connectionInfo->sessionExpiryInterval ?? $options->sessionExpiryInterval;
        $this->negotiatedSessionExpiryInterval = $negotiatedInterval;

        $metadata = $repository->getSessionMetadata();

        if ($metadata !== null) {
            $now = $runtime->currentDateTimeImmutable();

            // The session-expiry interval starts when the network connection ends, not at
            // CONNACK. While connected, no local expiry deadline exists; disconnect paths
            // persist the deadline using the effective interval.
            $repository->saveSessionMetadata(
                $metadata->withLastConnectedAt($now)->withSessionExpiry($negotiatedInterval, null)
            );
        }

        $runtime->getPingTimer()->setConnectionKeepAliveInterval($connectionInfo->serverKeepAlive);

        if ($connectionInfo->serverReference !== null) {
            $runtime->getLogger()->warning(
                message: 'The broker supplied server reference [{serverReference}]. Automatic redirection is not supported; '
                    . 'the client never follows server references automatically.',
                context: ['serverReference' => $connectionInfo->serverReference]
            );
        }

        $isReconnect = $this->hasConnectedBefore;

        if ($connAck->sessionPresent) {
            foreach ($repository->getSubscriptions() as $subscription) {
                if (!$repository->isSubscriptionProvisional($subscription->topicFilter)) {
                    $this->verifiedSubscriptionFilters[$subscription->topicFilter] = true;
                }
            }

            $this->replayPendingOutgoingMessages($session, $runtime, $repository);
        } else {
            // MQTT 5 requires a client to discard all session-scoped state when the broker
            // reports Session Present 0. Keeping pending QoS operations or handles from a
            // discarded session can replay old packets with reused packet identifiers.
            $this->discardSessionScopedState($repository);

            if ($isReconnect || $repository->countSubscriptions() > 0) {
                $this->restoreSubscriptionsAfterSessionLoss($session, $runtime, $repository);
            }
        }

        $this->hasConnectedBefore = true;

        return $session;
    }

    /**
     * {@inheritDoc}
     */
    public function disconnect(Session $session, ClientRuntime $runtime, ?DisconnectOptions $options = null): void
    {
        $connectOptions = $this->connectOptions ?? $runtime->getSettings()->getMqtt5Options();
        $settings       = $runtime->getSettings();

        if (($options?->reasonCode ?? ReasonCode::SUCCESS) === ReasonCode::DISCONNECT_WITH_WILL_MESSAGE
            && $connectOptions?->will === null
            && !$settings->hasLastWill()
        ) {
            throw new ProtocolViolationException(
                'The DISCONNECT reason code [DISCONNECT_WITH_WILL_MESSAGE] requires a will message configured in CONNECT'
            );
        }

        if ($options !== null
            && $options->sessionExpiryInterval !== null
            && $options->sessionExpiryInterval > 0
            && ($connectOptions === null || $connectOptions->sessionExpiryInterval === 0)
        ) {
            throw new ProtocolViolationException(
                'The session expiry interval in DISCONNECT must not be changed from zero to a non-zero value'
            );
        }

        $packet = new DisconnectPacket(
            reasonCode: $options?->reasonCode ?? ReasonCode::SUCCESS,
            sessionExpiryInterval: $options?->sessionExpiryInterval,
            reasonString: $options?->reasonString,
            userProperties: $options?->userProperties ?? []
        );

        $runtime->writeToSocket($this->encodeOutboundPacket($this->getSession($session), $packet));

        $repository = $this->repository;
        $interval   = $options?->sessionExpiryInterval
            ?? $this->negotiatedSessionExpiryInterval
            ?? $connectOptions?->sessionExpiryInterval
            ?? 0;

        $this->persistSessionExpiryAfterDisconnect($runtime, $interval);

        if ($interval === 0 && $repository !== null) {
            $repository->discardSessionState(true);
            $this->verifiedSubscriptionFilters = [];
        }
    }

    /**
     * Persists the local session-expiry deadline when the network connection ends.
     */
    private function persistSessionExpiryAfterDisconnect(ClientRuntime $runtime, int $interval): void
    {
        $repository = $this->repository;
        $metadata   = $repository?->getSessionMetadata();

        if ($repository === null || $metadata === null) {
            return;
        }

        $now       = $runtime->currentDateTimeImmutable();
        $expiresAt = $interval > 0
            ? UtcTime::fromDateTimeImmutable($now)->plusSeconds($interval)->toDateTimeImmutable()
            : null;

        $repository->saveSessionMetadata($metadata->withSessionExpiry($interval, $expiresAt));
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
        $repository = $this->getRepository();
        $session    = $this->getSession($session);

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
            $encoded = $this->encodeOutboundPacket($session, $packet);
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
            $this->writePublishPacket(runtime: $runtime, encoded: $encoded, packet: $packet);
        } elseif ($this->hasPublishCredit($session)) {
            $repository->recordOutgoingTransmission($packetId, $runtime->currentDateTimeImmutable());
            $session->markPublishInFlight($packetId);
            $this->registerOutboundTopicAlias($session, $packet);

            $this->writePublishPacket(runtime: $runtime, encoded: $encoded, packet: $packet);
        } else {
            $this->pendingPublishQueue->enqueue($packetId);

            if ($pending?->expiresAt !== null) {
                $this->expiringPublishIds[$packetId] = true;
            }
        }

        return $handle;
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
        $session        = $this->getSession($session);
        $connectionInfo = $session->getConnectionInfo();
        $repository     = $this->getRepository();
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
            $session = $this->getSession($session);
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
                $encoded = $this->encodeOutboundPacket($session, $packet);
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

            $this->writeFlushedPacket(runtime: $runtime, encoded: $encoded);
        }

        return $handle;
    }

    /**
     * Determines whether a subscription request can be reconciled without wire traffic.
     */
    private function shouldBindWithoutWire(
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
    private function buildWireSubscriptionEntry(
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
    private function bindExistingSubscriptionWithoutWire(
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
        $session    = $this->getSession($session);
        $repository = $this->getRepository();

        $pending  = $repository->createPendingUnsubscribe($options->topicFilters, $options->userProperties);
        $packetId = $pending->messageId;

        $handle = new AcknowledgementHandle(
            packetIdentifier: $packetId,
            messageType: MessageType::UNSUBSCRIBE_ACKNOWLEDGEMENT
        );

        try {
            $encoded = $this->encodeOutboundPacket(session: $session, packet: new UnsubscribePacket(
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

        $this->writeFlushedPacket(runtime: $runtime, encoded: $encoded);

        return $handle;
    }

    /**
     * Finds an active durable subscription record for the exact topic filter.
     */
    private function findActiveSubscription(string $topicFilter): ?SubscriptionRecord
    {
        foreach ($this->getRepository()->getSubscriptions() as $subscription) {
            if ($subscription->topicFilter === $topicFilter) {
                return $subscription;
            }
        }

        return null;
    }

    /**
     * Finds a pending SUBSCRIBE message containing a record equivalent to the requested one.
     */
    private function findEquivalentPendingSubscribe(string $topicFilter, SubscriptionRecord $requested): ?PendingSubscribe
    {
        foreach ($this->getRepository()->getPendingOutgoingMessages() as $pending) {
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
    private function findPendingUnsubscribeForFilter(string $topicFilter): ?int
    {
        foreach ($this->getRepository()->getPendingOutgoingMessages() as $pending) {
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
    private function assertSubscriptionSupported(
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
    private function groupSubscriptionsForPackets(array $subscriptions): array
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
     * {@inheritDoc}
     */
    public function loopOnce(
        Session $session,
        ClientRuntime $runtime,
        float $loopStartedAt,
        bool $allowSleep = false,
        int $sleepMicroseconds = 100000,
    ): void
    {
        try {
            $this->loopOnceInternal($session, $runtime, $allowSleep, $sleepMicroseconds);
        } catch (ProtocolViolationException|InvalidMessageException $e) {
            // A protocol-violating or malformed broker packet makes the connection unusable.
            // Close it locally before reporting the violation so the client cannot continue
            // operating on corrupted protocol state.
            $interval = $this->negotiatedSessionExpiryInterval
                ?? $this->connectOptions?->sessionExpiryInterval
                ?? 0;
            $this->persistSessionExpiryAfterDisconnect($runtime, $interval);

            $this->getSession($session)->markDisconnected();
            $runtime->closeTransport();

            throw $e;
        }
    }

    /**
     * Performs one loop iteration. Protocol violations are handled by {@see self::loopOnce()}.
     */
    private function loopOnceInternal(
        Session $session,
        ClientRuntime $runtime,
        bool $allowSleep = false,
        int $sleepMicroseconds = 100000,
    ): void
    {
        $session                  = $this->getSession($session);
        $maximumInboundPacketSize = $this->maximumInboundPacketSize($runtime);

        while (true) {
            $chunk = $runtime->readFromSocketWithAutoReconnect(ClientRuntime::SOCKET_READ_BUFFER_SIZE, true);

            if ($chunk === '' && $allowSleep && $sleepMicroseconds > 0 && $runtime->getReceiveBuffer()->length() === 0) {
                $ready = $runtime->waitForReadable($sleepMicroseconds);
                if ($ready === null) {
                    $runtime->sleepMicroseconds($sleepMicroseconds);
                } elseif ($ready) {
                    $chunk = $runtime->readFromSocketWithAutoReconnect(ClientRuntime::SOCKET_READ_BUFFER_SIZE, true);
                }
            }

            if ($chunk === '') {
                break;
            }

            $runtime->getReceiveBuffer()->append($chunk);

            $this->assertBufferedInboundPacketSize($runtime, $maximumInboundPacketSize, $session);

            $session = $this->getSession($session);

            if (strlen($chunk) < ClientRuntime::SOCKET_READ_BUFFER_SIZE) {
                break;
            }
        }

        if ($runtime->getReceiveBuffer()->length() > 0) {
            $this->processBuffer($session, $runtime);
        }

        if (!$runtime->isConnected()) {
            return;
        }

        $session = $this->getSession($session);

        $this->expireQueuedPublishes($session, $runtime);
        $this->flushPendingOutgoingMessages($this->getSession($session), $runtime);

        if (!$runtime->isConnected()) {
            return;
        }

        $runtime->handlePingTimeout();

        if (!$runtime->isConnected()) {
            return;
        }

        if ($runtime->getPingTimer()->shouldSendPing()) {
            $encoded = $this->encodeOutboundPacket($this->getSession($session), new PingReqPacket());
            $runtime->writeToSocketWithAutoReconnect($encoded);
            $runtime->getPingTimer()->expectPingResponse();
        }
    }

    /**
     * Returns the active MQTT 5 session, preferring the most recent connection attempt.
     */
    private function getSession(Session $session): Mqtt5Session
    {
        if ($this->session !== null) {
            return $this->session;
        }

        if ($session instanceof Mqtt5Session) {
            return $session;
        }

        throw new \LogicException('The MQTT 5 protocol driver does not have an active session.');
    }

    /**
     * Validates the connection configuration before a CONNECT packet is sent.
     *
     * @throws ConfigurationInvalidException
     */
    private function validateConnectionConfiguration(ConnectionSettings $settings, Mqtt5ConnectionOptions $options): void
    {
        if ($options->will !== null && $settings->hasLastWill()) {
            throw new ConfigurationInvalidException(
                'MQTT 5 connection options and connection settings must not both configure a last will.'
            );
        }
    }

    /**
     * Determines whether the client has stored local session state that can be resumed.
     */
    private function hasLocalSessionState(ClientRuntime $runtime): bool
    {
        if ($this->hasConnectedBefore && ($this->connectOptions?->sessionExpiryInterval ?? 0) > 0) {
            return true;
        }

        $repository = $this->getRepository();

        if ($repository->countSubscriptions() > 0
            || $repository->countPendingOutgoing() > 0
            || $repository->countPendingIncoming() > 0
        ) {
            return true;
        }

        // An MQTT 5 session can exist with no remaining durable records (for example after all
        // subscriptions were removed and pending operations completed). A persisted, unexpired
        // session-expiry metadata entry still proves that the broker may return Session Present 1.
        $metadata = $repository->getSessionMetadata();

        if ($metadata === null || ($metadata->sessionExpiryInterval ?? 0) <= 0) {
            return false;
        }

        if ($metadata->sessionExpiresAt === null) {
            return true;
        }

        return !UtcTime::fromDateTimeImmutable($metadata->sessionExpiresAt)->isAtOrBefore(UtcTime::now($runtime->getClock()));
    }

    /**
     * Builds the typed CONNECT packet from the immutable settings and options.
     */
    private function buildConnectPacket(ConnectionSettings $settings, Mqtt5ConnectionOptions $options): ConnectPacket
    {
        $connectProperties = new ConnectProperties(
            sessionExpiryInterval: $options->sessionExpiryInterval,
            receiveMaximum: $options->receiveMaximum,
            maximumPacketSize: $options->maximumPacketSize,
            topicAliasMaximum: $options->topicAliasMaximum,
            requestResponseInformation: $options->requestResponseInformation,
            requestProblemInformation: $options->requestProblemInformation,
            userProperties: $options->userProperties,
            authenticationMethod: $options->authenticationMethod,
            authenticationData: $options->authenticationData
        );

        return new ConnectPacket(
            clientId: $this->clientId,
            cleanStart: $options->cleanStart,
            keepAlive: $settings->getKeepAliveInterval(),
            properties: $connectProperties,
            will: $this->buildWillMessage($settings, $options),
            username: $settings->getUsername(),
            password: $settings->getPassword()
        );
    }

    /**
     * Builds the MQTT 5 will message from the explicit options or the legacy settings.
     */
    private function buildWillMessage(ConnectionSettings $settings, Mqtt5ConnectionOptions $options): ?WillMessage
    {
        if ($options->will !== null) {
            return $this->buildWillMessageFromOptions($options->will);
        }

        if (!$settings->hasLastWill()) {
            return null;
        }

        return new WillMessage(
            topic: (string) $settings->getLastWillTopic(),
            payload: (string) $settings->getLastWillMessage(),
            qualityOfService: $settings->getLastWillQualityOfService(),
            retain: $settings->shouldRetainLastWill()
        );
    }

    /**
     * Maps MQTT 5 will options to a typed will message.
     */
    private function buildWillMessageFromOptions(WillOptions $will): WillMessage
    {
        return new WillMessage(
            topic: $will->topic,
            payload: $will->payload,
            qualityOfService: $will->qualityOfService,
            retain: $will->retain,
            properties: new WillProperties(
                willDelayInterval: $will->willDelayInterval,
                payloadFormatIndicator: $will->payloadFormatIndicator,
                messageExpiryInterval: $will->messageExpiryInterval,
                contentType: $will->contentType,
                responseTopic: $will->responseTopic,
                correlationData: $will->correlationData,
                userProperties: $will->userProperties
            )
        );
    }

    /**
     * Performs the connection handshake until a successful CONNACK was received.
     *
     * @throws ConnectingToBrokerFailedException
     * @throws ProtocolViolationException
     */
    private function performHandshake(
        ClientRuntime $runtime,
        ConnectionSettings $settings,
        Mqtt5ConnectionOptions $options,
        ConnectPacket $connectPacket,
    ): ConnAckPacket
    {
        $handshake = new ConnectionHandshake(
            clientId: $connectPacket->clientId,
            options: $options,
            hasLocalSessionState: $this->hasLocalSessionState($runtime)
        );
        $startedAt = $runtime->now();

        while (!$handshake->getState()->isTerminal()) {
            $packet = $this->readNextPacket(
                runtime: $runtime,
                settings: $settings,
                startedAt: $startedAt,
                maximumPacketSize: $options->maximumPacketSize
            );

            if ($packet instanceof DisconnectPacket) {
                $serverDisconnect = $this->buildServerDisconnect($packet);

                $this->lastServerDisconnect = $serverDisconnect;
                $this->logServerDisconnect(runtime: $runtime, disconnect: $serverDisconnect, when: 'during the handshake');

                $this->throwDisconnectFailure($packet);
            }

            if ($packet instanceof AuthPacket
                && $handshake->getAuthPacketCount() >= ConnectionHandshake::MAX_AUTH_ROUNDS
            ) {
                throw new EnhancedAuthenticationException(sprintf(
                    'The broker exceeded the maximum of %d enhanced authentication rounds during the connection handshake.',
                    ConnectionHandshake::MAX_AUTH_ROUNDS
                ));
            }

            $handshake->accept($packet);

            if ($packet instanceof AuthPacket) {
                if ($options->requestProblemInformation === false
                    && ($packet->reasonString !== null || $packet->userProperties !== [])
                ) {
                    throw new ProtocolViolationException(
                        'The broker sent Reason String or User Properties on AUTH although Request Problem Information was zero.'
                    );
                }

                $this->respondToAuthenticationChallenge(
                    runtime: $runtime,
                    options: $options,
                    serverData: $packet->authenticationData,
                    reasonString: $packet->reasonString,
                    userProperties: $packet->userProperties,
                    reauthentication: false,
                    round: $handshake->getAuthPacketCount()
                );
            }
        }

        $connAck = $handshake->getConnAck();

        if ($connAck === null) {
            throw new ConnectingToBrokerFailedException(
                code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED,
                error: 'The MQTT 5 connection handshake ended without a CONNACK packet.'
            );
        }

        if ($connAck->reasonCode->isError()) {
            if ($connAck->properties->serverReference !== null) {
                $runtime->getLogger()->warning(
                    message: 'The broker rejected the connection and supplied server reference [{serverReference}]. '
                        . 'Automatic redirection is not supported.',
                    context: ['serverReference' => $connAck->properties->serverReference]
                );
            }

            $this->throwConnAckFailure($connAck);
        }

        return $connAck;
    }

    /**
     * Reads and decodes the next complete packet during the handshake.
     *
     * @throws ConnectingToBrokerFailedException
     */
    private function readNextPacket(
        ClientRuntime $runtime,
        ConnectionSettings $settings,
        float $startedAt,
        int $maximumPacketSize,
    ): Packet
    {
        while (true) {
            $packet        = null;
            $requiredBytes = -1;

            $decoded = $this->codec->tryDecode(
                $runtime->getReceiveBuffer()->raw(),
                $packet,
                $requiredBytes,
                $runtime->getReceiveBuffer()->offset()
            );

            $this->assertInboundPacketSizeWithinLimit($requiredBytes, $maximumPacketSize);

            if ($decoded) {
                $runtime->getReceiveBuffer()->consume($requiredBytes);

                /** @var Packet $packet */
                return $packet;
            }

            if ($runtime->now() - $startedAt > $settings->getConnectTimeout()) {
                throw new ConnectingToBrokerFailedException(
                    code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_BROKER_UNAVAILABLE,
                    error: 'The broker did not acknowledge the connection attempt within the configured connection timeout period.'
                );
            }

            $bytesToRead = $requiredBytes > 0
                ? max(1, $requiredBytes - $runtime->getReceiveBuffer()->length())
                : 1;

            $remainingConnectTimeout = $settings->getConnectTimeout() - ($runtime->now() - $startedAt);

            if ($remainingConnectTimeout <= 0) {
                throw new ConnectingToBrokerFailedException(
                    code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_BROKER_UNAVAILABLE,
                    error: 'The broker did not acknowledge the connection attempt within the configured connection timeout period.'
                );
            }

            $chunk = $runtime->readFromSocket(limit: $bytesToRead, withoutBlocking: false, timeout: $remainingConnectTimeout);

            if ($chunk !== '') {
                $runtime->getReceiveBuffer()->append($chunk);
            }
        }
    }

    /**
     * Builds the immutable negotiated connection information from a successful CONNACK.
     */
    private function buildConnectionInfo(ConnAckPacket $connAck): ConnectionInfo
    {
        $properties = $connAck->properties;

        return new ConnectionInfo(
            sessionPresent: $connAck->sessionPresent,
            reasonCode: $connAck->reasonCode,
            assignedClientIdentifier: $properties->assignedClientIdentifier,
            serverKeepAlive: $properties->serverKeepAlive,
            receiveMaximum: $properties->receiveMaximum ?? 65535,
            maximumPacketSize: $properties->maximumPacketSize ?? 268_435_455,
            maximumQos: $properties->maximumQos ?? QualityOfService::EXACTLY_ONCE,
            retainAvailable: $properties->retainAvailable ?? true,
            topicAliasMaximum: $properties->topicAliasMaximum ?? 0,
            wildcardSubscriptionAvailable: $properties->wildcardSubscriptionAvailable ?? true,
            subscriptionIdentifiersAvailable: $properties->subscriptionIdentifiersAvailable ?? true,
            sharedSubscriptionAvailable: $properties->sharedSubscriptionAvailable ?? true,
            sessionExpiryInterval: $properties->sessionExpiryInterval,
            responseInformation: $properties->responseInformation,
            serverReference: $properties->serverReference,
            authenticationMethod: $properties->authenticationMethod,
            authenticationData: $properties->authenticationData,
            reasonString: $properties->reasonString,
            userProperties: $properties->userProperties
        );
    }

    /**
     * Translates a failed CONNACK packet into a connection failure exception.
     *
     * @throws ConnectingToBrokerFailedException
     */
    private function throwConnAckFailure(ConnAckPacket $connAck): void
    {
        $reasonCode = $connAck->reasonCode;
        $reasonText = $connAck->properties->reasonString;

        $message = $reasonText !== null && $reasonText !== ''
            ? sprintf('The broker rejected the connection with reason code [%s]: %s', $reasonCode->name, $reasonText)
            : sprintf('The broker rejected the connection with reason code [%s].', $reasonCode->name);

        throw new ConnectingToBrokerFailedException(
            code: $this->mapReasonCodeToConnectionError($reasonCode),
            error: $message,
            connectionErrorCode: sprintf('0x%02X', $reasonCode->value),
            connectionErrorMessage: $reasonText ?? $message
        );
    }

    /**
     * Translates a server-initiated DISCONNECT before CONNACK into a connection failure exception.
     *
     * @throws ConnectingToBrokerFailedException
     */
    private function throwDisconnectFailure(DisconnectPacket $disconnect): void
    {
        $reasonCode = $disconnect->reasonCode;
        $reasonText = $disconnect->reasonString;

        $message = $reasonText !== null && $reasonText !== ''
            ? sprintf('The broker closed the connection during the handshake with reason code [%s]: %s', $reasonCode->name, $reasonText)
            : sprintf('The broker closed the connection during the handshake with reason code [%s].', $reasonCode->name);

        throw new ConnectingToBrokerFailedException(
            code: $this->mapReasonCodeToConnectionError($reasonCode),
            error: $message,
            connectionErrorCode: sprintf('0x%02X', $reasonCode->value),
            connectionErrorMessage: $reasonText ?? $message
        );
    }

    /**
     * Sends a client AUTH continuation packet in response to a broker authentication challenge.
     *
     * @param UserProperty[] $userProperties
     *
     * @throws DataTransferException
     * @throws EnhancedAuthenticationException
     */
    private function respondToAuthenticationChallenge(
        ClientRuntime $runtime,
        Mqtt5ConnectionOptions $options,
        ?string $serverData,
        ?string $reasonString,
        array $userProperties,
        bool $reauthentication,
        int $round,
    ): void
    {
        if ($options->authenticationMethod === null) {
            throw new ProtocolViolationException('Received an AUTH packet although enhanced authentication was not requested');
        }

        $data = $this->invokeAuthenticationHandler(
            method: $options->authenticationMethod,
            serverData: $serverData,
            reasonCode: ReasonCode::CONTINUE_AUTHENTICATION,
            reauthentication: $reauthentication,
            round: $round,
            reasonString: $reasonString,
            userProperties: $userProperties
        );

        $response = new AuthPacket(
            reasonCode: ReasonCode::CONTINUE_AUTHENTICATION,
            authenticationMethod: $options->authenticationMethod,
            authenticationData: $data
        );

        // The broker's maximum inbound packet size is not known until CONNACK, so encode
        // with the stateless codec here and send the AUTH response directly.
        $runtime->writeToSocket($this->codec->encode($response));
    }

    /**
     * Invokes the configured enhanced authentication handler without logging authentication data.
     *
     * @param UserProperty[] $userProperties
     *
     * @throws EnhancedAuthenticationException
     */
    private function invokeAuthenticationHandler(
        string $method,
        ?string $serverData,
        ReasonCode $reasonCode,
        bool $reauthentication,
        int $round,
        ?string $reasonString,
        array $userProperties,
    ): ?string
    {
        if ($this->authenticationHandler === null) {
            throw new EnhancedAuthenticationException(sprintf(
                'The broker requested enhanced authentication using method [%s], but no authentication handler is configured.',
                $method
            ));
        }

        $challenge = new AuthenticationChallenge(
            authenticationMethod: $method,
            authenticationData: $serverData,
            reasonCode: $reasonCode,
            reauthentication: $reauthentication,
            round: $round,
            reasonString: $reasonString,
            userProperties: $userProperties
        );

        try {
            $data = ($this->authenticationHandler)($challenge);
        } catch (\Throwable $e) {
            // Deliberately do not include server or client authentication data in the message.
            throw new EnhancedAuthenticationException(
                message: sprintf('The enhanced authentication handler failed for method [%s].', $method),
                previous: $e
            );
        }

        if ($data !== null && !is_string($data)) {
            throw new EnhancedAuthenticationException(sprintf(
                'The enhanced authentication handler for method [%s] must return a string or null.',
                $method
            ));
        }

        return $data;
    }

    /**
     * Validates a broker DISCONNECT packet and converts it into a public value object.
     *
     * @throws ProtocolViolationException
     */
    private function buildServerDisconnect(DisconnectPacket $packet): ServerDisconnect
    {
        if (!$packet->reasonCode->isValidForServerDisconnect()) {
            throw new ProtocolViolationException(sprintf(
                'The DISCONNECT reason code [%s] is not valid in a packet sent by the server',
                $packet->reasonCode->name
            ));
        }

        if ($packet->sessionExpiryInterval !== null) {
            throw new ProtocolViolationException(
                'The broker must not send a Session Expiry Interval in a DISCONNECT packet'
            );
        }

        return new ServerDisconnect(
            reasonCode: $packet->reasonCode,
            sessionExpiryInterval: $packet->sessionExpiryInterval,
            reasonString: $packet->reasonString,
            userProperties: $packet->userProperties,
            serverReference: $packet->serverReference
        );
    }

    /**
     * Logs a broker DISCONNECT without any credentials or authentication data.
     */
    private function logServerDisconnect(ClientRuntime $runtime, ServerDisconnect $disconnect, string $when): void
    {
        $logger  = $runtime->getLogger();
        $message = sprintf(
            'The broker sent a DISCONNECT packet %s with reason code [%s].',
            $when,
            $disconnect->reasonCode->name
        );

        if ($disconnect->serverReference === null) {
            $logger->notice($message);

            return;
        }

        if ($disconnect->isRedirection()) {
            $logger->warning(
                message: $message . ' Automatic redirection to server reference [{serverReference}] is not supported; '
                    . 'reconnect manually to the desired broker.',
                context: ['serverReference' => $disconnect->serverReference]
            );

            return;
        }

        $logger->notice(
            message: $message . ' A server reference [{serverReference}] was supplied but is not followed automatically.',
            context: ['serverReference' => $disconnect->serverReference]
        );
    }

    /**
     * Handles a DISCONNECT packet received from the broker on an established connection.
     *
     * The connection is closed locally and the server disconnect is exposed. Redirects are
     * never followed automatically.
     *
     * @throws ProtocolViolationException
     */
    private function handleServerDisconnect(Mqtt5Session $session, ClientRuntime $runtime, DisconnectPacket $packet): void
    {
        $serverDisconnect = $this->buildServerDisconnect($packet);

        $this->lastServerDisconnect = $serverDisconnect;

        $this->logServerDisconnect(runtime: $runtime, disconnect: $serverDisconnect, when: 'after the connection was established');

        $interval = $packet->sessionExpiryInterval
            ?? $this->negotiatedSessionExpiryInterval
            ?? $this->connectOptions?->sessionExpiryInterval
            ?? 0;

        $this->persistSessionExpiryAfterDisconnect($runtime, $interval);

        $session->markDisconnected();
        $runtime->closeTransport();

        $client = $runtime->getClient();

        if ($client !== null) {
            $runtime->getHooks()->runServerDisconnectEventHandlers($client, $serverDisconnect);
        }
    }

    /**
     * Discards all driver-owned and repository-owned state tied to a broker session that was not resumed.
     *
     * Local subscriptions are retained so the client can explicitly re-subscribe them after
     * the new session has been established.
     */
    private function discardSessionScopedState(Repository $repository): void
    {
        $message = 'The session was not resumed by the broker. The pending operation was discarded.';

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

        // Durable state is discarded atomically before runtime handles are settled.
        $repository->discardSessionState(true, array_keys($pendingUnsubscribeFilters));

        $this->settlePendingHandles($message);

        $this->pendingPublishQueue         = new \SplQueue();
        $this->expiringPublishIds          = [];
        $this->pendingSubscribeOperations  = [];
        $this->pendingSubscriptionBindings = [];
        $this->pendingUnsubscribes         = [];
        $this->verifiedSubscriptionFilters = [];

        $this->knownSubscriptionIdentifiers = [];

        foreach ($repository->getSubscriptions() as $subscription) {
            if ($subscription->subscriptionIdentifier !== null) {
                $this->knownSubscriptionIdentifiers[$subscription->subscriptionIdentifier] = true;
            }
        }
    }

    /**
     * Settles all runtime acknowledgement handles and clears driver operation bookkeeping.
     *
     * @param string $message
     */
    private function settlePendingHandles(string $message): void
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

    /**
     * Restores local subscriptions when a reconnect reports that no broker session is present.
     *
     * @throws DataTransferException
     */
    private function restoreSubscriptionsAfterSessionLoss(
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
            $session = $this->getSession($session);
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

            $encoded = $this->encodeOutboundPacket($session, $packet);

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
    private function subscriptionFromRecord(SubscriptionRecord $record): Subscription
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
    private function groupSubscriptionRecordsForPackets(array $records): array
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
     * Maps an MQTT 5 reason code to the matching legacy connection failure code.
     */
    private function mapReasonCodeToConnectionError(ReasonCode $reasonCode): int
    {
        return match ($reasonCode) {
            ReasonCode::BAD_USER_NAME_OR_PASSWORD => ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_INVALID_CREDENTIALS,
            ReasonCode::NOT_AUTHORIZED,
            ReasonCode::BANNED => ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_UNAUTHORIZED,
            ReasonCode::CLIENT_IDENTIFIER_NOT_VALID => ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_IDENTIFIER_REJECTED,
            ReasonCode::UNSUPPORTED_PROTOCOL_VERSION => ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_PROTOCOL_VERSION,
            ReasonCode::SERVER_UNAVAILABLE,
            ReasonCode::SERVER_BUSY,
            ReasonCode::SERVER_SHUTTING_DOWN,
            ReasonCode::USE_ANOTHER_SERVER,
            ReasonCode::SERVER_MOVED,
            ReasonCode::CONNECTION_RATE_EXCEEDED => ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_BROKER_UNAVAILABLE,
            default => ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED,
        };
    }

    /**
     * Returns the repository bound during the last connection attempt.
     *
     * @throws \LogicException
     */
    private function getRepository(): Repository
    {
        if ($this->repository === null) {
            throw new \LogicException('The MQTT 5 protocol driver is not connected to a repository.');
        }

        return $this->repository;
    }

    /**
     * Maps the public publish options to typed MQTT 5 publish properties.
     */
    private function buildPublishProperties(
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
    private function assertOutboundTopicAliasAllowed(Mqtt5Session $session, ?int $topicAlias): void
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
    private function registerOutboundTopicAlias(Mqtt5Session $session, PublishPacket $packet): void
    {
        if ($packet->properties->topicAlias !== null && $packet->topic !== '') {
            $session->registerOutboundTopicAlias($packet->properties->topicAlias, $packet->topic);
        }
    }

    /**
     * Encodes an outbound packet and enforces the negotiated maximum packet size including fixed header.
     *
     * @throws ProtocolViolationException
     */
    private function encodeOutboundPacket(Mqtt5Session $session, Packet $packet): string
    {
        $encoded = $this->codec->encode($packet);
        $maximum = $session->getConnectionInfo()?->maximumPacketSize;

        if ($maximum !== null && strlen($encoded) > $maximum) {
            throw new ProtocolViolationException(sprintf(
                'The outbound %s packet size [%d] exceeds the maximum packet size [%d] negotiated by the broker',
                $packet->getType()->value,
                strlen($encoded),
                $maximum
            ));
        }

        return $encoded;
    }

    /**
     * Enforces the client's maximum inbound packet size as soon as the remaining length is known.
     *
     * @throws ProtocolViolationException
     */
    private function assertInboundPacketSizeWithinLimit(
        int $requiredBytes,
        int $maximumPacketSize,
        ?Mqtt5Session $session = null,
        ?ClientRuntime $runtime = null,
    ): void
    {
        if ($requiredBytes > 0 && $requiredBytes > $maximumPacketSize) {
            $message = sprintf(
                'The incoming packet size [%d] exceeds the maximum packet size [%d]',
                $requiredBytes,
                $maximumPacketSize
            );

            if ($session !== null && $runtime !== null) {
                $this->failWithDisconnect($session, $runtime, ReasonCode::PACKET_TOO_LARGE, $message);
            }

            throw new ProtocolViolationException($message);
        }
    }

    /**
     * Returns the maximum inbound packet size configured for the active connection.
     */
    private function maximumInboundPacketSize(ClientRuntime $runtime): int
    {
        return $runtime->getSettings()->getMqtt5Options()?->maximumPacketSize ?? 268_435_455;
    }

    /**
     * Validates the packet currently at the start of the receive buffer without buffering its body.
     *
     * @throws ProtocolViolationException
     */
    private function assertBufferedInboundPacketSize(ClientRuntime $runtime, int $maximumPacketSize, ?Mqtt5Session $session = null): void
    {
        $packet        = null;
        $requiredBytes = -1;

        $this->codec->tryDecode(
            $runtime->getReceiveBuffer()->raw(),
            $packet,
            $requiredBytes,
            $runtime->getReceiveBuffer()->offset()
        );

        $this->assertInboundPacketSizeWithinLimit($requiredBytes, $maximumPacketSize, $session, $runtime);
    }

    /**
     * Writes a PUBLISH packet, rebuilding or replaying pending state on reconnect.
     *
     * @throws DataTransferException
     */
    private function writePublishPacket(ClientRuntime $runtime, string $encoded, PublishPacket $packet): void
    {
        try {
            $runtime->writeToSocket($encoded);
        } catch (DataTransferException $e) {
            if (!$runtime->getSettings()->shouldReconnectAutomatically()) {
                throw $e;
            }

            try {
                $runtime->reconnect();
            } catch (ConnectingToBrokerFailedException) {
                throw $e;
            }

            if ($packet->qualityOfService === QualityOfService::AT_MOST_ONCE) {
                // QoS 0 has no retry semantics. Reconnect may restore the client, but the
                // ambiguous QoS 0 PUBLISH is not sent again.
                return;
            }

            // QoS 1/2 messages were replayed from logical pending state while connecting.
            return;
        }
    }

    /**
     * Determines whether the session can start another outgoing QoS 1/2 publish.
     */
    private function hasPublishCredit(Mqtt5Session $session): bool
    {
        $maximum = $session->getConnectionInfo()?->receiveMaximum ?? 65535;

        return $session->countInFlightPublishes() < $maximum;
    }

    /**
     * Checks PUBLISH packets against the new connection before replay starts.
     *
     * @throws ConnectingToBrokerFailedException
     */
    private function checkPendingPublishCapabilities(ConnectionInfo $info, Repository $repository): void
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
    private function replayPendingOutgoingMessages(Mqtt5Session $session, ClientRuntime $runtime, Repository $repository): void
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
                $this->ensurePendingSubscribeOperationFromRecord($pending, $runtime);
                $encoded = $this->encodeOutboundPacket($session, $this->buildSubscribePacketFromRecord($pending));
            } elseif ($pending instanceof PendingUnsubscribe) {
                $this->ensurePendingUnsubscribeFromRecord($pending);
                $encoded = $this->encodeOutboundPacket(session: $session, packet: new UnsubscribePacket(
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
    private function replayPendingPublishRecord(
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
            $encoded = $this->encodeOutboundPacket($session, new PubRelPacket($packetId));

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

        $encoded = $this->codec->encode($packet);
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
     * Rebuilds driver-owned pending state for a subscribe request restored from the repository.
     */
    private function ensurePendingSubscribeOperationFromRecord(PendingSubscribe $pending, ClientRuntime $runtime): void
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
    private function ensurePendingUnsubscribeFromRecord(PendingUnsubscribe $pending): void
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
    private function buildSubscribePacketFromRecord(PendingSubscribe $pending): SubscribePacket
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
     * Starts queued or pending QoS 1/2 publishes while the server receive maximum allows it.
     *
     * @throws DataTransferException
     */
    private function flushPendingOutgoingMessages(Mqtt5Session $session, ClientRuntime $runtime, bool $allowReconnect = true): void
    {
        $repository = $this->getRepository();

        while (!$this->pendingPublishQueue->isEmpty()) {
            $session  = $this->getSession($session);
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
                $encoded = $this->encodeOutboundPacket($session, new PubRelPacket($packetId));

                $session->markPubRelInFlight($packetId);
                $repository->recordOutgoingTransmission($packetId, $now);

                if (!$this->writeFlushedPacket($runtime, $encoded, $allowReconnect)) {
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

            $encoded = $this->codec->encode($packet);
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

            if (!$this->writeFlushedPacket($runtime, $encoded, $allowReconnect)) {
                return;
            }

            $this->pendingPublishQueue->dequeue();
            unset($this->expiringPublishIds[$packetId]);
        }
    }

    /**
     * Rebuilds the ordered pending-publish queue from repository state, e.g. after reconnect.
     */
    private function rebuildPendingPublishQueue(Repository $repository): void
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
     * Writes a queued packet, reconnecting if configured. Returns false when a reconnect took over.
     *
     * @throws DataTransferException
     */
    private function writeFlushedPacket(ClientRuntime $runtime, string $encoded, bool $allowReconnect = true): bool
    {
        try {
            $runtime->writeToSocket($encoded);

            return true;
        } catch (DataTransferException $e) {
            if (!$allowReconnect || !$runtime->getSettings()->shouldReconnectAutomatically()) {
                throw $e;
            }

            try {
                $runtime->reconnect();
            } catch (ConnectingToBrokerFailedException) {
                throw $e;
            }

            return false;
        }
    }

    /**
     * Discards queued outgoing messages whose absolute message-expiry deadline has passed.
     */
    private function expireQueuedPublishes(Mqtt5Session $session, ClientRuntime $runtime): void
    {
        if ($this->expiringPublishIds === []) {
            return;
        }

        $nowMicros  = UtcTime::fromDateTimeImmutable($runtime->currentDateTimeImmutable())->toMicroseconds();
        $repository = $this->getRepository();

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
    private function isPendingPublishExpired(PendingPublish $message, int $nowMicros): bool
    {
        if ($message->expiresAt === null) {
            return false;
        }

        return UtcTime::fromDateTimeImmutable($message->expiresAt)->toMicroseconds() <= $nowMicros;
    }

    /**
     * Returns the remaining message-expiry interval in whole seconds, if the message expires.
     */
    private function effectiveExpiryInterval(PendingPublish $message, int $nowMicros): ?int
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
    private function shouldOmitTopicAliasOnReplay(Mqtt5Session $session, ?PublishOptions $options): bool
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
    private function discardExpiredPublish(Mqtt5Session $session, int $packetId): void
    {
        $this->getRepository()->removePendingOutgoing($packetId, OutgoingKind::PUBLISH);
        $session->releasePublishCredit($packetId);

        $this->settlePublishHandle(packetId: $packetId, result: new AcknowledgementResult(
            reasonCode: ReasonCode::UNSPECIFIED_ERROR,
            reasonString: 'The message expired before it could be sent.',
            userProperties: [],
            packetId: $packetId
        ));
    }

    /**
     * Writes a PUBREL packet. On reconnect the pending QoS 2 message state causes PUBREL replay.
     *
     * @throws DataTransferException
     */
    private function writePubRelPacket(ClientRuntime $runtime, int $packetId): void
    {
        $encoded = $this->encodeOutboundPacket($this->getSessionFromDriver(), new PubRelPacket($packetId));

        try {
            $runtime->writeToSocket($encoded);
        } catch (DataTransferException $e) {
            if (!$runtime->getSettings()->shouldReconnectAutomatically()) {
                throw $e;
            }

            try {
                $runtime->reconnect();
            } catch (ConnectingToBrokerFailedException) {
                throw $e;
            }
        }
    }

    /**
     * Returns the active session tracked by the driver.
     *
     * @throws \LogicException
     */
    private function getSessionFromDriver(): Mqtt5Session
    {
        if ($this->session === null) {
            throw new \LogicException('The MQTT 5 protocol driver does not have an active session.');
        }

        return $this->session;
    }

    /**
     * Handles an incoming PUBACK for an outgoing QoS 1 PUBLISH.
     */
    private function handlePubAck(Mqtt5Session $session, ClientRuntime $runtime, PubAckPacket $packet): void
    {
        $repository = $this->getRepository();
        $removed    = $repository->removePendingOutgoing($packet->packetId, OutgoingKind::PUBLISH, OutgoingState::AWAITING_ACK);

        if (!$removed instanceof PendingPublish || $removed->qualityOfService !== QualityOfService::AT_LEAST_ONCE) {
            return;
        }

        $session->releasePublishCredit($packet->packetId);
        $this->settlePublishHandle($packet->packetId, $this->buildAcknowledgementResult($packet));
        $this->flushPendingOutgoingMessages($this->getSession($session), $runtime);
    }

    /**
     * Handles an incoming PUBREC for an outgoing QoS 2 PUBLISH.
     *
     * @throws DataTransferException
     */
    private function handlePubRec(Mqtt5Session $session, ClientRuntime $runtime, PubRecPacket $packet): void
    {
        $repository = $this->getRepository();
        $pending    = $repository->getPendingOutgoing($packet->packetId);

        if (!$pending instanceof PendingPublish || $pending->qualityOfService !== QualityOfService::EXACTLY_ONCE) {
            return;
        }

        if ($packet->reasonCode->isError()) {
            $removed = $repository->removePendingOutgoing($packet->packetId, OutgoingKind::PUBLISH, OutgoingState::AWAITING_PUBREC)
                ?? $repository->removePendingOutgoing($packet->packetId, OutgoingKind::PUBLISH, OutgoingState::AWAITING_PUBCOMP);

            if ($removed !== null) {
                $session->releasePublishCredit($packet->packetId);
                $this->settlePublishHandle($packet->packetId, $this->buildAcknowledgementResult($packet));
                $this->flushPendingOutgoingMessages($this->getSession($session), $runtime);
            }

            return;
        }

        $now = $runtime->currentDateTimeImmutable();

        if ($repository->markOutgoingPublishReceived($packet->packetId, $now) === null) {
            return;
        }

        // Commit the transmission attempt before writing PUBREL so a crash replays the PUBREL.
        $repository->recordOutgoingTransmission($packet->packetId, $now);

        $this->writePubRelPacket($runtime, $packet->packetId);
    }

    /**
     * Handles an incoming PUBCOMP for an outgoing QoS 2 PUBLISH.
     */
    private function handlePubComp(Mqtt5Session $session, ClientRuntime $runtime, PubCompPacket $packet): void
    {
        $repository = $this->getRepository();
        $pending    = $repository->getPendingOutgoing($packet->packetId);

        if (!$pending instanceof PendingPublish || $pending->qualityOfService !== QualityOfService::EXACTLY_ONCE) {
            throw new ProtocolViolationException(sprintf(
                'Received PUBCOMP for packet identifier [%d] without a matching pending QoS 2 PUBLISH.',
                $packet->packetId
            ));
        }

        if ($pending->state !== OutgoingState::AWAITING_PUBCOMP) {
            throw new ProtocolViolationException(sprintf(
                'Received PUBCOMP for packet identifier [%d] before PUBREC completed the PUBLISH step.',
                $packet->packetId
            ));
        }

        $removed = $repository->removePendingOutgoing($packet->packetId, OutgoingKind::PUBLISH, OutgoingState::AWAITING_PUBCOMP);

        if ($removed === null) {
            throw new ProtocolViolationException(sprintf(
                'Received PUBCOMP for packet identifier [%d] without a matching pending QoS 2 PUBLISH.',
                $packet->packetId
            ));
        }

        $session->releasePublishCredit($packet->packetId);
        $this->settlePublishHandle($packet->packetId, $this->buildAcknowledgementResult($packet));
        $this->flushPendingOutgoingMessages($this->getSession($session), $runtime);
    }

    /**
     * Resolves the effective topic name of an incoming PUBLISH using connection-scoped topic aliases.
     *
     * @throws ProtocolViolationException
     */
    private function resolveIncomingTopic(Mqtt5Session $session, PublishPacket $packet): string
    {
        $topicAlias = $packet->properties->topicAlias;

        if ($topicAlias === null) {
            return $packet->topic;
        }

        if ($topicAlias < 1) {
            throw new ProtocolViolationException('The topic alias must not be zero');
        }

        $maximum = $session->getInboundTopicAliasMaximum();

        if ($topicAlias > $maximum) {
            throw new ProtocolViolationException(sprintf(
                'The topic alias [%d] exceeds the maximum topic alias [%d] accepted by the client',
                $topicAlias,
                $maximum
            ));
        }

        if ($packet->topic !== '') {
            $session->registerInboundTopicAlias($topicAlias, $packet->topic);

            return $packet->topic;
        }

        $resolved = $session->resolveInboundTopicAlias($topicAlias);

        if ($resolved === null) {
            throw new ProtocolViolationException(sprintf(
                'The topic alias [%d] is not established on this connection',
                $topicAlias
            ));
        }

        return $resolved;
    }

    /**
     * Handles an incoming PUBLISH packet including its QoS acknowledgement flow.
     *
     * @throws DataTransferException
     * @throws ProtocolViolationException
     */
    private function handleIncomingPublish(Mqtt5Session $session, ClientRuntime $runtime, PublishPacket $packet): void
    {
        $topic = $this->resolveIncomingTopic($session, $packet);

        if ($packet->qualityOfService > QualityOfService::AT_MOST_ONCE) {
            $repository = $this->getRepository();
            $existing   = $repository->getPendingIncoming((int) $packet->packetId);

            if (!$existing instanceof PendingIncomingPublish
                && $repository->countPendingIncoming() >= $session->getInboundReceiveMaximum()
            ) {
                $this->failWithDisconnect(
                    session: $session,
                    runtime: $runtime,
                    reasonCode: ReasonCode::RECEIVE_MAXIMUM_EXCEEDED,
                    message: 'The broker sent more unacknowledged QoS 1/2 PUBLISH packets than the client Receive Maximum allows.'
                );
            }
        }

        $message = new ReceivedMessage(
            topic: $topic,
            payload: $packet->payload,
            qualityOfService: $packet->qualityOfService,
            duplicate: $packet->duplicate,
            retain: $packet->retain,
            packetId: $packet->packetId,
            properties: $packet->properties
        );

        if ($packet->qualityOfService === QualityOfService::EXACTLY_ONCE) {
            // Validate subscription identifiers before storing state or sending PUBREC, so a
            // malformed QoS 2 delivery is never acknowledged as accepted. Snapshot the resolved
            // subscriptions so later local unsubscribe/resubscribe activity cannot invalidate
            // the already accepted QoS 2 exchange.
            $matchingSubscriptions = $this->matchingSubscriptionsForMessage($message, $session, $runtime);

            $expiresAt = null;
            $expiry    = $packet->properties->messageExpiryInterval;
            $now       = $runtime->currentDateTimeImmutable();

            if ($expiry !== null) {
                $expiresAt = UtcTime::fromDateTimeImmutable($now)->plusSeconds($expiry)->toDateTimeImmutable();
            }

            $this->getRepository()->insertPendingIncoming(new PendingIncomingPublish(
                messageId: (int) $packet->packetId,
                message: $message,
                expiresAt: $expiresAt,
                matchingSubscriptions: $matchingSubscriptions,
                receivedAt: $now
            ));

            $encoded = $this->encodeOutboundPacket($session, new PubRecPacket((int) $packet->packetId, ReasonCode::SUCCESS));
            $runtime->writeToSocket($encoded);

            return;
        }

        $this->deliverIncomingMessage($runtime, $message, null, $session);

        if ($packet->qualityOfService === QualityOfService::AT_LEAST_ONCE) {
            $encoded = $this->encodeOutboundPacket($session, new PubAckPacket((int) $packet->packetId, ReasonCode::SUCCESS));
            $runtime->writeToSocket($encoded);
        }
    }

    /**
     * Handles an incoming PUBREL packet and completes the inbound QoS 2 flow.
     *
     * @throws DataTransferException
     */
    private function handlePubRel(Mqtt5Session $session, ClientRuntime $runtime, PubRelPacket $packet): void
    {
        $repository = $this->getRepository();
        $pending    = $repository->getPendingIncoming($packet->packetId);
        $reasonCode = ReasonCode::PACKET_IDENTIFIER_NOT_FOUND;

        if ($pending instanceof PendingIncomingPublish) {
            if (!$pending->isExpiredAt($runtime->currentDateTimeImmutable())) {
                $this->deliverIncomingMessage($runtime, $pending->message, $pending->matchingSubscriptions);
            }

            $repository->removePendingIncoming($packet->packetId);
            $reasonCode = ReasonCode::SUCCESS;
        }

        $encoded = $this->encodeOutboundPacket($session, new PubCompPacket($packet->packetId, $reasonCode));
        $runtime->writeToSocket($encoded);
    }

    /**
     * Handles an incoming SUBACK for a pending SUBSCRIBE request.
     *
     * @throws ProtocolViolationException
     */
    private function handleSubAck(SubAckPacket $packet, ClientRuntime $runtime): void
    {
        $operation = $this->pendingSubscribeOperations[$packet->packetId] ?? null;

        if ($operation === null) {
            return;
        }

        $indices    = $operation->packetIndices[$packet->packetId] ?? [];
        $repository = $this->getRepository();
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
    private function resolveSubAckAcceptedSubscriptions(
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
    private function applySubAckFilterResults(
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
    private function discardPendingSubscriptionsForOperation(PendingSubscribeOperation $operation, int $packetId, array $records): void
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
    private function hasNewerPendingSubscribeForFilter(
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
    private function handleUnsubAck(UnsubAckPacket $packet): void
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

        $repository         = $this->getRepository();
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
    private function aggregateFilterReasonCode(array $reasonCodes): ReasonCode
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
    private function matchingSubscriptionsForMessage(
        ReceivedMessage $message,
        ?Mqtt5Session $session = null,
        ?ClientRuntime $runtime = null,
    ): array
    {
        $matching = [];

        foreach ($this->getRepository()->getSubscriptions() as $subscription) {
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
                        $this->failWithDisconnect($session, $runtime, ReasonCode::PROTOCOL_ERROR, $messageText);
                    }

                    throw new ProtocolViolationException($messageText);
                }
            }
        }

        return array_values($matching);
    }

    /**
     * Delivers a received message to matching subscriptions and message received hooks.
     *
     * @param SubscriptionRecord[]|null $matching
     */
    private function deliverIncomingMessage(
        ClientRuntime $runtime,
        ReceivedMessage $message,
        ?array $matching = null,
        ?Mqtt5Session $session = null,
    ): void
    {
        $seenFilters = [];
        $registry    = $runtime->getSubscriptionRegistry();
        $matching  ??= $this->matchingSubscriptionsForMessage($message, $session, $runtime);

        foreach ($matching as $subscriber) {
            $filter = $subscriber->topicFilter;

            if (isset($seenFilters[$filter])) {
                continue;
            }

            $seenFilters[$filter] = true;

            $callback = $registry->getCallback($filter);

            if ($callback === null) {
                continue;
            }

            $context = $this->buildMessageContext($message, $subscriber);

            try {
                call_user_func(
                    $callback,
                    $message->topic,
                    $message->payload,
                    $message->retain,
                    $subscriber->getMatchedWildcards($message->topic),
                    $context
                );
            } catch (\Throwable) {
                // Subscriber exceptions must not prevent acknowledgement of an incoming publish.
            }
        }

        if (($client = $runtime->getClient()) !== null) {
            $hookContext = new MessageContext(
                message: $message,
                subscriptionIdentifiers: $message->properties->subscriptionIdentifiers,
                matchedWildcards: [],
                topicFilter: null,
                deliveredRetained: $message->retain
            );

            $runtime->getHooks()->runMessageReceivedEventHandlers(
                client: $client,
                topic: $message->topic,
                message: $message->payload,
                qualityOfService: $message->qualityOfService,
                retained: $message->retain,
                context: $hookContext
            );
        }
    }

    /**
     * Builds the typed delivery context for one matching subscription.
     *
     * Subscription identifiers are attributed to a delivery only when the subscription has
     * an identifier and the PUBLISH either carries that identifier or carries none. This
     * prevents identifiers belonging to overlapping subscriptions from being misattributed.
     */
    private function buildMessageContext(ReceivedMessage $message, SubscriptionRecord $subscription): MessageContext
    {
        $subscriptionIdentifier = $subscription->subscriptionIdentifier;
        $wireIdentifiers        = $message->properties->subscriptionIdentifiers;
        $identifiers            = [];

        if ($subscriptionIdentifier !== null
            && ($wireIdentifiers === [] || in_array($subscriptionIdentifier, $wireIdentifiers, true))
        ) {
            $identifiers = [$subscriptionIdentifier];
        }

        $retainAsPublished = $subscription->retainAsPublished;

        return new MessageContext(
            message: $message,
            subscriptionIdentifiers: $identifiers,
            matchedWildcards: $subscription->getMatchedWildcards($message->topic),
            topicFilter: $subscription->topicFilter,
            deliveredRetained: $message->retain && !$retainAsPublished,
            retainAsPublished: $retainAsPublished,
            retainHandling: $subscription->retainHandling,
            subscriptionIdentifier: $subscriptionIdentifier
        );
    }

    /**
     * Builds the public acknowledgement result from an acknowledgement packet.
     */
    private function buildAcknowledgementResult(AcknowledgementPacket $packet): AcknowledgementResult
    {
        return new AcknowledgementResult(
            reasonCode: $packet->reasonCode,
            reasonString: $packet->reasonString,
            userProperties: $packet->userProperties,
            packetId: $packet->packetId
        );
    }

    /**
     * Settles and forgets the acknowledgement handle belonging to the given packet identifier.
     */
    private function settlePublishHandle(int $packetId, AcknowledgementResult $result): void
    {
        unset($this->expiringPublishIds[$packetId]);

        $handle = $this->pendingPublishHandles[$packetId] ?? null;
        unset($this->pendingPublishHandles[$packetId]);

        if ($handle !== null && !$handle->isSettled()) {
            $handle->settle($result);
        }
    }

    /**
     * Processes all complete packets in the runtime receive buffer.
     *
     * @throws DataTransferException
     * @throws ProtocolViolationException
     */
    private function processBuffer(Mqtt5Session $session, ClientRuntime $runtime): void
    {
        $maximumInboundPacketSize = $this->maximumInboundPacketSize($runtime);

        while (true) {
            $packet        = null;
            $requiredBytes = -1;
            $buffer        = $runtime->getReceiveBuffer()->raw();
            $offset        = $runtime->getReceiveBuffer()->offset();

            $decoded = $this->codec->tryDecode($buffer, $packet, $requiredBytes, $offset);

            $this->assertInboundPacketSizeWithinLimit($requiredBytes, $maximumInboundPacketSize, $session, $runtime);

            if (!$decoded) {
                return;
            }

            $runtime->getReceiveBuffer()->consume($requiredBytes);

            /** @var Packet $packet */
            $session = $this->getSession($session);
            $this->handleConnectedPacket($session, $runtime, $packet);
        }
    }

    /**
     * Enforces the negotiated Request Problem Information flag on inbound packets.
     *
     * @throws ProtocolViolationException
     */
    private function assertProblemInformationAllowed(
        Mqtt5Session $session,
        ClientRuntime $runtime,
        Packet $packet,
    ): void
    {
        if ($this->connectOptions?->requestProblemInformation !== false) {
            return;
        }

        $hasForbiddenProperties = false;

        if ($packet instanceof AcknowledgementPacket
            || $packet instanceof SubAckPacket
            || $packet instanceof UnsubAckPacket
            || $packet instanceof AuthPacket
        ) {
            $hasForbiddenProperties = $packet->reasonString !== null || $packet->userProperties !== [];
        }

        if ($hasForbiddenProperties) {
            $this->failWithDisconnect(
                session: $session,
                runtime: $runtime,
                reasonCode: ReasonCode::PROTOCOL_ERROR,
                message: 'The broker sent Reason String or User Properties although Request Problem Information was zero.'
            );
        }
    }

    /**
     * Sends a protocol-error DISCONNECT and aborts processing of the offending packet.
     *
     * @throws ProtocolViolationException
     */
    private function failWithDisconnect(
        Mqtt5Session $session,
        ClientRuntime $runtime,
        ReasonCode $reasonCode,
        string $message,
    ): never
    {
        try {
            $runtime->writeToSocket($this->encodeOutboundPacket($session, new DisconnectPacket($reasonCode)));
        } catch (\Throwable) {
            // The transport may already be unusable; preserve the protocol exception below.
        }

        throw new ProtocolViolationException($message);
    }

    /**
     * Handles one packet received after the connection handshake completed.
     *
     * @throws DataTransferException
     * @throws ProtocolViolationException
     */
    private function handleConnectedPacket(Mqtt5Session $session, ClientRuntime $runtime, Packet $packet): void
    {
        $this->assertProblemInformationAllowed($session, $runtime, $packet);

        if ($packet instanceof PublishPacket) {
            $this->handleIncomingPublish($session, $runtime, $packet);

            return;
        }

        if ($packet instanceof PubAckPacket) {
            $this->handlePubAck($session, $runtime, $packet);

            return;
        }

        if ($packet instanceof PubRecPacket) {
            $this->handlePubRec($session, $runtime, $packet);

            return;
        }

        if ($packet instanceof PubRelPacket) {
            $this->handlePubRel($session, $runtime, $packet);

            return;
        }

        if ($packet instanceof PubCompPacket) {
            $this->handlePubComp($session, $runtime, $packet);

            return;
        }

        if ($packet instanceof SubAckPacket) {
            $this->handleSubAck($packet, $runtime);

            return;
        }

        if ($packet instanceof UnsubAckPacket) {
            $this->handleUnsubAck($packet);

            return;
        }

        if ($packet instanceof PingRespPacket) {
            $runtime->getPingTimer()->clearPingResponseExpectation();

            return;
        }

        if ($packet instanceof PingReqPacket) {
            throw new ProtocolViolationException('The broker must not send a PINGREQ packet to a client');
        }

        if ($packet instanceof DisconnectPacket) {
            $this->handleServerDisconnect($session, $runtime, $packet);

            return;
        }

        if ($packet instanceof AuthPacket) {
            throw new ProtocolViolationException(
                'The broker must not initiate enhanced authentication after the connection handshake completed'
            );
        }

        if ($packet instanceof ConnAckPacket) {
            throw new ProtocolViolationException('The broker must not send more than one CONNACK packet per connection');
        }

        if ($packet instanceof ConnectPacket) {
            throw new ProtocolViolationException('The broker must not send a CONNECT packet to a client');
        }

        if ($packet instanceof SubscribePacket) {
            throw new ProtocolViolationException('The broker must not send a SUBSCRIBE packet to a client');
        }

        if ($packet instanceof UnsubscribePacket) {
            throw new ProtocolViolationException('The broker must not send an UNSUBSCRIBE packet to a client');
        }

        throw new ProtocolViolationException(sprintf(
            'The broker sent an unexpected %s packet to the client',
            $packet->getType()->value
        ));
    }
}
