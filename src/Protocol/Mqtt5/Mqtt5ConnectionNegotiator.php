<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\AuthenticationChallenge;
use PhpMqtt\Client\ConnectionInfo;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\ConfigurationInvalidException;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\Exceptions\EnhancedAuthenticationException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\Persistence\UtcTime;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\Runtime\ClientRuntime;
use PhpMqtt\Client\ServerDisconnect;
use PhpMqtt\Client\UserProperty;
use PhpMqtt\Client\WillOptions;

/**
 * Connection handshake, enhanced authentication and server disconnect handling for MQTT 5.
 *
 * Builds the CONNECT packet, negotiates connection information from CONNACK,
 * performs bounded enhanced authentication rounds and exposes broker-initiated
 * disconnects without following server references automatically.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class Mqtt5ConnectionNegotiator
{
    /**
     * Creates a new connection negotiator.
     */
    public function __construct(
        private Mqtt5DriverContext $context,
        private Mqtt5PacketGateway $gateway,
    )
    {
    }

    /**
     * Validates the connection configuration before a CONNECT packet is sent.
     *
     * @throws ConfigurationInvalidException
     */
    public function validateConnectionConfiguration(ConnectionSettings $settings, Mqtt5ConnectionOptions $options): void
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
    public function hasLocalSessionState(ClientRuntime $runtime): bool
    {
        if ($this->context->hasConnectedBefore && ($this->context->connectOptions?->sessionExpiryInterval ?? 0) > 0) {
            return true;
        }

        $repository = $this->context->getRepository();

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
    public function buildConnectPacket(ConnectionSettings $settings, Mqtt5ConnectionOptions $options): ConnectPacket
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
            clientId: $this->context->clientId,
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
    public function buildWillMessage(ConnectionSettings $settings, Mqtt5ConnectionOptions $options): ?WillMessage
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
    public function buildWillMessageFromOptions(WillOptions $will): WillMessage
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
    public function performHandshake(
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
            $packet = $this->gateway->readNextPacket(
                runtime: $runtime,
                settings: $settings,
                startedAt: $startedAt,
                maximumPacketSize: $options->maximumPacketSize
            );

            if ($packet instanceof DisconnectPacket) {
                $serverDisconnect = $this->buildServerDisconnect($packet);

                $this->context->lastServerDisconnect = $serverDisconnect;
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
     * Builds the immutable negotiated connection information from a successful CONNACK.
     */
    public function buildConnectionInfo(ConnAckPacket $connAck): ConnectionInfo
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
    public function throwConnAckFailure(ConnAckPacket $connAck): void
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
    public function throwDisconnectFailure(DisconnectPacket $disconnect): void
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
    public function respondToAuthenticationChallenge(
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
        $runtime->writeToSocket($this->context->codec->encode($response));
    }

    /**
     * Invokes the configured enhanced authentication handler without logging authentication data.
     *
     * @param UserProperty[] $userProperties
     *
     * @throws EnhancedAuthenticationException
     */
    public function invokeAuthenticationHandler(
        string $method,
        ?string $serverData,
        ReasonCode $reasonCode,
        bool $reauthentication,
        int $round,
        ?string $reasonString,
        array $userProperties,
    ): ?string
    {
        if ($this->context->authenticationHandler === null) {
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
            $data = ($this->context->authenticationHandler)($challenge);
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
    public function buildServerDisconnect(DisconnectPacket $packet): ServerDisconnect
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
    public function logServerDisconnect(ClientRuntime $runtime, ServerDisconnect $disconnect, string $when): void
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
    public function handleServerDisconnect(Mqtt5Session $session, ClientRuntime $runtime, DisconnectPacket $packet): void
    {
        $serverDisconnect = $this->buildServerDisconnect($packet);

        $this->context->lastServerDisconnect = $serverDisconnect;

        $this->logServerDisconnect(runtime: $runtime, disconnect: $serverDisconnect, when: 'after the connection was established');

        $interval = $packet->sessionExpiryInterval
            ?? $this->context->negotiatedSessionExpiryInterval
            ?? $this->context->connectOptions?->sessionExpiryInterval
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
     * Persists the local session-expiry deadline when the network connection ends.
     */
    public function persistSessionExpiryAfterDisconnect(ClientRuntime $runtime, int $interval): void
    {
        $repository = $this->context->repository;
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
     * Maps an MQTT 5 reason code to the matching legacy connection failure code.
     */
    public function mapReasonCodeToConnectionError(ReasonCode $reasonCode): int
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
}
