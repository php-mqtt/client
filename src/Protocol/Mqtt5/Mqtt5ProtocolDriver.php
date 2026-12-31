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
use PhpMqtt\Client\Exceptions\PendingMessageAlreadyExistsException;
use PhpMqtt\Client\Exceptions\PendingMessageNotFoundException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Exceptions\UnsupportedFeatureException;
use PhpMqtt\Client\MessageContext;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\PendingIncomingPublish;
use PhpMqtt\Client\Protocol\Packet;
use PhpMqtt\Client\Protocol\PacketCodec;
use PhpMqtt\Client\Protocol\ProtocolDriver;
use PhpMqtt\Client\Protocol\Session;
use PhpMqtt\Client\PublishedMessage;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\PublishProperties;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\ReceivedMessage;
use PhpMqtt\Client\Runtime\ClientRuntime;
use PhpMqtt\Client\ServerDisconnect;
use PhpMqtt\Client\SubscribeOptions;
use PhpMqtt\Client\SubscribeRequest;
use PhpMqtt\Client\Subscription;
use PhpMqtt\Client\SubscriptionOptions;
use PhpMqtt\Client\TopicFilterResult;
use PhpMqtt\Client\UnsubscribeOptions;
use PhpMqtt\Client\UnsubscribeRequest;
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
final class Mqtt5ProtocolDriver implements ProtocolDriver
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

    /** @var array<string, Subscription> Latest pending subscription for each topic filter. */
    private array $pendingSubscriptionsByFilter = [];

    /** @var array<int, true> */
    private array $knownSubscriptionIdentifiers = [];

    /** @var array<int, array{handle: AcknowledgementHandle, filters: string[], replaced?: array<string, true>}> */
    private array $pendingUnsubscribes = [];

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

        $this->repository                   = $repository;
        $this->connectOptions               = $options;
        $this->lastServerDisconnect         = null;
        $this->knownSubscriptionIdentifiers = [];
        $this->pendingPublishQueue          = new \SplQueue();
        $this->expiringPublishIds           = [];

        foreach ($repository->getSubscriptions() as $subscription) {
            if ($subscription->getSubscriptionIdentifier() !== null) {
                $this->knownSubscriptionIdentifiers[$subscription->getSubscriptionIdentifier()] = true;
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

        $runtime->setBuffer('');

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

        $runtime->setConnectionKeepAliveInterval($connectionInfo->serverKeepAlive);

        if ($connectionInfo->serverReference !== null) {
            $runtime->getLogger()->warning(
                message: 'The broker supplied server reference [{serverReference}]. Automatic redirection is not supported; '
                    . 'the client never follows server references automatically.',
                context: ['serverReference' => $connectionInfo->serverReference]
            );
        }

        $isReconnect = $this->hasConnectedBefore;

        if ($connAck->sessionPresent) {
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

        $packetId       = null;
        $pendingMessage = null;
        $handle         = null;

        if ($qualityOfService > QualityOfService::AT_MOST_ONCE) {
            $packetId = $repository->newMessageId();

            $pendingMessage = new PublishedMessage(
                messageId: $packetId,
                topicName: $pendingTopic,
                message: $message,
                qualityOfService: $qualityOfService,
                retain: $retain,
                publishOptions: $options
            );
            $pendingMessage->setLastSentAt($runtime->currentDateTime());

            if ($options?->messageExpiryInterval !== null) {
                $pendingMessage->setExpiresAt($runtime->now() + $options->messageExpiryInterval);
            }

            $handle = new AcknowledgementHandle(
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

        // Validate the outbound packet size before adding pending state or firing hooks.
        $encoded = $this->encodeOutboundPacket($session, $packet);

        if ($pendingMessage !== null && $handle !== null) {
            $repository->addPendingOutgoingMessage($pendingMessage);
            $this->pendingPublishHandles[$pendingMessage->getMessageId()] = $handle;
        }

        if (($client = $runtime->getClient()) !== null) {
            $runtime->runPublishEventHandlers(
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
            $pendingMessage->markAsSent();
            $session->markPublishInFlight($pendingMessage->getMessageId());
            $this->registerOutboundTopicAlias($session, $packet);

            $this->writePublishPacket(runtime: $runtime, encoded: $encoded, packet: $packet);
        } else {
            $this->pendingPublishQueue->enqueue($pendingMessage->getMessageId());

            if ($pendingMessage->getExpiresAt() !== null) {
                $this->expiringPublishIds[$pendingMessage->getMessageId()] = true;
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

        $subscriptions = [];
        foreach ($options->subscriptions as $index => $subscriptionOptions) {
            $this->assertSubscriptionSupported($connectionInfo, $subscriptionOptions);

            $subscriptions[$index] = new Subscription(
                topicFilter: $subscriptionOptions->topicFilter,
                qualityOfService: $subscriptionOptions->qualityOfService,
                callback: $subscriptionOptions->callback,
                subscriptionIdentifier: $subscriptionOptions->subscriptionIdentifier,
                userProperties: $subscriptionOptions->userProperties,
                noLocal: $subscriptionOptions->noLocal,
                retainAsPublished: $subscriptionOptions->retainAsPublished,
                retainHandling: $subscriptionOptions->retainHandling
            );

            if ($subscriptionOptions->subscriptionIdentifier !== null) {
                $this->knownSubscriptionIdentifiers[$subscriptionOptions->subscriptionIdentifier] = true;
            }
        }

        $repository = $this->getRepository();
        $groups     = $this->groupSubscriptionsForPackets($subscriptions);

        $handle    = null;
        $operation = null;

        foreach ($groups as $group) {
            $session  = $this->getSession($session);
            $packetId = $repository->newMessageId();

            if ($handle === null) {
                $handle                          = new AcknowledgementHandle(
                    packetIdentifier: $packetId,
                    messageType: MessageType::SUBSCRIBE_ACKNOWLEDGEMENT
                );
                $operation                       = new PendingSubscribeOperation(handle: $handle, firstPacketId: $packetId);
                $operation->subscriptionsByIndex = $subscriptions;
            }

            $indices           = $group['indices'];
            $groupSubs         = $group['subscriptions'];
            $firstSubscription = $groupSubs[0];

            $topics = [];
            foreach ($groupSubs as $subscription) {
                $topics[] = new SubscriptionTopic(
                    topicFilter: $subscription->getTopicFilter(),
                    qualityOfService: $subscription->getQualityOfServiceLevel(),
                    noLocal: $subscription->isNoLocal(),
                    retainAsPublished: $subscription->isRetainAsPublished(),
                    retainHandling: $subscription->getRetainHandling()
                );
            }

            $packet = new SubscribePacket(
                packetId: $packetId,
                subscriptions: $topics,
                subscriptionIdentifier: $firstSubscription->getSubscriptionIdentifier(),
                userProperties: $firstSubscription->getUserProperties()
            );

            $encoded = $this->encodeOutboundPacket($session, $packet);

            $this->trackPendingSubscribe($operation, $packetId, $indices);

            $repository->addPendingOutgoingMessage(new SubscribeRequest(messageId: $packetId, subscriptions: $groupSubs));

            // MQTT 5 allows the broker to send a PUBLISH before the SUBACK for the new
            // subscription. Register the local callback immediately so no early delivery is lost.
            foreach ($groupSubs as $subscription) {
                $this->registerPendingSubscription($repository, $subscription);
            }

            $this->writeFlushedPacket(runtime: $runtime, encoded: $encoded);
        }

        return $handle;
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
        $packetId   = $repository->newMessageId();
        $handle     = new AcknowledgementHandle(
            packetIdentifier: $packetId,
            messageType: MessageType::UNSUBSCRIBE_ACKNOWLEDGEMENT
        );

        $encoded = $this->encodeOutboundPacket(session: $session, packet: new UnsubscribePacket(
            packetId: $packetId,
            topicFilters: $options->topicFilters,
            userProperties: $options->userProperties
        ));

        $repository->addPendingOutgoingMessage(new UnsubscribeRequest(messageId: $packetId, topicFilters: $options));
        $this->pendingUnsubscribes[$packetId] = [
            'handle'  => $handle,
            'filters' => $options->topicFilters,
        ];

        $this->writeFlushedPacket(runtime: $runtime, encoded: $encoded);

        return $handle;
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
            $this->loopOnceInternal($session, $runtime, $loopStartedAt, $allowSleep, $sleepMicroseconds);
        } catch (ProtocolViolationException|InvalidMessageException $e) {
            // A protocol-violating or malformed broker packet makes the connection unusable.
            // Close it locally before reporting the violation so the client cannot continue
            // operating on corrupted protocol state.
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
        float $loopStartedAt,
        bool $allowSleep = false,
        int $sleepMicroseconds = 100000,
    ): void
    {
        $session                  = $this->getSession($session);
        $maximumInboundPacketSize = $this->maximumInboundPacketSize($runtime);

        while (true) {
            $chunk = $runtime->readFromSocketWithAutoReconnect(ClientRuntime::SOCKET_READ_BUFFER_SIZE, true);

            if ($chunk === '' && $allowSleep && $sleepMicroseconds > 0 && $runtime->bufferLength() === 0) {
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

            $runtime->appendToBuffer($chunk);

            $this->assertBufferedInboundPacketSize($runtime, $maximumInboundPacketSize, $session);

            $session = $this->getSession($session);

            if (strlen($chunk) < ClientRuntime::SOCKET_READ_BUFFER_SIZE) {
                break;
            }
        }

        if ($runtime->bufferLength() > 0) {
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

        if ($runtime->shouldSendPing()) {
            $encoded = $this->encodeOutboundPacket($this->getSession($session), new PingReqPacket());
            $runtime->writeToSocketWithAutoReconnect($encoded);
            $runtime->expectPingResponse();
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
    private function hasLocalSessionState(): bool
    {
        if ($this->hasConnectedBefore && ($this->connectOptions?->sessionExpiryInterval ?? 0) > 0) {
            return true;
        }

        $repository = $this->getRepository();

        return $repository->countSubscriptions() > 0
            || $repository->countPendingOutgoingMessages() > 0
            || $repository->countPendingIncomingMessages() > 0;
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
            hasLocalSessionState: $this->hasLocalSessionState()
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

                continue;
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
                $runtime->getRawBuffer(),
                $packet,
                $requiredBytes,
                $runtime->getBufferOffset()
            );

            $this->assertInboundPacketSizeWithinLimit($requiredBytes, $maximumPacketSize);

            if ($decoded) {
                $runtime->consumeBuffer($requiredBytes);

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
                ? max(1, $requiredBytes - $runtime->bufferLength())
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
                $runtime->appendToBuffer($chunk);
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

        $session->markDisconnected();
        $runtime->closeTransport();

        $client = $runtime->getClient();

        if ($client !== null) {
            $runtime->runServerDisconnectEventHandlers($client, $serverDisconnect);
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

        $this->pendingPublishQueue = new \SplQueue();
        $this->expiringPublishIds  = [];

        $pendingUnsubscribeFilters = [];

        foreach ($repository->getPendingOutgoingMessagesLastSentBefore(null) as $pendingMessage) {
            if ($pendingMessage instanceof UnsubscribeRequest) {
                foreach ($pendingMessage->getTopicFilters() as $topicFilter) {
                    if (!isset($this->pendingUnsubscribes[$pendingMessage->getMessageId()]['replaced'][$topicFilter])) {
                        $pendingUnsubscribeFilters[$topicFilter] = true;
                    }
                }
            }
        }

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
        $this->pendingSubscribeOperations   = [];
        $this->pendingSubscriptionsByFilter = [];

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
        $this->pendingUnsubscribes = [];

        $subscriptions = [];

        foreach ($repository->getSubscriptions() as $subscription) {
            if (isset($pendingUnsubscribeFilters[$subscription->getTopicFilter()])) {
                // A filter with an in-flight UNSUBSCRIBE must not silently become active
                // again when the broker reports that the session was not resumed.
                continue;
            }

            $subscriptions[] = $subscription;
        }

        $repository->reset();

        foreach ($subscriptions as $subscription) {
            $repository->addSubscription($subscription);
        }

        $this->knownSubscriptionIdentifiers = [];

        foreach ($subscriptions as $subscription) {
            if ($subscription->getSubscriptionIdentifier() !== null) {
                $this->knownSubscriptionIdentifiers[$subscription->getSubscriptionIdentifier()] = true;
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

        foreach ($repository->getPendingOutgoingMessagesLastSentBefore(null) as $pendingMessage) {
            if ($pendingMessage instanceof SubscribeRequest) {
                foreach ($pendingMessage->getSubscriptions() as $subscription) {
                    $pendingFilters[$subscription->getTopicFilter()] = true;
                }
            } elseif ($pendingMessage instanceof UnsubscribeRequest) {
                foreach ($pendingMessage->getTopicFilters() as $topicFilter) {
                    $pendingFilters[$topicFilter] = true;
                }
            }
        }

        $subscriptions = [];

        foreach ($repository->getSubscriptions() as $subscription) {
            if (isset($pendingFilters[$subscription->getTopicFilter()])) {
                continue;
            }

            $subscriptions[] = $subscription;
        }

        if ($subscriptions === []) {
            return;
        }

        $groups    = $this->groupSubscriptionsForPackets($subscriptions);
        $operation = null;

        foreach ($groups as $group) {
            $session  = $this->getSession($session);
            $packetId = $repository->newMessageId();

            if ($operation === null) {
                $handle                          = new AcknowledgementHandle(
                    packetIdentifier: $packetId,
                    messageType: MessageType::SUBSCRIBE_ACKNOWLEDGEMENT
                );
                $operation                       = new PendingSubscribeOperation(handle: $handle, firstPacketId: $packetId);
                $operation->subscriptionsByIndex = $subscriptions;
            }

            $groupSubs         = $group['subscriptions'];
            $firstSubscription = $groupSubs[0];

            $topics = [];

            foreach ($groupSubs as $subscription) {
                $topics[] = new SubscriptionTopic(
                    topicFilter: $subscription->getTopicFilter(),
                    qualityOfService: $subscription->getQualityOfServiceLevel(),
                    noLocal: $subscription->isNoLocal(),
                    retainAsPublished: $subscription->isRetainAsPublished(),
                    retainHandling: $subscription->getRetainHandling()
                );
            }

            $packet = new SubscribePacket(
                packetId: $packetId,
                subscriptions: $topics,
                subscriptionIdentifier: $firstSubscription->getSubscriptionIdentifier(),
                userProperties: $firstSubscription->getUserProperties()
            );

            $encoded = $this->encodeOutboundPacket($session, $packet);

            $this->trackPendingSubscribe($operation, $packetId, $group['indices']);

            $repository->addPendingOutgoingMessage(new SubscribeRequest(messageId: $packetId, subscriptions: $groupSubs));

            $runtime->writeToSocket($encoded);
        }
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
            $runtime->getRawBuffer(),
            $packet,
            $requiredBytes,
            $runtime->getBufferOffset()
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

        foreach ($repository->getPendingOutgoingMessagesLastSentBefore(null) as $message) {
            if (!$message instanceof PublishedMessage || $message->hasBeenReceived()) {
                // PUBREL is independent of the broker's PUBLISH capabilities.
                continue;
            }

            $reason = match (true) {
                $message->getQualityOfServiceLevel() > $info->maximumQos => ReasonCode::QOS_NOT_SUPPORTED,
                $message->wantsToBeRetained() && !$info->retainAvailable => ReasonCode::RETAIN_NOT_SUPPORTED,
                default => null,
            };
            if ($reason === null) {
                continue;
            }

            // An in-flight identifier must remain reserved until the exchange completes.
            if ($message->hasBeenSent()) {
                throw new ConnectingToBrokerFailedException(
                    code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED,
                    error: sprintf('Cannot resume PUBLISH [%d] on this connection (%s).', $message->getMessageId(), $reason->name)
                );
            }

            $id = $message->getMessageId();
            $repository->removePendingOutgoingMessage($id);
            $this->settlePublishHandle(packetId: $id, result: new AcknowledgementResult(
                reasonCode: $reason,
                reasonString: 'The queued publish is unsupported on the resumed connection.',
                userProperties: [],
                packetId: $id
            ));
        }
    }

    /**
     * Replays pending outgoing messages from logical repository state after connecting.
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
        $this->flushPendingOutgoingMessages($session, $runtime, false);

        foreach ($repository->getPendingOutgoingMessagesLastSentBefore(null) as $pendingMessage) {
            if ($pendingMessage instanceof SubscribeRequest) {
                $this->ensurePendingSubscribeOperationFromRequest($pendingMessage);
                $encoded = $this->encodeOutboundPacket($session, $this->buildSubscribePacketFromRequest($pendingMessage));
            } elseif ($pendingMessage instanceof UnsubscribeRequest) {
                $this->ensurePendingUnsubscribeFromRequest($pendingMessage);
                $encoded = $this->encodeOutboundPacket(session: $session, packet: new UnsubscribePacket(
                    packetId: $pendingMessage->getMessageId(),
                    topicFilters: $pendingMessage->getTopicFilters(),
                    userProperties: $pendingMessage->getUserProperties()
                ));
            } else {
                continue;
            }

            $runtime->writeToSocket($encoded);
            $pendingMessage->setLastSentAt($runtime->currentDateTime());
            $pendingMessage->incrementSendingAttempts();
        }
    }

    /**
     * Rebuilds driver-owned pending state for a subscribe request restored from the repository.
     */
    private function ensurePendingSubscribeOperationFromRequest(SubscribeRequest $request): void
    {
        $packetId = $request->getMessageId();

        if (isset($this->pendingSubscribeOperations[$packetId])) {
            return;
        }

        $subscriptions = $request->getSubscriptions();
        $operation     = new PendingSubscribeOperation(
            handle: new AcknowledgementHandle($packetId, MessageType::SUBSCRIBE_ACKNOWLEDGEMENT),
            firstPacketId: $packetId
        );

        $operation->subscriptionsByIndex = $subscriptions;
        $this->trackPendingSubscribe($operation, $packetId, array_keys($subscriptions));

        // Register restored subscription metadata before replaying SUBSCRIBE so a broker
        // PUBLISH arriving before SUBACK is delivered instead of being silently lost.
        $repository = $this->getRepository();

        foreach ($subscriptions as $subscription) {
            $this->registerPendingSubscription($repository, $subscription);
        }
    }

    /**
     * A pending UNSUBACK may only remove the subscription that preceded its UNSUBSCRIBE.
     */
    private function registerPendingSubscription(Repository $repository, Subscription $subscription): void
    {
        $filter = $subscription->getTopicFilter();
        foreach ($this->pendingUnsubscribes as $packetId => $pending) {
            if (in_array($filter, $pending['filters'], true)) {
                $this->pendingUnsubscribes[$packetId]['replaced'][$filter] = true;
            }
        }

        $repository->addSubscription($subscription);
    }

    /**
     * Rebuilds driver-owned pending state for an unsubscribe request restored from the repository.
     */
    private function ensurePendingUnsubscribeFromRequest(UnsubscribeRequest $request): void
    {
        $packetId = $request->getMessageId();

        if (isset($this->pendingUnsubscribes[$packetId])) {
            return;
        }

        $this->pendingUnsubscribes[$packetId] = [
            'handle'  => new AcknowledgementHandle($packetId, MessageType::UNSUBSCRIBE_ACKNOWLEDGEMENT),
            'filters' => $request->getTopicFilters(),
        ];
    }

    /**
     * Rebuilds a SUBSCRIBE packet from a pending logical subscribe request.
     */
    private function buildSubscribePacketFromRequest(SubscribeRequest $request): SubscribePacket
    {
        $subscriptions = $request->getSubscriptions();
        $topics        = [];

        foreach ($subscriptions as $subscription) {
            $topics[] = new SubscriptionTopic(
                topicFilter: $subscription->getTopicFilter(),
                qualityOfService: $subscription->getQualityOfServiceLevel(),
                noLocal: $subscription->isNoLocal(),
                retainAsPublished: $subscription->isRetainAsPublished(),
                retainHandling: $subscription->getRetainHandling()
            );
        }

        $firstSubscription = $subscriptions[0] ?? null;

        return new SubscribePacket(
            packetId: $request->getMessageId(),
            subscriptions: $topics,
            subscriptionIdentifier: $firstSubscription?->getSubscriptionIdentifier(),
            userProperties: $firstSubscription?->getUserProperties() ?? []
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
            $session        = $this->getSession($session);
            $packetId       = $this->pendingPublishQueue->bottom();
            $pendingMessage = $repository->getPendingOutgoingMessage($packetId);

            if (!$pendingMessage instanceof PublishedMessage) {
                $this->pendingPublishQueue->dequeue();
                unset($this->expiringPublishIds[$packetId]);

                continue;
            }

            if ($session->isPublishInFlight($packetId)) {
                $this->pendingPublishQueue->dequeue();

                continue;
            }

            if (!$this->hasPublishCredit($session)) {
                break;
            }

            $now = $runtime->now();

            if ($pendingMessage->getQualityOfServiceLevel() === QualityOfService::EXACTLY_ONCE && $pendingMessage->hasBeenReceived()) {
                $encoded = $this->encodeOutboundPacket($session, new PubRelPacket($packetId));

                $session->markPublishInFlight($packetId);

                if (!$this->writeFlushedPacket($runtime, $encoded, $allowReconnect)) {
                    return;
                }

                $pendingMessage->setLastSentAt($runtime->currentDateTime());
                $pendingMessage->incrementSendingAttempts();
                $this->pendingPublishQueue->dequeue();

                continue;
            }

            if (!$pendingMessage->hasBeenSent() && $this->isPendingPublishExpired($pendingMessage, $now)) {
                $this->discardExpiredPublish($session, $packetId);
                $this->pendingPublishQueue->dequeue();

                continue;
            }

            $options    = $pendingMessage->getPublishOptions();
            $properties = $this->buildPublishProperties(
                options: $options,
                messageExpiryInterval: $this->effectiveExpiryInterval($pendingMessage, $now),
                omitTopicAlias: $this->shouldOmitTopicAliasOnReplay($session, $options)
            );

            $packet = new PublishPacket(
                topic: $pendingMessage->getTopicName(),
                payload: $pendingMessage->getMessage(),
                qualityOfService: $pendingMessage->getQualityOfServiceLevel(),
                duplicate: $pendingMessage->hasBeenSent(),
                retain: $pendingMessage->wantsToBeRetained(),
                packetId: $packetId,
                properties: $properties
            );

            $encoded = $this->codec->encode($packet);
            $maximum = $session->getConnectionInfo()?->maximumPacketSize;

            if ($maximum !== null && strlen($encoded) > $maximum) {
                $repository->removePendingOutgoingMessage($packetId);
                $this->settlePublishHandle(packetId: $packetId, result: new AcknowledgementResult(
                    reasonCode: ReasonCode::PACKET_TOO_LARGE,
                    reasonString: 'The pending message exceeds the maximum packet size negotiated by the broker.',
                    userProperties: [],
                    packetId: $packetId
                ));
                $this->pendingPublishQueue->dequeue();

                continue;
            }

            $pendingMessage->markAsSent();
            $this->registerOutboundTopicAlias($session, $packet);
            $session->markPublishInFlight($packetId);

            if (!$this->writeFlushedPacket($runtime, $encoded, $allowReconnect)) {
                return;
            }

            $pendingMessage->setLastSentAt($runtime->currentDateTime());
            $pendingMessage->incrementSendingAttempts();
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

        foreach ($repository->getPendingOutgoingMessagesLastSentBefore(null) as $pendingMessage) {
            if (!$pendingMessage instanceof PublishedMessage) {
                continue;
            }

            if ($pendingMessage->getExpiresAt() !== null) {
                $this->expiringPublishIds[$pendingMessage->getMessageId()] = true;
            }

            if ($pendingMessage->getQualityOfServiceLevel() === QualityOfService::EXACTLY_ONCE
                && $pendingMessage->hasBeenReceived()
            ) {
                $pubRelMessages[] = $pendingMessage;
            } else {
                $otherMessages[] = $pendingMessage;
            }
        }

        usort(
            array: $pubRelMessages,
            callback: static fn (PublishedMessage $left, PublishedMessage $right): int => ($left->getReceivedSequence() ?? PHP_INT_MAX)
                <=> ($right->getReceivedSequence() ?? PHP_INT_MAX)
        );

        foreach (array_merge($pubRelMessages, $otherMessages) as $pendingMessage) {
            $this->pendingPublishQueue->enqueue($pendingMessage->getMessageId());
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

        $now        = $runtime->now();
        $repository = $this->getRepository();

        foreach (array_keys($this->expiringPublishIds) as $packetId) {
            $pendingMessage = $repository->getPendingOutgoingMessage($packetId);

            if (!$pendingMessage instanceof PublishedMessage) {
                unset($this->expiringPublishIds[$packetId]);

                continue;
            }

            if ($session->isPublishInFlight($packetId)) {
                continue;
            }

            if ($pendingMessage->getQualityOfServiceLevel() === QualityOfService::EXACTLY_ONCE && $pendingMessage->hasBeenReceived()) {
                continue;
            }

            if ($pendingMessage->hasBeenSent()) {
                continue;
            }

            if ($this->isPendingPublishExpired($pendingMessage, $now)) {
                $this->discardExpiredPublish($session, $packetId);
                unset($this->expiringPublishIds[$packetId]);
            }
        }
    }

    /**
     * Determines whether the absolute message-expiry deadline of a pending publish has passed.
     */
    private function isPendingPublishExpired(PublishedMessage $message, float $now): bool
    {
        $expiresAt = $message->getExpiresAt();

        return $expiresAt !== null && $now >= $expiresAt;
    }

    /**
     * Returns the remaining message-expiry interval in whole seconds, if the message expires.
     */
    private function effectiveExpiryInterval(PublishedMessage $message, float $now): ?int
    {
        $expiresAt = $message->getExpiresAt();

        if ($expiresAt === null) {
            return null;
        }

        $original  = $message->getPublishOptions()?->messageExpiryInterval;
        $remaining = $expiresAt - $now;

        if ($remaining <= 0) {
            return 0;
        }

        $seconds = (int) ceil($remaining);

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
        $this->getRepository()->removePendingOutgoingMessage($packetId);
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
        $pending    = $repository->getPendingOutgoingMessage($packet->packetId);

        if (!$pending instanceof PublishedMessage || $pending->getQualityOfServiceLevel() !== QualityOfService::AT_LEAST_ONCE) {
            return;
        }

        $repository->removePendingOutgoingMessage($packet->packetId);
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
        $pending    = $repository->getPendingOutgoingMessage($packet->packetId);

        if (!$pending instanceof PublishedMessage || $pending->getQualityOfServiceLevel() !== QualityOfService::EXACTLY_ONCE) {
            return;
        }

        if ($packet->reasonCode->isError()) {
            $repository->removePendingOutgoingMessage($packet->packetId);
            $session->releasePublishCredit($packet->packetId);
            $this->settlePublishHandle($packet->packetId, $this->buildAcknowledgementResult($packet));
            $this->flushPendingOutgoingMessages($this->getSession($session), $runtime);

            return;
        }

        try {
            $repository->markPendingOutgoingPublishedMessageAsReceived($packet->packetId);
        } catch (PendingMessageNotFoundException) {
            return;
        }

        $pending->setLastSentAt($runtime->currentDateTime());
        $pending->incrementSendingAttempts();

        $this->writePubRelPacket($runtime, $packet->packetId);
    }

    /**
     * Handles an incoming PUBCOMP for an outgoing QoS 2 PUBLISH.
     */
    private function handlePubComp(Mqtt5Session $session, ClientRuntime $runtime, PubCompPacket $packet): void
    {
        $repository = $this->getRepository();
        $pending    = $repository->getPendingOutgoingMessage($packet->packetId);

        if (!$pending instanceof PublishedMessage || $pending->getQualityOfServiceLevel() !== QualityOfService::EXACTLY_ONCE) {
            throw new ProtocolViolationException(sprintf(
                'Received PUBCOMP for packet identifier [%d] without a matching pending QoS 2 PUBLISH.',
                $packet->packetId
            ));
        }

        if (!$pending->hasBeenReceived()) {
            throw new ProtocolViolationException(sprintf(
                'Received PUBCOMP for packet identifier [%d] before PUBREC completed the PUBLISH step.',
                $packet->packetId
            ));
        }

        $repository->removePendingOutgoingMessage($packet->packetId);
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
            $existing   = $repository->getPendingIncomingMessage((int) $packet->packetId);

            if (!$existing instanceof PendingIncomingPublish
                && $repository->countPendingIncomingMessages() >= $session->getInboundReceiveMaximum()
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

            if ($expiry !== null) {
                $expiresAt = $runtime->now() + $expiry;
            }

            try {
                $this->getRepository()->addPendingIncomingMessage(
                    new PendingIncomingPublish(
                        messageId: (int) $packet->packetId,
                        message: $message,
                        expiresAt: $expiresAt,
                        matchingSubscriptions: $matchingSubscriptions
                    )
                );
            } catch (PendingMessageAlreadyExistsException) {
                // A duplicate QoS 2 PUBLISH is acknowledged again without replacing stored state.
            }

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
        $pending    = $repository->getPendingIncomingMessage($packet->packetId);
        $reasonCode = ReasonCode::PACKET_IDENTIFIER_NOT_FOUND;

        if ($pending instanceof PendingIncomingPublish) {
            if (!$pending->isExpiredAt($runtime->now())) {
                $this->deliverIncomingMessage($runtime, $pending->getMessage(), $pending->getMatchingSubscriptions());
            }

            $repository->removePendingIncomingMessage($packet->packetId);
            $reasonCode = ReasonCode::SUCCESS;
        }

        $encoded = $this->encodeOutboundPacket($session, new PubCompPacket($packet->packetId, $reasonCode));
        $runtime->writeToSocket($encoded);
    }

    /**
     * Tracks each packet while allowing only the latest request to change a filter's callback.
     *
     * @param int[] $indices
     */
    private function trackPendingSubscribe(PendingSubscribeOperation $operation, int $packetId, array $indices): void
    {
        $operation->packetIndices[$packetId]         = $indices;
        $this->pendingSubscribeOperations[$packetId] = $operation;

        foreach ($indices as $index) {
            $subscription = $operation->subscriptionsByIndex[$index];

            $this->pendingSubscriptionsByFilter[$subscription->getTopicFilter()] = $subscription;
        }
    }

    /**
     * An older SUBACK still settles its handle, but must leave a replacement subscription intact.
     */
    private function finishPendingSubscription(Subscription $subscription): bool
    {
        $filter = $subscription->getTopicFilter();
        if (($this->pendingSubscriptionsByFilter[$filter] ?? null) !== $subscription) {
            return false;
        }

        unset($this->pendingSubscriptionsByFilter[$filter]);

        return true;
    }

    /**
     * Handles an incoming SUBACK for a pending SUBSCRIBE request.
     *
     * @throws ProtocolViolationException
     */
    private function handleSubAck(SubAckPacket $packet): void
    {
        $operation = $this->pendingSubscribeOperations[$packet->packetId] ?? null;

        if ($operation === null) {
            return;
        }

        $indices    = $operation->packetIndices[$packet->packetId] ?? [];
        $repository = $this->getRepository();

        if (count($packet->reasonCodes) !== count($indices)) {
            foreach ($operation->subscriptionsByIndex as $subscription) {
                if ($this->finishPendingSubscription($subscription)) {
                    $repository->removeSubscription($subscription->getTopicFilter());
                }
            }

            throw new ProtocolViolationException(sprintf(
                'The broker responded with %d SUBACK reason codes, but %d subscriptions were requested in the packet.',
                count($packet->reasonCodes),
                count($indices)
            ));
        }

        foreach ($indices as $position => $index) {
            $reasonCode   = $packet->reasonCodes[$position];
            $subscription = $operation->subscriptionsByIndex[$index];

            $operation->reasonCodesByIndex[$index] = $reasonCode;

            if (!$reasonCode->isError() && $reasonCode->value > $subscription->getQualityOfServiceLevel()) {
                throw new ProtocolViolationException(sprintf(
                    'The broker granted QoS %d for topic filter [%s] although only QoS %d was requested.',
                    $reasonCode->value,
                    $subscription->getTopicFilter(),
                    $subscription->getQualityOfServiceLevel()
                ));
            }

            if (!$this->finishPendingSubscription($subscription)) {
                continue;
            }

            if ($reasonCode->isError()) {
                $repository->removeSubscription($subscription->getTopicFilter());

                continue;
            }

            $subscription->setQualityOfServiceLevel($reasonCode->value);
            $repository->addSubscription($subscription);
        }

        $repository->removePendingOutgoingMessage($packet->packetId);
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

        $repository    = $this->getRepository();
        $filterResults = [];
        $reasonCodes   = [];

        foreach ($filters as $index => $topicFilter) {
            $reasonCode          = $packet->reasonCodes[$index];
            $reasonCodes[$index] = $reasonCode;
            $filterResults[]     = new TopicFilterResult($topicFilter, $reasonCode);

            if ($reasonCode->isError() || isset($pending['replaced'][$topicFilter])) {
                continue;
            }

            $repository->removeSubscription($topicFilter);
        }

        $repository->removePendingOutgoingMessage($packet->packetId);
        unset($this->pendingUnsubscribes[$packet->packetId]);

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
     * @return Subscription[]
     */
    private function matchingSubscriptionsForMessage(
        ReceivedMessage $message,
        ?Mqtt5Session $session = null,
        ?ClientRuntime $runtime = null,
    ): array
    {
        $matching        = $this->getRepository()->getSubscriptionsMatchingTopic($message->topic);
        $wireIdentifiers = $message->properties->subscriptionIdentifiers;

        if ($wireIdentifiers !== []) {
            $known = $this->knownSubscriptionIdentifiers;

            foreach ($matching as $subscription) {
                if ($subscription->getSubscriptionIdentifier() !== null) {
                    $known[$subscription->getSubscriptionIdentifier()] = true;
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
     */
    private function deliverIncomingMessage(
        ClientRuntime $runtime,
        ReceivedMessage $message,
        ?array $matching = null,
        ?Mqtt5Session $session = null,
    ): void
    {
        $seenFilters = [];
        $matching  ??= $this->matchingSubscriptionsForMessage($message, $session, $runtime);

        foreach ($matching as $subscriber) {
            // Each distinct subscription object receives a given PUBLISH at most once.
            $subscriptionKey = spl_object_id($subscriber);

            if (isset($seenFilters[$subscriptionKey])) {
                continue;
            }

            $seenFilters[$subscriptionKey] = true;

            if ($subscriber->getCallback() === null) {
                continue;
            }

            $context = $this->buildMessageContext($message, $subscriber);

            try {
                call_user_func(
                    $subscriber->getCallback(),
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

            $runtime->runMessageReceivedEventHandlers(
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
    private function buildMessageContext(ReceivedMessage $message, Subscription $subscription): MessageContext
    {
        $subscriptionIdentifier = $subscription->getSubscriptionIdentifier();
        $wireIdentifiers        = $message->properties->subscriptionIdentifiers;
        $identifiers            = [];

        if ($subscriptionIdentifier !== null
            && ($wireIdentifiers === [] || in_array($subscriptionIdentifier, $wireIdentifiers, true))
        ) {
            $identifiers = [$subscriptionIdentifier];
        }

        $retainAsPublished = $subscription->isRetainAsPublished();

        return new MessageContext(
            message: $message,
            subscriptionIdentifiers: $identifiers,
            matchedWildcards: $subscription->getMatchedWildcards($message->topic),
            topicFilter: $subscription->getTopicFilter(),
            deliveredRetained: $message->retain && !$retainAsPublished,
            retainAsPublished: $retainAsPublished,
            retainHandling: $subscription->getRetainHandling(),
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
            $buffer        = $runtime->getRawBuffer();
            $offset        = $runtime->getBufferOffset();

            $decoded = $this->codec->tryDecode($buffer, $packet, $requiredBytes, $offset);

            $this->assertInboundPacketSizeWithinLimit($requiredBytes, $maximumInboundPacketSize, $session, $runtime);

            if (!$decoded) {
                return;
            }

            $runtime->consumeBuffer($requiredBytes);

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
            $this->handleSubAck($packet);

            return;
        }

        if ($packet instanceof UnsubAckPacket) {
            $this->handleUnsubAck($packet);

            return;
        }

        if ($packet instanceof PingRespPacket) {
            $runtime->clearPingResponseExpectation();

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
