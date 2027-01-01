<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

use PhpMqtt\Client\Concerns\GeneratesRandomClientIds;
use PhpMqtt\Client\Concerns\OffersHooks;
use PhpMqtt\Client\Concerns\ValidatesConfiguration;
use PhpMqtt\Client\Concerns\ValidatesMqtt5Options;
use PhpMqtt\Client\Contracts\Clock;
use PhpMqtt\Client\Contracts\MqttClient;
use PhpMqtt\Client\Contracts\Repository;
use PhpMqtt\Client\Contracts\Transport;
use PhpMqtt\Client\Contracts\TransportFactory;
use PhpMqtt\Client\Exceptions\ClientNotConnectedToBrokerException;
use PhpMqtt\Client\Exceptions\ConfigurationInvalidException;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\Exceptions\EnhancedAuthenticationException;
use PhpMqtt\Client\Exceptions\MqttClientException;
use PhpMqtt\Client\Exceptions\NotImplementedException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Protocol\Mqtt5\Mqtt5ProtocolDriver;
use PhpMqtt\Client\Protocol\ProtocolDriver;
use PhpMqtt\Client\Protocol\Session;
use PhpMqtt\Client\Persistence\ProtocolFamily;
use PhpMqtt\Client\Persistence\SessionDescriptor;
use PhpMqtt\Client\Persistence\UtcTime;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PhpMqtt\Client\Runtime\ClientRuntime;
use PhpMqtt\Client\Runtime\SystemClock;
use PhpMqtt\Client\Transport\DefaultTransportFactory;
use PhpMqtt\Client\UnsubscribeOptions;
use Psr\Log\LoggerInterface;

/**
 * An MQTT 5 client implementing protocol version 5.0.
 *
 * The protocol state machine is delegated to an injected or default {@see ProtocolDriver}.
 * The default driver implements the MQTT 5 connection handshake (including bounded
 * enhanced authentication and re-authentication), negotiated session state, publishing
 * and acknowledgement flows, subscribing/unsubscribing with MQTT 5 subscription options
 * and reason codes, typed inbound message delivery, client and server DISCONNECT
 * handling, will properties and reconnect session recovery. Server references are
 * exposed but never followed automatically.
 *
 * Protocol-neutral behavior such as transport handling, buffers, timers, hooks and
 * reconnect scheduling is provided by {@see ClientRuntime}.
 *
 * @package PhpMqtt\Client
 */
class Mqtt5Client implements MqttClient
{
    use GeneratesRandomClientIds;
    use OffersHooks;
    use ValidatesConfiguration;
    use ValidatesMqtt5Options;

    private Endpoint $endpoint;
    private string $clientId;
    private Mqtt5ProtocolVersion $protocol;
    private Repository $repository;
    private LoggerInterface $logger;
    private ClientRuntime $runtime;
    private ?ProtocolDriver $driver;
    private ?Session $session            = null;
    private ?int $reconnectSessionExpiry = null;

    /**
     * Constructs a new MQTT 5 client which subsequently supports publishing and subscribing.
     *
     * Notes:
     *   - If no client id is given, a random one is generated.
     *   - If no repository is given, an in-memory repository is created for you.
     *   - If no logger is given, log messages are dropped. Any PSR-3 logger will work.
     *   - A custom Transport or TransportFactory, a custom clock and a protocol driver can be injected for deterministic tests.
     *     When an object implements both Transport and TransportFactory, TransportFactory takes precedence.
     *   - An optional enhanced authentication handler receives {@see AuthenticationChallenge} instances
     *     and returns binary authentication data for AUTH responses. Authentication data is never logged.
     *
     * @param Transport|TransportFactory|null $transport Custom transport or factory. A TransportFactory
     *        takes precedence when an object implements both interfaces; null uses the default factory.
     */
    public function __construct(
        Endpoint $endpoint,
        ?string $clientId = null,
        Mqtt5ProtocolVersion $protocol = Mqtt5ProtocolVersion::MQTT_5_0,
        ?Repository $repository = null,
        ?LoggerInterface $logger = null,
        Transport|TransportFactory|null $transport = null,
        ?Clock $clock = null,
        ?ProtocolDriver $driver = null,
        ?callable $authenticationHandler = null,
    )
    {
        $this->endpoint   = $endpoint;
        $this->clientId   = $clientId ?? $this->generateRandomClientId();
        $this->protocol   = $protocol;
        $this->repository = $repository ?? new MemoryRepository();
        $this->logger     = new Logger($endpoint->getHost(), $endpoint->getPort(), $this->clientId, $logger);
        $this->driver     = $driver ?? new Mqtt5ProtocolDriver($this->clientId);

        if ($authenticationHandler !== null) {
            $this->driver->setAuthenticationHandler($authenticationHandler);
        }

        $clock ??= new SystemClock();

        if ($transport instanceof TransportFactory) {
            $transport = $transport->create($endpoint, $this->logger, $clock);
        }

        $transport ??= (new DefaultTransportFactory())->create($endpoint, $this->logger, $clock);

        $this->runtime = new ClientRuntime($transport, $clock, $this->logger);
        $this->runtime->setClient($this);
        $this->runtime->setReconnectHandler(function (bool $isAutoReconnect): void {
            $this->connectInternal($isAutoReconnect);
        });
        $this->runtime->setConnectionClosedHandler(function (): void {
            $this->recordSessionExpiryOnConnectionClosed();
        });
    }

    /**
     * Persists the local MQTT 5 session-expiry deadline when a live connection ends.
     */
    private function recordSessionExpiryOnConnectionClosed(): void
    {
        $metadata = $this->repository->getSessionMetadata();

        if ($metadata === null
            || $metadata->sessionExpiresAt !== null
            || ($metadata->sessionExpiryInterval ?? 0) <= 0
        ) {
            return;
        }

        $interval  = $metadata->sessionExpiryInterval;
        $expiresAt = UtcTime::now($this->runtime->getClock())
            ->plusSeconds($interval)
            ->toDateTimeImmutable();

        $this->repository->saveSessionMetadata($metadata->withSessionExpiry($interval, $expiresAt));
    }

    /**
     * Returns the shared client runtime.
     */
    protected function getRuntime(): ClientRuntime
    {
        return $this->runtime;
    }

    /**
     * Returns the MQTT 5 protocol version used by this client.
     */
    public function getProtocolVersion(): Mqtt5ProtocolVersion
    {
        return $this->protocol;
    }

    /**
     * Returns the negotiated connection information after a successful CONNACK, if connected.
     */
    public function getConnectionInfo(): ?ConnectionInfo
    {
        if ($this->session === null || !$this->session->isConnected() || !$this->runtime->isConnected()) {
            return null;
        }

        return $this->session->getConnectionInfo();
    }

    /**
     * {@inheritDoc}
     */
    public function connect(?ConnectionSettings $settings = null, bool $useCleanSession = false): void
    {
        if ($this->runtime->isConnected()) {
            $this->runtime->closeTransport();
        }

        $this->session = null;

        $this->logger->debug('Connecting to broker.');

        $settings = $settings ?? new ConnectionSettings();

        $this->ensureEndpointIsValid($this->endpoint);
        $this->ensureConnectionSettingsAreValid($settings);

        $options = $settings->getMqtt5Options();

        if ($options === null) {
            // Only map the legacy clean session flag when no explicit MQTT 5 options were provided.
            $options = new Mqtt5ConnectionOptions(cleanStart: $useCleanSession);
        }

        $settings = $settings->setMqtt5Options($options);

        // A user-requested clean start discards any persisted session state, including pending
        // outgoing messages. Automatic reconnects bypass this path so pending state can be replayed.
        if ($options->cleanStart) {
            $this->repository->reset();
            $this->runtime->getSubscriptionRegistry()->clear();
        }

        $this->runtime->setSettings($settings);

        $this->connectInternal(false);
    }

    /**
     * Connect to the MQTT broker using the configured settings.
     *
     * @throws ConnectingToBrokerFailedException
     */
    protected function connectInternal(bool $isAutoReconnect = false): void
    {
        $this->session = null;

        $driver   = $this->getDriver();
        $runtime  = $this->runtime;
        $settings = $runtime->getSettings();
        $options  = $settings->getMqtt5Options() ?? new Mqtt5ConnectionOptions();

        // Automatic reconnects resume a still-valid session (Clean Start 0) and preserve a
        // session expiry interval overridden by the broker in its previous CONNACK. Manual
        // connects keep the caller's Clean Start request. Server references are never followed.
        if ($isAutoReconnect) {
            $options = $options->forReconnect($this->reconnectSessionExpiry);
        }

        $descriptor = new SessionDescriptor(
            protocolFamily: ProtocolFamily::MQTT5,
            protocolVersion: $this->protocol->value,
            clientId: $this->clientId,
            serverIdentity: $this->buildServerIdentity()
        );

        $metadata = $this->repository->initializeSession($descriptor);

        // A live connection persists no deadline. When a fresh process starts after an abrupt
        // exit, no disconnect handler ran, so approximate the end of the previous connection
        // with its last known connected time plus the negotiated interval. Same-process
        // disconnects persist the exact deadline through the runtime closed-connection handler.
        if ($metadata->sessionExpiresAt === null
            && ($metadata->sessionExpiryInterval ?? 0) > 0
            && $metadata->lastConnectedAt !== null
        ) {
            $metadata = $metadata->withSessionExpiry(
                $metadata->sessionExpiryInterval,
                UtcTime::fromDateTimeImmutable($metadata->lastConnectedAt)
                    ->plusSeconds($metadata->sessionExpiryInterval)
                    ->toDateTimeImmutable()
            );
            $this->repository->saveSessionMetadata($metadata);
        }

        // Local session expiry reconciliation: an expired or ended (interval 0) session discards
        // wire state while keeping local desired subscriptions, and forces a clean start.
        $now          = UtcTime::now($runtime->getClock());
        $sessionEnded = ($metadata->sessionExpiresAt !== null
                && UtcTime::fromDateTimeImmutable($metadata->sessionExpiresAt)->isAtOrBefore($now))
            || ($metadata->sessionExpiryInterval === 0 && $metadata->lastConnectedAt !== null);

        if ($sessionEnded) {
            $this->repository->discardSessionState(true);
            $options = $options->withCleanStart(true);
        }

        $runtime->openTransport();

        try {
            $session = $driver->connect($runtime, $this->repository, $settings, $options);
        } catch (\Throwable $e) {
            $runtime->closeTransport();

            throw $e;
        }

        $this->session                = $session;
        $this->reconnectSessionExpiry = $session->getConnectionInfo()?->sessionExpiryInterval ?? $options->sessionExpiryInterval;

        $assignedClientIdentifier = $session->getConnectionInfo()?->assignedClientIdentifier;

        if ($assignedClientIdentifier !== null) {
            $this->clientId = $assignedClientIdentifier;

            $storedMetadata = $this->repository->getSessionMetadata();

            if ($storedMetadata !== null && $storedMetadata->descriptor->clientId !== $assignedClientIdentifier) {
                $storedDescriptor = $storedMetadata->descriptor;

                $this->repository->saveSessionMetadata(new \PhpMqtt\Client\Persistence\SessionMetadata(
                    descriptor: new SessionDescriptor(
                        protocolFamily: $storedDescriptor->protocolFamily,
                        protocolVersion: $storedDescriptor->protocolVersion,
                        clientId: $assignedClientIdentifier,
                        serverIdentity: $storedDescriptor->serverIdentity
                    ),
                    sessionExpiryInterval: $storedMetadata->sessionExpiryInterval,
                    sessionExpiresAt: $storedMetadata->sessionExpiresAt,
                    lastConnectedAt: $storedMetadata->lastConnectedAt
                ));
            }
        }

        $runtime->markConnected();

        $this->runConnectedEventHandlers($isAutoReconnect);
    }

    /**
     * Registers the enhanced authentication handler used for AUTH challenges and re-authentication.
     *
     * The handler receives a {@see AuthenticationChallenge} and returns binary authentication
     * data for the next AUTH packet, or null to omit the authentication data property.
     * Handler exceptions abort authentication and are reported as
     * {@see EnhancedAuthenticationException} without logging authentication data.
     */
    public function setAuthenticationHandler(?callable $handler): static
    {
        $this->getDriver()->setAuthenticationHandler($handler);

        return $this;
    }

    /**
     * Performs an MQTT 5 re-authentication exchange on the established connection.
     *
     * Re-authentication requires an authentication method configured in the CONNECT options.
     * The exchange is bounded to a fixed number of broker challenges. On failure the
     * connection is closed.
     *
     * @throws EnhancedAuthenticationException
     * @throws ProtocolViolationException
     * @throws DataTransferException
     */
    public function reauthenticate(): void
    {
        $this->ensureConnected();

        $session = $this->ensureSession();

        try {
            $this->getDriver()->reauthenticate($session, $this->runtime);
        } catch (ConfigurationInvalidException $e) {
            throw $e;
        } catch (MqttClientException $e) {
            $session->markDisconnected();
            $this->runtime->closeTransport();

            throw $e;
        }
    }

    /**
     * Returns the last DISCONNECT packet received from the broker, if any.
     *
     * The returned value exposes the reason code, reason string, user properties,
     * session expiry interval and server reference of a server-initiated disconnect.
     * Server references are never followed automatically.
     */
    public function getLastServerDisconnect(): ?ServerDisconnect
    {
        return $this->getDriver()->getLastServerDisconnect();
    }

    /**
     * Registers an event handler which is called when the broker sends a DISCONNECT packet.
     *
     * The handler receives the MQTT 5 client and a {@see ServerDisconnect} value object.
     * Multiple event handlers can be registered at the same time.
     */
    public function registerServerDisconnectEventHandler(\Closure $callback): static
    {
        $this->runtime->registerServerDisconnectEventHandler($callback);

        return $this;
    }

    /**
     * Unregisters a server disconnect event handler, or all handlers when null is passed.
     */
    public function unregisterServerDisconnectEventHandler(?\Closure $callback = null): static
    {
        $this->runtime->unregisterServerDisconnectEventHandler($callback);

        return $this;
    }

    /**
     * {@inheritDoc}
     */
    public function disconnect(): void
    {
        $this->disconnectWithOptions();
    }

    /**
     * Sends a DISCONNECT packet with the given MQTT 5 options and closes the connection.
     *
     * @throws DataTransferException
     */
    public function disconnectWithOptions(?DisconnectOptions $options = null): void
    {
        $this->ensureConnected();

        $this->getDriver()->disconnect($this->ensureSession(), $this->runtime, $options);

        $this->session?->markDisconnected();

        $this->runtime->shutdownTransport();
    }

    /**
     * {@inheritDoc}
     */
    public function isConnected(): bool
    {
        return $this->runtime->isConnected();
    }

    /**
     * {@inheritDoc}
     */
    public function publish(string $topic, string $message, int $qualityOfService = QualityOfService::AT_MOST_ONCE, bool $retain = false): void
    {
        $this->publishWithOptions(
            topic: $topic,
            message: $message,
            qualityOfService: $qualityOfService,
            retain: $retain,
            onAcknowledged: function (AcknowledgementResult $result) use ($topic): void {
                if ($result->isError()) {
                    $this->logger->warning(
                        message: 'The broker rejected a publish to topic [{topic}] with reason code [{reasonCode}].',
                        context: ['topic' => $topic, 'reasonCode' => $result->reasonCode->name]
                    );
                }
            }
        );
    }

    /**
     * Publishes a message with MQTT 5 publish options and an optional acknowledgement completion callback.
     *
     * The returned handle is null for QoS 0 messages, because they are not acknowledged by the broker.
     *
     * @param callable(AcknowledgementResult): void|null $onAcknowledged
     * @throws DataTransferException
     * @throws ProtocolViolationException
     */
    public function publishWithOptions(
        string $topic,
        string $message,
        int $qualityOfService = QualityOfService::AT_MOST_ONCE,
        bool $retain = false,
        ?PublishOptions $options = null,
        ?callable $onAcknowledged = null,
    ): ?AcknowledgementHandle
    {
        $this->ensureConnected();
        if ($topic !== '') {
            self::validateTopicName(field: 'topic', topic: $topic);
        }
        self::validateRange(
            field: 'quality of service',
            value: $qualityOfService,
            minimum: QualityOfService::AT_MOST_ONCE,
            maximum: QualityOfService::EXACTLY_ONCE
        );

        if ($topic === '' && ($options === null || $options->topicAlias === null)) {
            throw new ProtocolViolationException('An empty topic name requires a topic alias');
        }

        $handle = $this->getDriver()->publish(
            session: $this->ensureSession(),
            runtime: $this->runtime,
            topic: $topic,
            message: $message,
            qualityOfService: $qualityOfService,
            retain: $retain,
            options: $options
        );

        if ($handle !== null && $onAcknowledged !== null) {
            $handle->onComplete($onAcknowledged);
        }

        return $handle;
    }

    /**
     * {@inheritDoc}
     */
    public function subscribe(string $topicFilter, ?callable $callback = null, int $qualityOfService = QualityOfService::AT_MOST_ONCE): void
    {
        $options = SubscribeOptions::single(new SubscriptionOptions(
            topicFilter: $topicFilter,
            qualityOfService: $qualityOfService,
            callback: $callback
        ));

        $this->subscribeWithOptions(
            $options,
            onAcknowledged: function (AcknowledgementResult $result) use ($topicFilter): void {
                if ($result->hasFilterErrors() || $result->isError()) {
                    $this->logger->warning(
                        message: 'The broker rejected a subscribe request for topic filter [{topicFilter}] with reason code [{reasonCode}].',
                        context: ['topicFilter' => $topicFilter, 'reasonCode' => $result->reasonCode->name]
                    );
                }
            }
        );
    }

    /**
     * Subscribes to all topic filters described by the given MQTT 5 subscribe options.
     *
     * Subscription callbacks continue to receive the legacy four arguments (topic, payload,
     * retained flag and matched wildcards) and additionally receive a {@see MessageContext}
     * as fifth argument with typed properties, subscription identifiers and per-subscription
     * retain metadata.
     *
     * The call is declarative and idempotent: callbacks are bound in the process-local registry for
     * every filter, while only filters whose durable subscription record differs from the request or
     * whose broker subscription is not known synchronized are sent in a SUBSCRIBE packet. Filters
     * already synchronized are omitted from the wire request. When no filter needs a wire request,
     * no acknowledgement handle is created, null is returned and `onAcknowledged` is not invoked.
     * Acknowledgement results contain one {@see TopicFilterResult} per filter that was actually sent,
     * in request order, including negative SUBACK reason codes.
     *
     * @param callable(AcknowledgementResult): void|null $onAcknowledged
     * @throws DataTransferException
     * @throws ProtocolViolationException
     */
    public function subscribeWithOptions(SubscribeOptions $options, ?callable $onAcknowledged = null): ?AcknowledgementHandle
    {
        $this->ensureConnected();

        $handle = $this->getDriver()->subscribe($this->ensureSession(), $this->runtime, $options);

        if ($handle !== null && $onAcknowledged !== null) {
            $handle->onComplete($onAcknowledged);
        }

        return $handle;
    }

    /**
     * {@inheritDoc}
     */
    public function unsubscribe(string $topicFilter): void
    {
        $this->unsubscribeWithOptions(
            UnsubscribeOptions::single($topicFilter),
            onAcknowledged: function (AcknowledgementResult $result) use ($topicFilter): void {
                if ($result->hasFilterErrors() || $result->isError()) {
                    $this->logger->warning(
                        message: 'The broker rejected an unsubscribe request for topic filter [{topicFilter}] with reason code [{reasonCode}].',
                        context: ['topicFilter' => $topicFilter, 'reasonCode' => $result->reasonCode->name]
                    );
                }
            }
        );
    }

    /**
     * Unsubscribes from the given topic filters and returns an optional acknowledgement handle.
     *
     * The acknowledgement result contains one {@see TopicFilterResult} per topic filter in
     * request order, including negative UNSUBACK reason codes.
     *
     * @param callable(AcknowledgementResult): void|null $onAcknowledged
     * @throws DataTransferException
     * @throws ProtocolViolationException
     */
    public function unsubscribeWithOptions(UnsubscribeOptions $options, ?callable $onAcknowledged = null): ?AcknowledgementHandle
    {
        $this->ensureConnected();

        $handle = $this->getDriver()->unsubscribe($this->ensureSession(), $this->runtime, $options);

        if ($handle !== null && $onAcknowledged !== null) {
            $handle->onComplete($onAcknowledged);
        }

        return $handle;
    }

    /**
     * {@inheritDoc}
     */
    public function interrupt(): void
    {
        $this->runtime->interrupt();
    }

    /**
     * {@inheritDoc}
     */
    public function loop(bool $allowSleep = true, bool $exitWhenQueuesEmpty = false, ?int $queueWaitLimit = null): void
    {
        $this->logger->debug('Starting client loop to process incoming messages and acknowledgements.');

        $loopStartedAt = $this->runtime->now();

        while (true) {
            if ($this->runtime->consumeInterrupt()) {
                break;
            }

            $this->loopOnce($loopStartedAt, $allowSleep);

            if ($exitWhenQueuesEmpty && $this->repository->countSubscriptions() === 0) {
                if ($this->allQueuesAreEmpty()) {
                    break;
                }

                if ($queueWaitLimit !== null && ($this->runtime->now() - $loopStartedAt) > $queueWaitLimit) {
                    break;
                }
            }
        }
    }

    /**
     * {@inheritDoc}
     */
    public function loopOnce(float $loopStartedAt, bool $allowSleep = false, int $sleepMicroseconds = 100000): void
    {
        $this->ensureConnected();

        $elapsedTime = $this->runtime->now() - $loopStartedAt;
        $this->runLoopEventHandlers($elapsedTime);

        $this->getDriver()->loopOnce($this->ensureSession(), $this->runtime, $loopStartedAt, $allowSleep, $sleepMicroseconds);
    }

    /**
     * {@inheritDoc}
     */
    public function getHost(): string
    {
        return $this->endpoint->getHost();
    }

    /**
     * {@inheritDoc}
     */
    public function getPort(): int
    {
        return $this->endpoint->getPort();
    }

    /**
     * Returns the endpoint used by this client.
     */
    public function getEndpoint(): Endpoint
    {
        return $this->endpoint;
    }

    /**
     * {@inheritDoc}
     */
    public function getClientId(): string
    {
        return $this->clientId;
    }

    /**
     * {@inheritDoc}
     */
    public function getReceivedBytes(): int
    {
        return $this->runtime->getReceivedBytes();
    }

    /**
     * {@inheritDoc}
     */
    public function getSentBytes(): int
    {
        return $this->runtime->getSentBytes();
    }

    /**
     * Determines whether all pending queues are empty.
     */
    protected function allQueuesAreEmpty(): bool
    {
        return $this->repository->countPendingOutgoing() === 0
            && $this->repository->countPendingIncoming() === 0;
    }

    /**
     * Returns the canonical endpoint identity used in the durable session descriptor.
     */
    private function buildServerIdentity(): string
    {
        $host = $this->endpoint->getHost();

        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }

        return $this->endpoint->getScheme()->value . '://' . $host . ':' . $this->endpoint->getPort();
    }

    /**
     * Ensures the client is connected to a broker (or at least thinks it is).
     *
     * @throws ClientNotConnectedToBrokerException
     */
    protected function ensureConnected(): void
    {
        $this->runtime->ensureConnected();
    }

    /**
     * Returns the active protocol driver.
     *
     * @throws NotImplementedException
     */
    protected function getDriver(): ProtocolDriver
    {
        if ($this->driver === null) {
            throw new NotImplementedException(
                'No MQTT 5 protocol driver is available. Inject a ProtocolDriver implementation to use protocol operations.'
            );
        }

        return $this->driver;
    }

    /**
     * Returns the active protocol session or throws if the client is not connected.
     *
     * @throws ClientNotConnectedToBrokerException
     */
    protected function ensureSession(): Session
    {
        if ($this->session === null) {
            throw new ClientNotConnectedToBrokerException(
                'The client is not connected to a broker. The requested operation is impossible at this point.'
            );
        }

        return $this->session;
    }
}
