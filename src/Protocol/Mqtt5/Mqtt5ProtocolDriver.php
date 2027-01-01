<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\AcknowledgementHandle;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Contracts\Repository;
use PhpMqtt\Client\DisconnectOptions;
use PhpMqtt\Client\Exceptions\ConfigurationInvalidException;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\Exceptions\EnhancedAuthenticationException;
use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\Protocol\PacketCodec;
use PhpMqtt\Client\Protocol\ProtocolDriver;
use PhpMqtt\Client\Protocol\Session;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\Runtime\ClientRuntime;
use PhpMqtt\Client\ServerDisconnect;
use PhpMqtt\Client\SubscribeOptions;
use PhpMqtt\Client\UnsubscribeOptions;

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
 * The driver coordinates cohesive internal collaborators for packet transport,
 * connection negotiation, subscription management, outbound queueing and
 * inbound dispatch while owning the shared connection-scoped state.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class Mqtt5ProtocolDriver implements ProtocolDriver
{
    private Mqtt5DriverContext $context;

    private Mqtt5PacketGateway $gateway;

    private Mqtt5ConnectionNegotiator $negotiator;

    private Mqtt5SubscriptionManager $subscriptions;

    private Mqtt5OutboundQueue $outbound;

    private Mqtt5InboundDispatcher $inbound;

    /**
     * Creates a new MQTT 5 protocol driver.
     *
     * The client identifier is supplied at construction time because the frozen
     * {@see ProtocolDriver::connect()} seam does not carry it separately.
     */
    public function __construct(
        string $clientId = '',
        ?PacketCodec $codec = null,
    )
    {
        $this->context       = new Mqtt5DriverContext($clientId, $codec);
        $this->gateway       = new Mqtt5PacketGateway($this->context);
        $this->negotiator    = new Mqtt5ConnectionNegotiator($this->context, $this->gateway);
        $this->subscriptions = new Mqtt5SubscriptionManager($this->context, $this->gateway);
        $this->outbound      = new Mqtt5OutboundQueue($this->context, $this->gateway, $this->subscriptions);
        $this->inbound       = new Mqtt5InboundDispatcher(
            $this->context,
            $this->gateway,
            $this->outbound,
            $this->subscriptions,
            $this->negotiator
        );
    }

    /**
     * {@inheritDoc}
     */
    public function setAuthenticationHandler(?callable $handler): void
    {
        $this->context->authenticationHandler = $handler === null ? null : \Closure::fromCallable($handler);
    }

    /**
     * {@inheritDoc}
     */
    public function getLastServerDisconnect(): ?ServerDisconnect
    {
        return $this->context->lastServerDisconnect;
    }

    /**
     * {@inheritDoc}
     */
    public function reauthenticate(Session $session, ClientRuntime $runtime): void
    {
        $session = $this->context->getSession($session);
        $options = $this->context->connectOptions ?? $runtime->getSettings()->getMqtt5Options();

        if ($options === null || $options->authenticationMethod === null) {
            throw new ConfigurationInvalidException(
                'Re-authentication requires an authentication method configured in the CONNECT options.'
            );
        }

        $method = $options->authenticationMethod;

        try {
            $initialData = $this->context->authenticationHandler !== null
                ? $this->negotiator->invokeAuthenticationHandler(
                    method: $method,
                    serverData: null,
                    reasonCode: ReasonCode::REAUTHENTICATE,
                    reauthentication: true,
                    round: 0,
                    reasonString: null,
                    userProperties: []
                )
                : $options->authenticationData;

            $encoded = $this->gateway->encodeOutboundPacket(
                session: $session,
                packet: new AuthPacket(ReasonCode::REAUTHENTICATE, $method, $initialData)
            );
        } catch (ProtocolViolationException $e) {
            $this->sendReauthenticationFailureDisconnect($session, $runtime, ReasonCode::PROTOCOL_ERROR);

            throw $e;
        } catch (EnhancedAuthenticationException $e) {
            $this->sendReauthenticationFailureDisconnect($session, $runtime, ReasonCode::NOT_AUTHORIZED);

            throw $e;
        }

        $runtime->writeToSocket($encoded);

        $settings  = $runtime->getSettings();
        $startedAt = $runtime->now();
        $rounds    = 0;

        while (true) {
            $packet = $this->gateway->readNextPacket(
                runtime: $runtime,
                settings: $settings,
                startedAt: $startedAt,
                maximumPacketSize: $this->gateway->maximumInboundPacketSize($runtime)
            );

            if ($packet instanceof AuthPacket) {
                try {
                    if ($this->handleReauthenticationAuthPacket($session, $runtime, $packet, $options, $method, $rounds)) {
                        return;
                    }
                } catch (ProtocolViolationException $e) {
                    $this->sendReauthenticationFailureDisconnect($session, $runtime, ReasonCode::PROTOCOL_ERROR);

                    throw $e;
                } catch (EnhancedAuthenticationException $e) {
                    $this->sendReauthenticationFailureDisconnect($session, $runtime, ReasonCode::NOT_AUTHORIZED);

                    throw $e;
                }

                continue;
            }

            if ($packet instanceof DisconnectPacket) {
                $serverDisconnect = $this->negotiator->buildServerDisconnect($packet);

                $this->context->lastServerDisconnect = $serverDisconnect;
                $this->negotiator->logServerDisconnect(runtime: $runtime, disconnect: $serverDisconnect, when: 'during re-authentication');

                $session->markDisconnected();
                $runtime->closeTransport();

                throw new EnhancedAuthenticationException(sprintf(
                    'The broker closed the connection during re-authentication with reason code [%s].',
                    $serverDisconnect->reasonCode->name
                ));
            }

            if ($packet instanceof ConnAckPacket) {
                $this->gateway->failWithDisconnect(
                    session: $session,
                    runtime: $runtime,
                    reasonCode: ReasonCode::PROTOCOL_ERROR,
                    message: 'The broker must not send a CONNACK packet during re-authentication'
                );
            }

            $this->inbound->handleConnectedPacket($session, $runtime, $packet);

            if (!$runtime->isConnected()) {
                throw new EnhancedAuthenticationException('The connection was closed while re-authenticating.');
            }
        }
    }

    /**
     * Processes one broker AUTH packet during a re-authentication exchange.
     *
     * Returns true when the broker confirmed successful re-authentication and false
     * when a continuation AUTH response was sent.
     *
     * @throws ProtocolViolationException
     * @throws EnhancedAuthenticationException
     */
    private function handleReauthenticationAuthPacket(
        Mqtt5Session $session,
        ClientRuntime $runtime,
        AuthPacket $packet,
        Mqtt5ConnectionOptions $options,
        string $method,
        int &$rounds,
    ): bool
    {
        if ($options->requestProblemInformation === false
            && ($packet->reasonString !== null || $packet->userProperties !== [])
        ) {
            throw new ProtocolViolationException(
                'The broker sent Reason String or User Properties on AUTH although Request Problem Information was zero.'
            );
        }

        if ($packet->authenticationMethod !== $method) {
            throw new ProtocolViolationException(
                'The AUTH authentication method is missing or does not match the method used for the connection'
            );
        }

        if ($packet->reasonCode === ReasonCode::SUCCESS) {
            return true;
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

        $responseData = $this->negotiator->invokeAuthenticationHandler(
            method: $method,
            serverData: $packet->authenticationData,
            reasonCode: $packet->reasonCode,
            reauthentication: true,
            round: $rounds,
            reasonString: $packet->reasonString,
            userProperties: $packet->userProperties
        );

        $response = new AuthPacket(ReasonCode::CONTINUE_AUTHENTICATION, $method, $responseData);

        $runtime->writeToSocket($this->gateway->encodeOutboundPacket($session, $response));

        return false;
    }

    /**
     * Sends a best-effort DISCONNECT before the client closes a failed re-authentication.
     */
    private function sendReauthenticationFailureDisconnect(
        Mqtt5Session $session,
        ClientRuntime $runtime,
        ReasonCode $reasonCode,
    ): void
    {
        try {
            $runtime->writeToSocket($this->gateway->encodeOutboundPacket($session, new DisconnectPacket($reasonCode)));
        } catch (\Throwable) {
            // The connection may already be unusable; the re-authentication failure still closes it.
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
        $this->negotiator->validateConnectionConfiguration($settings, $options);

        $this->context->repository           = $repository;
        $this->context->connectOptions       = $options;
        $this->context->lastServerDisconnect = null;
        $this->outbound->resetQueue();
        $this->context->negotiatedSessionExpiryInterval = null;

        if ($options->cleanStart) {
            $this->settlePendingHandles('The session was reset by a clean start.');
            $this->subscriptions->resetPendingOperations();
        }

        $this->subscriptions->loadKnownSubscriptionIdentifiers($repository);

        if ($options->will !== null
            && $options->will->willDelayInterval > 0
            && $options->sessionExpiryInterval === 0
        ) {
            $runtime->getLogger()->debug(
                'The will delay interval is ignored by the broker because the session expiry interval is zero.'
            );
        }

        $connectPacket = $this->negotiator->buildConnectPacket($settings, $options);
        $session       = new Mqtt5Session();
        $session->setInboundTopicAliasMaximum($options->topicAliasMaximum);
        $session->setInboundReceiveMaximum($options->receiveMaximum);

        $this->context->session = $session;

        $runtime->getReceiveBuffer()->replace('');

        try {
            $runtime->writeToSocket($this->context->codec->encode($connectPacket));
        } catch (DataTransferException $e) {
            throw new ConnectingToBrokerFailedException(
                code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED,
                error: 'A connection could not be established due to data transfer issues while sending CONNECT.',
                connectionErrorCode: null,
                connectionErrorMessage: $e->getMessage()
            );
        }

        try {
            $connAck = $this->negotiator->performHandshake($runtime, $settings, $options, $connectPacket);
        } catch (DataTransferException $e) {
            throw new ConnectingToBrokerFailedException(
                code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED,
                error: 'A connection could not be established due to data transfer issues while waiting for CONNACK.',
                connectionErrorCode: null,
                connectionErrorMessage: $e->getMessage()
            );
        }

        $connectionInfo = $this->negotiator->buildConnectionInfo($connAck);

        if ($connectionInfo->assignedClientIdentifier !== null) {
            $this->context->clientId = $connectionInfo->assignedClientIdentifier;
        }

        $session->setConnectionInfo($connectionInfo);
        $session->markConnected();

        $negotiatedInterval                             = $connectionInfo->sessionExpiryInterval ?? $options->sessionExpiryInterval;
        $this->context->negotiatedSessionExpiryInterval = $negotiatedInterval;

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

        $isReconnect = $this->context->hasConnectedBefore;

        if ($connAck->sessionPresent) {
            foreach ($repository->getSubscriptions() as $subscription) {
                if (!$repository->isSubscriptionProvisional($subscription->topicFilter)) {
                    $this->subscriptions->markVerifiedFilter($subscription->topicFilter);
                }
            }

            $this->outbound->replayPendingOutgoingMessages($session, $runtime, $repository);
        } else {
            // MQTT 5 requires a client to discard all session-scoped state when the broker
            // reports Session Present 0. Keeping pending QoS operations or handles from a
            // discarded session can replay old packets with reused packet identifiers.
            $this->discardSessionScopedState($repository);

            if ($isReconnect || $repository->countSubscriptions() > 0) {
                $this->subscriptions->restoreSubscriptionsAfterSessionLoss($session, $runtime, $repository);
            }
        }

        $this->context->hasConnectedBefore = true;

        return $session;
    }

    /**
     * {@inheritDoc}
     */
    public function disconnect(Session $session, ClientRuntime $runtime, ?DisconnectOptions $options = null): void
    {
        $connectOptions = $this->context->connectOptions ?? $runtime->getSettings()->getMqtt5Options();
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

        $runtime->writeToSocket($this->gateway->encodeOutboundPacket($this->context->getSession($session), $packet));

        $repository = $this->context->repository;
        $interval   = $options?->sessionExpiryInterval
            ?? $this->context->negotiatedSessionExpiryInterval
            ?? $connectOptions?->sessionExpiryInterval
            ?? 0;

        $this->negotiator->persistSessionExpiryAfterDisconnect($runtime, $interval);

        if ($interval === 0 && $repository !== null) {
            $repository->discardSessionState(true);
            $this->subscriptions->clearVerifiedFilters();
        }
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
        return $this->outbound->publish($session, $runtime, $topic, $message, $qualityOfService, $retain, $options);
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
        return $this->subscriptions->subscribe($session, $runtime, $options);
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
        return $this->subscriptions->unsubscribe($session, $runtime, $options);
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
            $interval = $this->context->negotiatedSessionExpiryInterval
                ?? $this->context->connectOptions?->sessionExpiryInterval
                ?? 0;
            $this->negotiator->persistSessionExpiryAfterDisconnect($runtime, $interval);

            $this->context->getSession($session)->markDisconnected();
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
        $session                  = $this->context->getSession($session);
        $maximumInboundPacketSize = $this->gateway->maximumInboundPacketSize($runtime);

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

            $this->gateway->assertBufferedInboundPacketSize($runtime, $maximumInboundPacketSize, $session);

            $session = $this->context->getSession($session);

            if (strlen($chunk) < ClientRuntime::SOCKET_READ_BUFFER_SIZE) {
                break;
            }
        }

        if ($runtime->getReceiveBuffer()->length() > 0) {
            $this->inbound->processBuffer($session, $runtime);
        }

        if (!$runtime->isConnected()) {
            return;
        }

        $session = $this->context->getSession($session);

        $this->outbound->expireQueuedPublishes($session, $runtime);
        $this->outbound->flushPendingOutgoingMessages($this->context->getSession($session), $runtime);

        if (!$runtime->isConnected()) {
            return;
        }

        $runtime->handlePingTimeout();

        if (!$runtime->isConnected()) {
            return;
        }

        if ($runtime->getPingTimer()->shouldSendPing()) {
            $encoded = $this->gateway->encodeOutboundPacket($this->context->getSession($session), new PingReqPacket());
            $runtime->writeToSocketWithAutoReconnect($encoded);
            $runtime->getPingTimer()->expectPingResponse();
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
        $pendingUnsubscribeFilters = $this->subscriptions->pendingUnsubscribeFiltersToDiscard($repository);

        // Durable state is discarded atomically before runtime handles are settled.
        $repository->discardSessionState(true, $pendingUnsubscribeFilters);

        $this->settlePendingHandles('The session was not resumed by the broker. The pending operation was discarded.');

        $this->outbound->resetQueue();
        $this->subscriptions->resetPendingOperations();
        $this->subscriptions->loadKnownSubscriptionIdentifiers($repository);
    }

    /**
     * Settles all runtime acknowledgement handles and clears driver operation bookkeeping.
     *
     * @param string $message
     */
    private function settlePendingHandles(string $message): void
    {
        $this->outbound->settlePendingPublishHandles($message);
        $this->subscriptions->settlePendingSubscriptionHandles($message);
    }
}
