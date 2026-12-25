<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\AcknowledgementHandle;
use PhpMqtt\Client\AcknowledgementResult;
use PhpMqtt\Client\ConnectionInfo;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Contracts\Repository;
use PhpMqtt\Client\DisconnectOptions;
use PhpMqtt\Client\Exceptions\ConfigurationInvalidException;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\Exceptions\NotImplementedException;
use PhpMqtt\Client\Exceptions\PendingMessageAlreadyExistsException;
use PhpMqtt\Client\Exceptions\PendingMessageNotFoundException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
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
use PhpMqtt\Client\SubscribeOptions;
use PhpMqtt\Client\WillOptions;

/**
 * MQTT 5 protocol driver.
 *
 * Implements the MQTT 5 CONNECT/CONNACK connection handshake, negotiated
 * connection state, publishing with QoS 0/1/2 acknowledgement flows,
 * negative acknowledgements, QoS 2 pending state and reconnect replay from
 * logical pending state. Subscribing and unsubscribing are added in later
 * protocol implementation steps and currently fail explicitly.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class Mqtt5ProtocolDriver implements ProtocolDriver
{
    private PacketCodec $codec;

    private ?Repository $repository = null;

    /** @var array<int, AcknowledgementHandle> */
    private array $pendingPublishHandles = [];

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
        $this->codec = $codec ?? new Mqtt5PacketCodec();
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

        $this->repository = $repository;

        $connectPacket = $this->buildConnectPacket($settings, $options);
        $session       = new Mqtt5Session();

        $runtime->setBuffer('');

        try {
            $runtime->writeToSocket($this->codec->encode($connectPacket));
        } catch (DataTransferException $e) {
            throw new ConnectingToBrokerFailedException(
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED,
                'A connection could not be established due to data transfer issues while sending CONNECT.',
                null,
                $e->getMessage()
            );
        }

        try {
            $connAck = $this->performHandshake($runtime, $settings, $options, $connectPacket);
        } catch (DataTransferException $e) {
            throw new ConnectingToBrokerFailedException(
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED,
                'A connection could not be established due to data transfer issues while waiting for CONNACK.',
                null,
                $e->getMessage()
            );
        }

        $connectionInfo = $this->buildConnectionInfo($connAck);

        $session->setConnectionInfo($connectionInfo);
        $session->markConnected();

        $runtime->setConnectionKeepAliveInterval($connectionInfo->serverKeepAlive);

        $this->replayPendingOutgoingMessages($runtime, $repository);

        return $session;
    }

    /**
     * {@inheritDoc}
     */
    public function disconnect(Session $session, ClientRuntime $runtime, ?DisconnectOptions $options = null): void
    {
        $connectOptions = $runtime->getSettings()->getMqtt5Options();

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
            $options?->reasonCode ?? ReasonCode::SUCCESS,
            $options?->sessionExpiryInterval,
            $options?->reasonString,
            $options?->userProperties ?? []
        );

        $runtime->writeToSocket($this->codec->encode($packet));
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

        $packetId = null;
        $handle   = null;

        if ($qualityOfService > 0) {
            $packetId = $repository->newMessageId();

            $pendingMessage = new PublishedMessage($packetId, $topic, $message, $qualityOfService, $retain, $options);
            $pendingMessage->setLastSentAt($runtime->currentDateTime());
            $repository->addPendingOutgoingMessage($pendingMessage);

            $handle = new AcknowledgementHandle(
                $packetId,
                $qualityOfService === 1 ? MessageType::PUBLISH_ACKNOWLEDGEMENT : MessageType::PUBLISH_COMPLETE
            );

            $this->pendingPublishHandles[$packetId] = $handle;
        }

        if (($client = $runtime->getClient()) !== null) {
            $runtime->runPublishEventHandlers($client, $topic, $message, $packetId, $qualityOfService, $retain);
        }

        $packet = new PublishPacket(
            $topic,
            $message,
            $qualityOfService,
            false,
            $retain,
            $packetId,
            $this->buildPublishProperties($options)
        );

        $this->writePublishPacket($runtime, $packet);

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
        throw new NotImplementedException('Subscribing to MQTT 5 topics is not implemented yet.');
    }

    /**
     * {@inheritDoc}
     */
    public function unsubscribe(
        Session $session,
        ClientRuntime $runtime,
        array $topicFilters,
    ): ?AcknowledgementHandle
    {
        throw new NotImplementedException('Unsubscribing from MQTT 5 topics is not implemented yet.');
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
        $received = $runtime->readAllAvailableDataFromSocket(true);

        if ($received !== '') {
            $runtime->appendToBuffer($received);
        }

        if ($runtime->bufferLength() > 0) {
            $this->processBuffer($session, $runtime);
        } elseif ($allowSleep) {
            $runtime->sleepMicroseconds($sleepMicroseconds);
        }

        if (!$runtime->isConnected()) {
            return;
        }

        $runtime->handlePingTimeout();

        if (!$runtime->isConnected()) {
            return;
        }

        if ($runtime->shouldSendPing()) {
            $runtime->writeToSocketWithAutoReconnect($this->codec->encode(new PingReqPacket()));
            $runtime->expectPingResponse();
        }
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
     * Builds the typed CONNECT packet from the immutable settings and options.
     */
    private function buildConnectPacket(ConnectionSettings $settings, Mqtt5ConnectionOptions $options): ConnectPacket
    {
        $connectProperties = new ConnectProperties(
            $options->sessionExpiryInterval,
            $options->receiveMaximum,
            $options->maximumPacketSize,
            $options->topicAliasMaximum,
            $options->requestResponseInformation,
            $options->requestProblemInformation,
            $options->userProperties,
            $options->authenticationMethod,
            $options->authenticationData
        );

        return new ConnectPacket(
            $this->clientId,
            $options->cleanStart,
            $settings->getKeepAliveInterval(),
            $connectProperties,
            $this->buildWillMessage($settings, $options),
            $settings->getUsername(),
            $settings->getPassword()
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
            (string) $settings->getLastWillTopic(),
            (string) $settings->getLastWillMessage(),
            $settings->getLastWillQualityOfService(),
            $settings->shouldRetainLastWill()
        );
    }

    /**
     * Maps MQTT 5 will options to a typed will message.
     */
    private function buildWillMessageFromOptions(WillOptions $will): WillMessage
    {
        return new WillMessage(
            $will->topic,
            $will->payload,
            $will->qualityOfService,
            $will->retain,
            new WillProperties(
                $will->willDelayInterval,
                $will->payloadFormatIndicator,
                $will->messageExpiryInterval,
                $will->contentType,
                $will->responseTopic,
                $will->correlationData,
                $will->userProperties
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
        $handshake = new ConnectionHandshake($connectPacket->clientId, $options);
        $startedAt = $runtime->now();

        while (!$handshake->getState()->isTerminal()) {
            $packet = $this->readNextPacket($runtime, $settings, $startedAt);

            $handshake->accept($packet);

            if ($packet instanceof AuthPacket) {
                throw new NotImplementedException(
                    'Enhanced MQTT 5 authentication (AUTH exchange) is not implemented yet.'
                );
            }

            if ($packet instanceof DisconnectPacket) {
                $this->throwDisconnectFailure($packet);
            }
        }

        $connAck = $handshake->getConnAck();

        if ($connAck === null) {
            throw new ConnectingToBrokerFailedException(
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED,
                'The MQTT 5 connection handshake ended without a CONNACK packet.'
            );
        }

        if ($connAck->reasonCode->isError()) {
            $this->throwConnAckFailure($connAck);
        }

        return $connAck;
    }

    /**
     * Reads and decodes the next complete packet during the handshake.
     *
     * @throws ConnectingToBrokerFailedException
     */
    private function readNextPacket(ClientRuntime $runtime, ConnectionSettings $settings, float $startedAt): Packet
    {
        while (true) {
            $packet        = null;
            $requiredBytes = -1;

            if ($this->codec->tryDecode($runtime->getBuffer(), $packet, $requiredBytes)) {
                $runtime->consumeBuffer($requiredBytes);

                /** @var Packet $packet */
                return $packet;
            }

            if ($runtime->now() - $startedAt > $settings->getConnectTimeout()) {
                throw new ConnectingToBrokerFailedException(
                    ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_BROKER_UNAVAILABLE,
                    'The broker did not acknowledge the connection attempt within the configured connection timeout period.'
                );
            }

            $bytesToRead = $requiredBytes > 0
                ? max(1, $requiredBytes - $runtime->bufferLength())
                : 1;

            $chunk = $runtime->readFromSocket($bytesToRead);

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
            $connAck->sessionPresent,
            $connAck->reasonCode,
            $properties->assignedClientIdentifier,
            $properties->serverKeepAlive,
            $properties->receiveMaximum ?? 65535,
            $properties->maximumPacketSize ?? 268_435_455,
            $properties->maximumQos ?? 2,
            $properties->retainAvailable ?? true,
            $properties->topicAliasMaximum ?? 0,
            $properties->wildcardSubscriptionAvailable ?? true,
            $properties->subscriptionIdentifiersAvailable ?? true,
            $properties->sharedSubscriptionAvailable ?? true,
            $properties->sessionExpiryInterval,
            $properties->responseInformation,
            $properties->serverReference,
            $properties->authenticationMethod,
            $properties->authenticationData,
            $properties->reasonString,
            $properties->userProperties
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
            $this->mapReasonCodeToConnectionError($reasonCode),
            $message,
            sprintf('0x%02X', $reasonCode->value),
            $reasonText ?? $message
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
            $this->mapReasonCodeToConnectionError($reasonCode),
            $message,
            sprintf('0x%02X', $reasonCode->value),
            $reasonText ?? $message
        );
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
    private function buildPublishProperties(?PublishOptions $options): PublishProperties
    {
        if ($options === null) {
            return new PublishProperties();
        }

        return new PublishProperties(
            $options->payloadFormatIndicator,
            $options->messageExpiryInterval,
            $options->contentType,
            $options->responseTopic,
            $options->correlationData,
            $options->userProperties,
            $options->topicAlias
        );
    }

    /**
     * Writes a PUBLISH packet, rebuilding or replaying pending state on reconnect.
     *
     * @throws DataTransferException
     */
    private function writePublishPacket(ClientRuntime $runtime, PublishPacket $packet): void
    {
        try {
            $runtime->writeToSocket($this->codec->encode($packet));
        } catch (DataTransferException $e) {
            if (!$runtime->getSettings()->shouldReconnectAutomatically()) {
                throw $e;
            }

            try {
                $runtime->reconnect();
            } catch (ConnectingToBrokerFailedException) {
                throw $e;
            }

            // QoS 1/2 messages were replayed from logical pending state while connecting.
            // QoS 0 messages have no pending state, so send the freshly encoded packet once.
            if ($packet->qualityOfService === 0) {
                $runtime->writeToSocket($this->codec->encode($packet));
            }
        }
    }

    /**
     * Replays pending outgoing messages from logical repository state after connecting.
     *
     * QoS 2 messages which already received PUBREC are replayed as PUBREL, all other
     * QoS 1/2 messages are encoded again as duplicate PUBLISH packets.
     *
     * @throws DataTransferException
     */
    private function replayPendingOutgoingMessages(ClientRuntime $runtime, Repository $repository): void
    {
        foreach ($repository->getPendingOutgoingMessagesLastSentBefore(null) as $pendingMessage) {
            if (!$pendingMessage instanceof PublishedMessage) {
                continue;
            }

            if ($pendingMessage->getQualityOfServiceLevel() === 2 && $pendingMessage->hasBeenReceived()) {
                $runtime->writeToSocket($this->codec->encode(new PubRelPacket($pendingMessage->getMessageId())));
            } else {
                $packet = new PublishPacket(
                    $pendingMessage->getTopicName(),
                    $pendingMessage->getMessage(),
                    $pendingMessage->getQualityOfServiceLevel(),
                    true,
                    $pendingMessage->wantsToBeRetained(),
                    $pendingMessage->getMessageId(),
                    $this->buildPublishProperties($pendingMessage->getPublishOptions())
                );

                $runtime->writeToSocket($this->codec->encode($packet));
            }

            $pendingMessage->setLastSentAt($runtime->currentDateTime());
            $pendingMessage->incrementSendingAttempts();
        }
    }

    /**
     * Writes a PUBREL packet. On reconnect the pending QoS 2 message state causes PUBREL replay.
     *
     * @throws DataTransferException
     */
    private function writePubRelPacket(ClientRuntime $runtime, int $packetId): void
    {
        try {
            $runtime->writeToSocket($this->codec->encode(new PubRelPacket($packetId)));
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
     * Handles an incoming PUBACK for an outgoing QoS 1 PUBLISH.
     */
    private function handlePubAck(PubAckPacket $packet): void
    {
        $repository = $this->getRepository();
        $pending    = $repository->getPendingOutgoingMessage($packet->packetId);

        if (!$pending instanceof PublishedMessage || $pending->getQualityOfServiceLevel() !== 1) {
            return;
        }

        $repository->removePendingOutgoingMessage($packet->packetId);
        $this->settlePublishHandle($packet->packetId, $this->buildAcknowledgementResult($packet));
    }

    /**
     * Handles an incoming PUBREC for an outgoing QoS 2 PUBLISH.
     *
     * @throws DataTransferException
     */
    private function handlePubRec(ClientRuntime $runtime, PubRecPacket $packet): void
    {
        $repository = $this->getRepository();
        $pending    = $repository->getPendingOutgoingMessage($packet->packetId);

        if (!$pending instanceof PublishedMessage || $pending->getQualityOfServiceLevel() !== 2) {
            return;
        }

        if ($packet->reasonCode->isError()) {
            $repository->removePendingOutgoingMessage($packet->packetId);
            $this->settlePublishHandle($packet->packetId, $this->buildAcknowledgementResult($packet));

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
    private function handlePubComp(PubCompPacket $packet): void
    {
        $repository = $this->getRepository();
        $pending    = $repository->getPendingOutgoingMessage($packet->packetId);

        if (!$pending instanceof PublishedMessage || $pending->getQualityOfServiceLevel() !== 2) {
            return;
        }

        $repository->removePendingOutgoingMessage($packet->packetId);
        $this->settlePublishHandle($packet->packetId, $this->buildAcknowledgementResult($packet));
    }

    /**
     * Handles an incoming PUBLISH packet including its QoS acknowledgement flow.
     *
     * @throws DataTransferException
     */
    private function handleIncomingPublish(ClientRuntime $runtime, PublishPacket $packet): void
    {
        $message = new ReceivedMessage(
            $packet->topic,
            $packet->payload,
            $packet->qualityOfService,
            $packet->duplicate,
            $packet->retain,
            $packet->packetId,
            $packet->properties
        );

        if ($packet->qualityOfService === 2) {
            try {
                $this->getRepository()->addPendingIncomingMessage(
                    new PendingIncomingPublish((int) $packet->packetId, $message)
                );
            } catch (PendingMessageAlreadyExistsException) {
                // A duplicate QoS 2 PUBLISH is acknowledged again without replacing stored state.
            }

            $runtime->writeToSocket($this->codec->encode(new PubRecPacket((int) $packet->packetId, ReasonCode::SUCCESS)));

            return;
        }

        $this->deliverIncomingMessage($runtime, $message);

        if ($packet->qualityOfService === 1) {
            $runtime->writeToSocket($this->codec->encode(new PubAckPacket((int) $packet->packetId, ReasonCode::SUCCESS)));
        }
    }

    /**
     * Handles an incoming PUBREL packet and completes the inbound QoS 2 flow.
     *
     * @throws DataTransferException
     */
    private function handlePubRel(ClientRuntime $runtime, PubRelPacket $packet): void
    {
        $repository = $this->getRepository();
        $pending    = $repository->getPendingIncomingMessage($packet->packetId);
        $reasonCode = ReasonCode::PACKET_IDENTIFIER_NOT_FOUND;

        if ($pending instanceof PendingIncomingPublish) {
            $this->deliverIncomingMessage($runtime, $pending->getMessage());
            $repository->removePendingIncomingMessage($packet->packetId);
            $reasonCode = ReasonCode::SUCCESS;
        }

        $runtime->writeToSocket($this->codec->encode(new PubCompPacket($packet->packetId, $reasonCode)));
    }

    /**
     * Delivers a received message to matching subscriptions and message received hooks.
     */
    private function deliverIncomingMessage(ClientRuntime $runtime, ReceivedMessage $message): void
    {
        foreach ($this->getRepository()->getSubscriptionsMatchingTopic($message->topic) as $subscriber) {
            if ($subscriber->getCallback() === null) {
                continue;
            }

            try {
                call_user_func(
                    $subscriber->getCallback(),
                    $message->topic,
                    $message->payload,
                    $message->retain,
                    $subscriber->getMatchedWildcards($message->topic)
                );
            } catch (\Throwable) {
                // Subscriber exceptions must not prevent acknowledgement of an incoming publish.
            }
        }

        if (($client = $runtime->getClient()) !== null) {
            $runtime->runMessageReceivedEventHandlers(
                $client,
                $message->topic,
                $message->payload,
                $message->qualityOfService,
                $message->retain
            );
        }
    }

    /**
     * Builds the public acknowledgement result from an acknowledgement packet.
     */
    private function buildAcknowledgementResult(AcknowledgementPacket $packet): AcknowledgementResult
    {
        return new AcknowledgementResult(
            $packet->reasonCode,
            $packet->reasonString,
            $packet->userProperties,
            $packet->packetId
        );
    }

    /**
     * Settles and forgets the acknowledgement handle belonging to the given packet identifier.
     */
    private function settlePublishHandle(int $packetId, AcknowledgementResult $result): void
    {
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
    private function processBuffer(Session $session, ClientRuntime $runtime): void
    {
        while (true) {
            $packet        = null;
            $requiredBytes = -1;

            if (!$this->codec->tryDecode($runtime->getBuffer(), $packet, $requiredBytes)) {
                return;
            }

            $runtime->consumeBuffer($requiredBytes);

            /** @var Packet $packet */
            $this->handleConnectedPacket($session, $runtime, $packet);
        }
    }

    /**
     * Handles one packet received after the connection handshake completed.
     *
     * @throws DataTransferException
     * @throws ProtocolViolationException
     */
    private function handleConnectedPacket(Session $session, ClientRuntime $runtime, Packet $packet): void
    {
        if ($packet instanceof PublishPacket) {
            $this->handleIncomingPublish($runtime, $packet);

            return;
        }

        if ($packet instanceof PubAckPacket) {
            $this->handlePubAck($packet);

            return;
        }

        if ($packet instanceof PubRecPacket) {
            $this->handlePubRec($runtime, $packet);

            return;
        }

        if ($packet instanceof PubRelPacket) {
            $this->handlePubRel($runtime, $packet);

            return;
        }

        if ($packet instanceof PubCompPacket) {
            $this->handlePubComp($packet);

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
            $session->markDisconnected();
            $runtime->closeTransport();

            return;
        }

        if ($packet instanceof AuthPacket) {
            throw new NotImplementedException('Enhanced MQTT 5 authentication (AUTH exchange) is not implemented yet.');
        }

        if ($packet instanceof ConnAckPacket) {
            throw new ProtocolViolationException('The broker must not send more than one CONNACK packet per connection');
        }

        throw new NotImplementedException(sprintf(
            'Handling %s packets is not implemented yet.',
            $packet->getType()->value
        ));
    }
}
