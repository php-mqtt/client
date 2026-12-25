<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\AcknowledgementHandle;
use PhpMqtt\Client\ConnectionInfo;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Contracts\Repository;
use PhpMqtt\Client\DisconnectOptions;
use PhpMqtt\Client\Exceptions\ConfigurationInvalidException;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\Exceptions\NotImplementedException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\Protocol\Packet;
use PhpMqtt\Client\Protocol\PacketCodec;
use PhpMqtt\Client\Protocol\ProtocolDriver;
use PhpMqtt\Client\Protocol\Session;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\Runtime\ClientRuntime;
use PhpMqtt\Client\SubscribeOptions;
use PhpMqtt\Client\WillOptions;

/**
 * MQTT 5 protocol driver.
 *
 * Implements the MQTT 5 CONNECT/CONNACK connection handshake, negotiated
 * connection state and connection-level packet handling. Publishing,
 * subscribing and acknowledgement handling are added in later protocol
 * implementation steps and currently fail explicitly.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class Mqtt5ProtocolDriver implements ProtocolDriver
{
    private PacketCodec $codec;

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

        if ($options->cleanStart) {
            $repository->reset();
        }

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
        throw new NotImplementedException('Publishing MQTT 5 messages is not implemented yet.');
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
