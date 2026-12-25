<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol;

use PhpMqtt\Client\AcknowledgementHandle;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Contracts\Repository;
use PhpMqtt\Client\DisconnectOptions;
use PhpMqtt\Client\Exceptions\ConfigurationInvalidException;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\Exceptions\MqttClientException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\Runtime\ClientRuntime;
use PhpMqtt\Client\ServerDisconnect;
use PhpMqtt\Client\SubscribeOptions;
use PhpMqtt\Client\UnsubscribeOptions;

/**
 * Internal seam for the MQTT 5 protocol state machine.
 *
 * The public {@see \PhpMqtt\Client\Mqtt5Client} owns the shared {@see ClientRuntime}
 * and delegates protocol behavior to an implementation of this interface. The driver
 * works on an already opened transport, uses a {@see PacketCodec} for wire encoding and
 * decoding, owns a {@see Session} per connection and reports asynchronous broker
 * acknowledgements through {@see AcknowledgementHandle} instances instead of blocking
 * the synchronous loop.
 *
 * This interface is internal and may evolve while MQTT 5 protocol behavior is implemented.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol
 */
interface ProtocolDriver
{
    /**
     * Performs the MQTT 5 connection handshake on the already opened transport and returns
     * the active session with negotiated connection information.
     *
     * @throws ConfigurationInvalidException
     * @throws ConnectingToBrokerFailedException
     * @throws DataTransferException
     * @throws InvalidMessageException
     * @throws ProtocolViolationException
     */
    public function connect(
        ClientRuntime $runtime,
        Repository $repository,
        ConnectionSettings $settings,
        Mqtt5ConnectionOptions $options,
    ): Session;

    /**
     * Sends a DISCONNECT packet, optionally carrying reason code and session expiry options.
     *
     * @throws DataTransferException
     */
    public function disconnect(Session $session, ClientRuntime $runtime, ?DisconnectOptions $options = null): void;

    /**
     * Publishes a message and returns a handle that is settled on the matching broker
     * acknowledgement, or null for QoS 0 messages which have no acknowledgement.
     *
     * @throws DataTransferException
     * @throws ProtocolViolationException
     */
    public function publish(
        Session $session,
        ClientRuntime $runtime,
        string $topic,
        string $message,
        int $qualityOfService,
        bool $retain,
        ?PublishOptions $options = null,
    ): ?AcknowledgementHandle;

    /**
     * Sends a SUBSCRIBE packet for all subscriptions in the given options and returns a
     * handle that is settled with the SUBACK result.
     *
     * @throws DataTransferException
     * @throws ProtocolViolationException
     */
    public function subscribe(
        Session $session,
        ClientRuntime $runtime,
        SubscribeOptions $options,
    ): ?AcknowledgementHandle;

    /**
     * Sends an UNSUBSCRIBE packet for the given options and returns a handle that is
     * settled with the UNSUBACK result.
     *
     * @throws DataTransferException
     * @throws ProtocolViolationException
     */
    public function unsubscribe(
        Session $session,
        ClientRuntime $runtime,
        UnsubscribeOptions $options,
    ): ?AcknowledgementHandle;

    /**
     * Performs one iteration of the MQTT 5 protocol loop, processing incoming packets,
     * flow control and acknowledgements through the shared runtime.
     *
     * @throws DataTransferException
     * @throws InvalidMessageException
     * @throws MqttClientException
     * @throws ProtocolViolationException
     */
    public function loopOnce(
        Session $session,
        ClientRuntime $runtime,
        float $loopStartedAt,
        bool $allowSleep = false,
        int $sleepMicroseconds = 100000,
    ): void;

    /**
     * Registers the handler invoked for enhanced MQTT 5 authentication challenges.
     *
     * The handler receives an {@see \PhpMqtt\Client\AuthenticationChallenge} and returns
     * binary authentication data for the next AUTH packet, or null to omit authentication data.
     */
    public function setAuthenticationHandler(?callable $handler): void;

    /**
     * Performs an enhanced authentication re-authentication exchange on an established connection.
     *
     * @throws DataTransferException
     * @throws \PhpMqtt\Client\Exceptions\EnhancedAuthenticationException
     * @throws InvalidMessageException
     * @throws ProtocolViolationException
     */
    public function reauthenticate(Session $session, ClientRuntime $runtime): void;

    /**
     * Returns the last DISCONNECT packet received from the broker, if any.
     */
    public function getLastServerDisconnect(): ?ServerDisconnect;
}
