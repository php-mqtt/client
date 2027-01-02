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
use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\Exceptions\MqttClientException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\MessageProcessors\Mqtt311MessageProcessor;
use PhpMqtt\Client\MessageProcessors\Mqtt31MessageProcessor;
use PhpMqtt\Client\Persistence\OutgoingKind;
use PhpMqtt\Client\Persistence\OutgoingState;
use PhpMqtt\Client\Persistence\PendingIncomingPublish;
use PhpMqtt\Client\Persistence\PendingOutgoing;
use PhpMqtt\Client\Persistence\PendingPublish;
use PhpMqtt\Client\Persistence\PendingSubscribe;
use PhpMqtt\Client\Persistence\PendingUnsubscribe;
use PhpMqtt\Client\Persistence\ProtocolFamily;
use PhpMqtt\Client\Persistence\SessionDescriptor;
use PhpMqtt\Client\Persistence\SubscriptionRecord;
use PhpMqtt\Client\Persistence\UtcTime;
use PhpMqtt\Client\Protocol\Mqtt3\Wire as Mqtt3Wire;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PhpMqtt\Client\Runtime\ClientRuntime;
use PhpMqtt\Client\Runtime\SystemClock;
use PhpMqtt\Client\Transport\DefaultTransportFactory;
use Psr\Log\LoggerInterface;

/**
 * An MQTT client implementing protocol versions 3.1 and 3.1.1.
 *
 * Protocol-neutral runtime behavior such as transport handling, buffers, timers,
 * hooks and reconnect scheduling is provided by {@see ClientRuntime}.
 *
 * @package PhpMqtt\Client
 */
class Mqtt3Client implements MqttClient // NOSONAR - public/protected API alone has 42 methods; splitting breaks subclass seams.
{
    use GeneratesRandomClientIds;
    use OffersHooks;
    use ValidatesConfiguration;
    use ValidatesMqtt5Options;

    private Endpoint $endpoint;
    private string $clientId;
    private Mqtt3ProtocolVersion $protocol;
    private Mqtt31MessageProcessor $messageProcessor;
    private Repository $repository;
    private LoggerInterface $logger;
    private ClientRuntime $runtime;
    private ?bool $sessionPresent = null;

    /**
     * Runtime-only pending subscribe bookkeeping used for declarative subscribe reconciliation and SUBACK rollback.
     *
     * @var array<int, array<string, array{
     *     callback: ?\Closure,
     *     priorExists: bool,
     *     priorCallback: ?\Closure,
     *     bindNow: bool,
     *     isNew: bool,
     *     isChanged: bool,
     * }>>
     */
    private array $pendingSubscribeOperations = [];

    /**
     * Topic filters whose broker subscription is known to be synchronized on the current connection.
     *
     * @var array<string, true>
     */
    private array $verifiedSubscriptionFilters = [];

    /**
     * Whether the current connection was opened with the Clean Session flag set.
     */
    private bool $cleanSessionActive = false;

    /**
     * Prebuilt and validated CONNECT packet for the initial connect attempt, consumed by the handshake.
     */
    private ?string $pendingConnectPacket = null;

    /**
     * Constructs a new MQTT 3 client which subsequently supports publishing and subscribing.
     *
     * Notes:
     *   - If no client id is given, a random one is generated, forcing a clean session implicitly.
     *   - If no protocol version is given, MQTT v3.1 is used by default.
     *   - If no repository is given, an in-memory repository is created for you. Once you terminate
     *     your script, all stored data (like resend queues) is lost.
     *   - If no logger is given, log messages are dropped. Any PSR-3 logger will work.
     *   - A custom Transport or TransportFactory, and a custom clock, can be injected for deterministic tests.
     *     When an object implements both interfaces, TransportFactory takes precedence.
     *
     * @param Transport|TransportFactory|null $transport Custom transport or factory. A TransportFactory
     *        takes precedence when an object implements both interfaces; null uses the default factory.
     */
    public function __construct(
        Endpoint $endpoint,
        ?string $clientId = null,
        Mqtt3ProtocolVersion $protocol = Mqtt3ProtocolVersion::MQTT_3_1,
        ?Repository $repository = null,
        ?LoggerInterface $logger = null,
        Transport|TransportFactory|null $transport = null,
        ?Clock $clock = null,
    )
    {
        $this->endpoint   = $endpoint;
        $this->clientId   = $clientId ?? $this->generateRandomClientId();
        $this->protocol   = $protocol;
        $this->repository = $repository ?? new MemoryRepository();
        $this->logger     = new Logger($endpoint->getHost(), $endpoint->getPort(), $this->clientId, $logger);

        $clock ??= new SystemClock();

        if ($transport instanceof TransportFactory) {
            $transport = $transport->create($endpoint, $this->logger, $clock);
        }

        $transport ??= (new DefaultTransportFactory())->create($endpoint, $this->logger, $clock);

        $this->runtime = new ClientRuntime($transport, $clock, $this->logger);
        $this->runtime->setReconnectHandler(function (bool $isAutoReconnect): void {
            $this->connectInternal(false, $isAutoReconnect);
        });
        $this->runtime->setConnectionClosedHandler(function (): void {
            if ($this->cleanSessionActive) {
                $this->resetCleanSessionState();
            }
        });

        $this->messageProcessor = match ($protocol) {
            Mqtt3ProtocolVersion::MQTT_3_1_1 => new Mqtt311MessageProcessor($this->clientId, $this->logger),
            Mqtt3ProtocolVersion::MQTT_3_1 => new Mqtt31MessageProcessor($this->clientId, $this->logger),
        };
    }

    /**
     * Returns the shared client runtime.
     */
    protected function getRuntime(): ClientRuntime
    {
        return $this->runtime;
    }

    /**
     * {@inheritDoc}
     */
    public function connect(?ConnectionSettings $settings = null, bool $useCleanSession = false): void
    {
        // Always abruptly close any previous connection if we are opening a new one.
        // The caller should make sure this does not happen.
        $this->closeSocket();

        if ($this->cleanSessionActive) {
            $this->resetCleanSessionState();
        }

        $this->logger->debug('Connecting to broker.');

        $settings = $settings ?? new ConnectionSettings();

        $this->ensureEndpointIsValid($this->endpoint);
        $this->ensureConnectionSettingsAreValid($settings);

        if ($settings->getMqtt5Options() !== null) {
            throw new ConfigurationInvalidException('MQTT 5 connection options cannot be used with the MQTT 3 client.');
        }

        $connectPacket = $this->messageProcessor->buildConnectMessage($settings, $useCleanSession);

        $this->runtime->setSettings($settings);

        // Because a clean session would make reconnects inherently more complex since all subscriptions would need to be replayed after reconnecting,
        // we simply do not allow using these two features together.
        if ($useCleanSession && $settings->shouldReconnectAutomatically()) {
            throw new ConfigurationInvalidException('Automatic reconnects cannot be used together with the clean session flag.');
        }

        // When a clean session is requested, we have to reset the repository to forget about persisted states.
        if ($useCleanSession) {
            $this->resetCleanSessionState();
        }

        $this->pendingConnectPacket = $connectPacket;

        try {
            $this->connectInternal($useCleanSession);
        } finally {
            $this->pendingConnectPacket = null;
        }

        // Clean Session state MUST NOT be reused in a subsequent Session (MQTT-3.1.2-6).
        // Mark the session after a successful connect so disconnect and connection loss discard it.
        $this->cleanSessionActive = $useCleanSession;
    }

    /**
     * Discards all durable and runtime session state after a Clean Session connection ends.
     */
    private function resetCleanSessionState(): void
    {
        $this->cleanSessionActive = false;
        $this->repository->reset();
        $this->runtime->getSubscriptionRegistry()->clear();
        $this->pendingSubscribeOperations  = [];
        $this->verifiedSubscriptionFilters = [];
    }

    /**
     * Connect to the MQTT broker using the configured settings.
     *
     * @throws ConnectingToBrokerFailedException
     */
    protected function connectInternal(bool $useCleanSession = false, bool $isAutoReconnect = false): void
    {
        try {
            $descriptor = new SessionDescriptor(
                protocolFamily: ProtocolFamily::MQTT3,
                protocolVersion: $this->protocol->value,
                clientId: $this->clientId,
                serverIdentity: $this->buildServerIdentity()
            );

            $metadata = $this->repository->initializeSession($descriptor);

            $this->establishSocketConnection();
            $this->performConnectionHandshake($useCleanSession);
        } catch (\Throwable $e) {
            $this->closeSocket();

            throw $e;
        }

        $this->runtime->markConnected();

        if (!$isAutoReconnect) {
            $this->pendingSubscribeOperations = [];
        }

        $this->verifiedSubscriptionFilters = [];

        if (!$useCleanSession) {
            $this->recoverSessionAfterConnect();
        }

        $this->repository->saveSessionMetadata(
            ($this->repository->getSessionMetadata() ?? $metadata)
                ->withLastConnectedAt($this->runtime->currentDateTimeImmutable())
        );

        $this->runConnectedEventHandlers($isAutoReconnect);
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
     * Applies MQTT 3 session recovery rules after CONNACK has been received.
     */
    private function recoverSessionAfterConnect(): void
    {
        if ($this->sessionPresent === true) {
            foreach ($this->repository->getSubscriptions() as $subscription) {
                $this->verifiedSubscriptionFilters[$subscription->topicFilter] = true;
            }

            $this->replayPendingOutgoing();

            return;
        }

        if ($this->sessionPresent === false) {
            // The broker has no session state: stale inbound QoS 2 exchanges must never be released.
            $this->repository->clearPendingIncoming();

            $this->replayPendingOutgoing();
            $this->resubscribeActiveSubscriptions();

            return;
        }

        // MQTT 3.1 has no Session Present flag. Durable active subscriptions stay unverified
        // until subscribe() reconciles them or a SUBACK confirms them.
        $this->replayPendingOutgoing();
    }

    /**
     * Replays pending outgoing operations in ascending FIFO sequence order immediately after connecting.
     */
    private function replayPendingOutgoing(): void
    {
        $generation = $this->runtime->getConnectionGeneration();

        foreach ($this->orderPendingOutgoingForReplay($this->repository->getPendingOutgoingMessages()) as $pending) {
            $wasQueued = $pending->state === OutgoingState::QUEUED;
            $recorded  = $this->repository->recordOutgoingTransmission($pending->messageId, $this->runtime->currentDateTimeImmutable());

            if ($recorded === null) {
                continue;
            }

            if ($recorded instanceof PendingPublish) {
                if ($recorded->isAwaitingPubComp()) {
                    $this->sendPublishRelease($recorded->messageId, !$wasQueued);
                } else {
                    $this->publishMessage(
                        topic: $recorded->topicName,
                        message: $recorded->payload,
                        qualityOfService: $recorded->qualityOfService,
                        retain: $recorded->retain,
                        messageId: $recorded->messageId,
                        isDuplicate: !$wasQueued
                    );
                }
            } elseif ($recorded instanceof PendingSubscribe) {
                $data = $this->messageProcessor->buildSubscribeMessage($recorded->messageId, $recorded->subscriptions, !$wasQueued);
                $this->writeToSocketWithAutoReconnect($data);
            } elseif ($recorded instanceof PendingUnsubscribe) {
                $data = $this->messageProcessor->buildUnsubscribeMessage($recorded->messageId, $recorded->topicFilters, !$wasQueued);
                $this->writeToSocketWithAutoReconnect($data);
            }

            if ($this->runtime->getConnectionGeneration() !== $generation) {
                // A reconnect during replay already re-entered recovery for the latest state.
                return;
            }
        }
    }

    /**
     * Orders pending records for replay/retry.
     *
     * MQTT 3.1.1 requires PUBREL packets to be sent in the order their PUBREC packets were
     * received [MQTT-4.6.0-4]. PUBLISH retransmission order remains the original PUBLISH order.
     * The other protocol versions keep their original sequence order.
     *
     * @param PendingOutgoing[] $pending
     *
     * @return PendingOutgoing[]
     */
    private function orderPendingOutgoingForReplay(array $pending): array
    {
        if ($this->protocol !== Mqtt3ProtocolVersion::MQTT_3_1_1) {
            return $pending;
        }

        $pubRelPositions = [];
        $pubRelRecords   = [];

        foreach ($pending as $index => $record) {
            if ($record instanceof PendingPublish && $record->isAwaitingPubComp()) {
                $pubRelPositions[] = $index;
                $pubRelRecords[]   = $record;
            }
        }

        if (count($pubRelRecords) < 2) {
            return $pending;
        }

        usort(
            $pubRelRecords,
            static fn (PendingPublish $left, PendingPublish $right): int => ($left->pubRecSequence ?? PHP_INT_MAX)
                    <=> ($right->pubRecSequence ?? PHP_INT_MAX)
                ?: $left->messageId <=> $right->messageId
        );

        foreach ($pubRelPositions as $position => $index) {
            $pending[$index] = $pubRelRecords[$position];
        }

        return $pending;
    }

    /**
     * Re-subscribes local active subscription records after the broker reported that no session is present.
     */
    private function resubscribeActiveSubscriptions(): void
    {
        $pendingFilters = $this->getPendingSubscriptionFilters();
        $generation     = $this->runtime->getConnectionGeneration();

        foreach ($this->repository->getSubscriptions() as $subscription) {
            if (isset($pendingFilters[$subscription->topicFilter])) {
                continue;
            }

            $pending  = $this->repository->createPendingSubscribe([$subscription]);
            $recorded = $this->repository->recordOutgoingTransmission($pending->messageId, $this->runtime->currentDateTimeImmutable());

            if ($recorded === null) {
                continue;
            }

            $data = $this->messageProcessor->buildSubscribeMessage($recorded->messageId, $recorded->subscriptions);
            $this->writeToSocketWithAutoReconnect($data);

            if ($this->runtime->getConnectionGeneration() !== $generation) {
                return;
            }
        }
    }

    /**
     * Returns topic filters already covered by a pending SUBSCRIBE or UNSUBSCRIBE request.
     *
     * @return array<string, true>
     */
    private function getPendingSubscriptionFilters(): array
    {
        $filters = [];

        foreach ($this->repository->getPendingOutgoingMessages() as $pending) {
            if ($pending instanceof PendingSubscribe) {
                foreach ($pending->subscriptions as $subscription) {
                    $filters[$subscription->topicFilter] = true;
                }
            } elseif ($pending instanceof PendingUnsubscribe) {
                foreach ($pending->topicFilters as $filter) {
                    $filters[$filter] = true;
                }
            }
        }

        return $filters;
    }

    /**
     * Opens a socket that connects to the host and port set on the object.
     *
     * When this method is called, all connection settings have been validated.
     *
     * @throws ConnectingToBrokerFailedException
     */
    protected function establishSocketConnection(): void
    {
        $this->runtime->openTransport();
    }

    /**
     * Performs the connection handshake with the help of the configured message processor.
     * The connection handshake is expected to have the same flow all the time:
     *   - Connect request with variable length
     *   - Connect acknowledgement with variable length
     *
     * @throws ConnectingToBrokerFailedException
     */
    protected function performConnectionHandshake(bool $useCleanSession = false): void
    {
        $settings                    = $this->runtime->getSettings();
        $connectionHandshakeDeadline = $this->monotonicSeconds() + $settings->getConnectTimeout();
        $this->runtime->getReceiveBuffer()->replace('');

        try {
            $data                       = $this->pendingConnectPacket ?? $this->messageProcessor->buildConnectMessage($settings, $useCleanSession);
            $this->pendingConnectPacket = null;

            $this->logger->debug('Sending connection handshake to broker.');

            $this->writeToSocket($data);

            $readExact = function (int $length) use ($connectionHandshakeDeadline): string {
                $result = '';

                while (strlen($result) < $length) {
                    $chunk = $this->readDuringHandshake($length - strlen($result), $connectionHandshakeDeadline);
                    if ($chunk === '') {
                        if ($this->monotonicSeconds() >= $connectionHandshakeDeadline) {
                            throw new ConnectingToBrokerFailedException(
                                code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_BROKER_UNAVAILABLE,
                                error: 'The broker did not acknowledge the connection attempt within the configured connection timeout period.'
                            );
                        }

                        throw new InvalidMessageException('Received malformed connect acknowledgement from the broker.');
                    }

                    $result .= $chunk;
                }

                return $result;
            };

            // A valid MQTT 3 CONNACK is exactly four bytes: fixed header 0x20,
            // remaining length 0x02, acknowledge flags and return code. Validate
            // the header before reading the body and only read those four bytes so a
            // broker-declared remaining length can never trigger a huge allocation.
            $header = $readExact(1);
            if ((ord($header[0]) >> 4) !== 2) {
                throw new ConnectingToBrokerFailedException(
                    code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED,
                    error: 'A connection could not be established. Expected connect acknowledgement; received a different response.'
                );
            }

            if ($header[0] !== "\x20") {
                throw new ProtocolViolationException('The CONNACK fixed header flags must be zero.');
            }

            $remainingLength = $readExact(1);
            if ($remainingLength !== "\x02") {
                throw new InvalidMessageException('Received malformed connect acknowledgement from the broker.');
            }

            $body = $readExact(2);

            $message = $header . $remainingLength . $body;

            // Process the acknowledgement message.
            $this->messageProcessor->handleConnectAcknowledgement($message);
            $this->sessionPresent = $this->messageProcessor->getSessionPresentFlag($message);
        } catch (DataTransferException) {
            if ($this->monotonicSeconds() >= $connectionHandshakeDeadline) {
                throw new ConnectingToBrokerFailedException(
                    code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_BROKER_UNAVAILABLE,
                    error: 'The broker did not acknowledge the connection attempt within the configured connection timeout period.'
                );
            }

            $this->logger->error('While connecting to the broker, a transfer error occurred.');
            throw new ConnectingToBrokerFailedException(
                code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED,
                error: 'A connection could not be established due to data transfer issues.'
            );
        }
    }

    /**
     * Attempts to reconnect to the broker. If a connection cannot be established within the configured number of retries,
     * the last caught exception is thrown.
     *
     * @throws ConnectingToBrokerFailedException
     */
    protected function reconnect(): void
    {
        $this->runtime->reconnect();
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
     * {@inheritDoc}
     */
    public function isConnected(): bool
    {
        return $this->runtime->isConnected();
    }

    /**
     * Returns the Session Present flag received on this connection.
     * Returns null when disconnected or using MQTT 3.1.
     */
    public function isSessionPresent(): ?bool
    {
        return $this->runtime->isConnected() ? $this->sessionPresent : null;
    }

    /**
     * Ensures the client is connected to a broker (or at least thinks it is).
     * This method does not account for closed sockets.
     *
     * @throws ClientNotConnectedToBrokerException
     */
    protected function ensureConnected(): void
    {
        $this->runtime->ensureConnected();
    }

    /**
     * {@inheritDoc}
     */
    public function disconnect(): void
    {
        $this->ensureConnected();

        $this->sendDisconnect();

        $this->runtime->shutdownTransport();
    }

    /**
     * {@inheritDoc}
     */
    public function publish(string $topic, string $message, int $qualityOfService = QualityOfService::AT_MOST_ONCE, bool $retain = false): void
    {
        $this->ensureConnected();
        Mqtt3Wire::assertTopicName($topic);
        $this->validateQualityOfService($qualityOfService);

        $messageId = null;

        if ($qualityOfService > QualityOfService::AT_MOST_ONCE) {
            $pending   = $this->repository->createPendingPublish($topic, $message, $qualityOfService, $retain);
            $recorded  = $this->repository->recordOutgoingTransmission($pending->messageId, $this->runtime->currentDateTimeImmutable());
            $messageId = $recorded?->messageId ?? $pending->messageId;
        }

        $this->publishMessage(
            topic: $topic,
            message: $message,
            qualityOfService: $qualityOfService,
            retain: $retain,
            messageId: $messageId
        );
    }

    /**
     * @throws \InvalidArgumentException
     */
    private function validateQualityOfService(int $qualityOfService): void
    {
        if ($qualityOfService < QualityOfService::AT_MOST_ONCE || $qualityOfService > QualityOfService::EXACTLY_ONCE) {
            throw new \InvalidArgumentException('The QoS level must be 0, 1 or 2.');
        }
    }

    /**
     * Actually publishes a message after using the configured message processor to build it.
     * This is an internal method used for both, initial publishing of messages as well as
     * re-publishing in case of timeouts.
     *
     * @throws DataTransferException
     */
    protected function publishMessage(
        string $topic,
        string $message,
        int $qualityOfService,
        bool $retain,
        ?int $messageId = null,
        bool $isDuplicate = false
    ): void
    {
        $this->logger->debug(message: 'Publishing a message on topic [{topic}]: {message}', context: [
            'topic' => $topic,
            'message' => $message,
            'qos' => $qualityOfService,
            'retain' => $retain,
            'messageId' => $messageId,
            'isDuplicate' => $isDuplicate,
        ]);

        $this->runPublishEventHandlers($topic, $message, $messageId, $qualityOfService, $retain);

        $data = $this->messageProcessor->buildPublishMessage($topic, $message, $qualityOfService, $retain, $messageId, $isDuplicate);

        $this->writeToSocketWithAutoReconnect($data);
    }

    /**
     * {@inheritDoc}
     */
    public function subscribe(string $topicFilter, ?callable $callback = null, int $qualityOfService = QualityOfService::AT_MOST_ONCE): void
    {
        $this->ensureConnected();
        $this->validateQualityOfService($qualityOfService);
        Mqtt3Wire::assertTopicFilter($topicFilter, 'topic filter');

        $this->logger->debug(message: 'Subscribing to topic [{topicFilter}] with maximum QoS [{qos}].', context: [
            'topicFilter' => $topicFilter,
            'qos' => $qualityOfService,
        ]);

        $registry           = $this->runtime->getSubscriptionRegistry();
        $requestedRecord    = new SubscriptionRecord($topicFilter, $qualityOfService);
        $activeRecord       = $this->findActiveSubscription($topicFilter);
        $pendingSubscribe   = $this->findEquivalentPendingSubscribeForFilter($topicFilter, $requestedRecord);
        $pendingUnsubscribe = $this->hasPendingUnsubscribeForFilter($topicFilter);

        $matchesActive = $activeRecord !== null && $activeRecord->matchesRequest($requestedRecord);

        // When an equivalent pending SUBSCRIBE already exists (for example an automatic
        // re-subscribe after session loss or a restored request after restart), bind the
        // callback and let the existing request complete without sending a duplicate packet.
        if ($pendingSubscribe !== null && !$pendingUnsubscribe) {
            $priorExists   = $registry->has($topicFilter);
            $priorCallback = $registry->getCallback($topicFilter);
            $isNew         = $activeRecord === null;
            $isChanged     = $activeRecord !== null && !$matchesActive;
            $bindNow       = !$isChanged;

            if ($bindNow) {
                $registry->bind($topicFilter, $callback);
            }

            if (!isset($this->pendingSubscribeOperations[$pendingSubscribe->messageId][$topicFilter])) {
                $this->pendingSubscribeOperations[$pendingSubscribe->messageId][$topicFilter] = [
                    'callback' => $callback === null ? null : \Closure::fromCallable($callback),
                    'priorExists' => $priorExists,
                    'priorCallback' => $priorCallback,
                    'bindNow' => $bindNow,
                    'isNew' => $isNew,
                    'isChanged' => $isChanged,
                ];
            } else {
                $operation = &$this->pendingSubscribeOperations[$pendingSubscribe->messageId];

                $operation[$topicFilter]['callback'] = $callback === null ? null : \Closure::fromCallable($callback);
                $operation[$topicFilter]['bindNow']  = $bindNow;
            }

            return;
        }

        if ($matchesActive && !$pendingUnsubscribe && $this->isSubscriptionVerified($topicFilter)) {
            $registry->bind($topicFilter, $callback);

            return;
        }

        $priorExists   = $registry->has($topicFilter);
        $priorCallback = $registry->getCallback($topicFilter);

        $isNew     = $activeRecord === null;
        $isChanged = $activeRecord !== null && !$matchesActive;
        $bindNow   = !$isChanged;

        $pending  = $this->repository->createPendingSubscribe([$requestedRecord]);
        $recorded = $this->repository->recordOutgoingTransmission($pending->messageId, $this->runtime->currentDateTimeImmutable());

        if ($recorded === null) {
            return;
        }

        if ($bindNow) {
            $registry->bind($topicFilter, $callback);
        }

        $this->pendingSubscribeOperations[$recorded->messageId][$topicFilter] = [
            'callback' => $callback === null ? null : \Closure::fromCallable($callback),
            'priorExists' => $priorExists,
            'priorCallback' => $priorCallback,
            'bindNow' => $bindNow,
            'isNew' => $isNew,
            'isChanged' => $isChanged,
        ];

        $data = $this->messageProcessor->buildSubscribeMessage($recorded->messageId, $recorded->subscriptions);
        $this->writeToSocketWithAutoReconnect($data);
    }

    /**
     * Finds an active durable subscription record for the exact topic filter.
     */
    private function findActiveSubscription(string $topicFilter): ?SubscriptionRecord
    {
        foreach ($this->repository->getSubscriptions() as $subscription) {
            if ($subscription->topicFilter === $topicFilter) {
                return $subscription;
            }
        }

        return null;
    }

    /**
     * Finds a pending SUBSCRIBE request containing an equivalent subscription for the exact topic filter.
     */
    private function findEquivalentPendingSubscribeForFilter(string $topicFilter, SubscriptionRecord $requested): ?PendingSubscribe
    {
        foreach ($this->repository->getPendingOutgoingMessages() as $pending) {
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
     * Determines whether a pending UNSUBSCRIBE request contains the exact topic filter.
     */
    private function hasPendingUnsubscribeForFilter(string $topicFilter): bool
    {
        foreach ($this->repository->getPendingOutgoingMessages() as $pending) {
            if ($pending instanceof PendingUnsubscribe && in_array($topicFilter, $pending->topicFilters, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determines whether the broker subscription for the filter is known synchronized on this connection.
     */
    private function isSubscriptionVerified(string $topicFilter): bool
    {
        return isset($this->verifiedSubscriptionFilters[$topicFilter]);
    }

    /**
     * {@inheritDoc}
     */
    public function unsubscribe(string $topicFilter): void
    {
        $this->ensureConnected();
        Mqtt3Wire::assertTopicFilter($topicFilter, 'topic filter');

        $this->logger->debug(message: 'Unsubscribing from topic [{topicFilter}].', context: ['topicFilter' => $topicFilter]);

        $pending  = $this->repository->createPendingUnsubscribe([$topicFilter]);
        $recorded = $this->repository->recordOutgoingTransmission($pending->messageId, $this->runtime->currentDateTimeImmutable());

        if ($recorded === null) {
            return;
        }

        $data = $this->messageProcessor->buildUnsubscribeMessage($recorded->messageId, $recorded->topicFilters);
        $this->writeToSocketWithAutoReconnect($data);
    }

    /**
     * Returns the next time the broker expects to be pinged.
     */
    protected function nextPingAt(): float
    {
        return $this->runtime->getPingTimer()->nextPingAt();
    }

    /**
     * {@inheritDoc}
     */
    public function loop(bool $allowSleep = true, bool $exitWhenQueuesEmpty = false, ?int $queueWaitLimit = null): void
    {
        $this->logger->debug('Starting client loop to process incoming messages and the resend queue.');

        $loopStartedAt = $this->runtime->now();

        while (true) {
            if ($this->runtime->consumeInterrupt()) {
                break;
            }

            $this->loopOnce($loopStartedAt, $allowSleep);

            // If configured, the loop is exited if all queues are empty or a certain time limit is reached (i.e. retry is aborted).
            // In any case, there may not be any active subscriptions though.
            if ($exitWhenQueuesEmpty && $this->repository->countSubscriptions() === 0) {
                if ($this->allQueuesAreEmpty()) {
                    break;
                }

                // The time limit is reached. This most likely means the outgoing queues could not be emptied in time.
                // Probably the server did not respond with an acknowledgement.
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
        try {
            $this->loopOnceInternal($loopStartedAt, $allowSleep, $sleepMicroseconds);
        } catch (ProtocolViolationException|InvalidMessageException $e) {
            // A protocol-violating or malformed broker packet makes the connection
            // unusable. Close it locally before reporting the violation (MQTT-4.8.0-1).
            $this->closeSocket();

            throw $e;
        }
    }

    /**
     * Performs one loop iteration. Protocol violations are handled by {@see self::loopOnce()}.
     */
    private function loopOnceInternal(float $loopStartedAt, bool $allowSleep, int $sleepMicroseconds): void
    {
        $elapsedTime = $this->runtime->now() - $loopStartedAt;
        $this->runLoopEventHandlers($elapsedTime);

        // Read data from the socket - as much as available.
        $this->runtime->getReceiveBuffer()->append($this->readAllAvailableDataFromSocket(true));

        // Drain any buffered TLS data first. Only wait when the initial read found nothing.
        if ($allowSleep && $sleepMicroseconds > 0 && $this->runtime->getReceiveBuffer()->length() === 0) {
            $ready = $this->runtime->waitForReadable($sleepMicroseconds);
            if ($ready === true) {
                $this->runtime->getReceiveBuffer()->append($this->readAllAvailableDataFromSocket(true));
            } elseif ($ready === null) {
                // Avoid a busy loop on transports that cannot be selected.
                $this->runtime->sleepMicroseconds($sleepMicroseconds);
            }
        }

        // Try to parse a message from the buffer and handle it, as long as messages can be parsed.
        if ($this->runtime->getReceiveBuffer()->length() > 0) {
            $this->processMessageBuffer();
        }

        // Republish messages expired without confirmation.
        // This includes published messages, subscribe and unsubscribe requests.
        $this->resendPendingMessages();

        // If the last ping we sent has not been answered within the configured keep alive interval,
        // we assume the connection is dead and try to reconnect if configured to do so.
        $this->handlePingTimeout();

        // If the last message of the broker has been received more seconds ago
        // than specified by the keep alive time, we will send a ping to ensure
        // the connection is kept alive.
        if ($this->runtime->getPingTimer()->shouldSendPing()) {
            $this->ping();
        }
    }

    /**
     * Processes the incoming message buffer by parsing and handling the messages, until the buffer is empty.
     *
     * @throws DataTransferException
     * @throws InvalidMessageException
     * @throws MqttClientException
     * @throws ProtocolViolationException
     */
    private function processMessageBuffer(): void
    {
        $receiveBuffer = $this->runtime->getReceiveBuffer();
        $legacyScanner = $this->usesLegacyMessageBufferScanner();

        while (true) {
            $data          = '';
            $requiredBytes = -1;
            $offset        = $receiveBuffer->offset();

            if ($legacyScanner) {
                // Custom subclasses overriding the original four-argument scanner keep receiving
                // a message-aligned buffer for every buffered message.
                $hasMessage = $this->messageProcessor->tryFindMessageInBuffer(
                    $receiveBuffer->contents(),
                    $receiveBuffer->length(),
                    $data,
                    $requiredBytes
                );
            } elseif ($offset === 0) {
                $hasMessage = $this->messageProcessor->tryFindMessageInBuffer(
                    $receiveBuffer->raw(),
                    $receiveBuffer->length(),
                    $data,
                    $requiredBytes
                );
            } else {
                $hasMessage = $this->messageProcessor->tryFindMessageInBufferAtOffset(
                    $receiveBuffer->raw(),
                    $receiveBuffer->length(),
                    $data,
                    $requiredBytes,
                    $offset
                );
            }

            // When there is no full message in the buffer, we stop processing for now and go on
            // with the next iteration.
            if ($hasMessage === false) {
                break;
            }

            // If we found a message, the buffer needs to be reduced by the message length.
            $receiveBuffer->consume(strlen($data));

            // We then pass the message over to the message processor to parse and validate it.
            $message = $this->messageProcessor->parseAndValidateMessage($data);

            // The result is used by us to perform required actions according to the protocol.
            if ($message !== null) {
                $this->handleMessage($message);
            }
        }
    }

    /**
     * Determines whether the configured message processor overrides the legacy buffer scanner.
     *
     * Custom subclasses overriding {@see Mqtt31MessageProcessor::tryFindMessageInBuffer()} must keep
     * receiving message-aligned buffers so their framing behavior is not bypassed by the zero-copy
     * offset scan used for the built-in processors.
     */
    private function usesLegacyMessageBufferScanner(): bool
    {
        static $cache = [];

        $class = $this->messageProcessor::class;

        return $cache[$class] ??= (new \ReflectionMethod($class, 'tryFindMessageInBuffer'))
            ->getDeclaringClass()
            ->getName() !== Mqtt31MessageProcessor::class;
    }

    /**
     * Handles the given message according to its contents.
     *
     * @throws DataTransferException
     * @throws ProtocolViolationException
     */
    protected function handleMessage(Message $message): void
    {
        switch ($message->getType()) {
            case MessageType::PUBLISH:
                $this->handleIncomingPublish($message);
                break;
            case MessageType::PUBLISH_ACKNOWLEDGEMENT:
                $this->handlePublishAcknowledgementMessage($message);
                break;
            case MessageType::PUBLISH_RECEIPT:
                $this->handlePublishReceiptMessage($message);
                break;
            case MessageType::PUBLISH_RELEASE:
                $this->handlePublishReleaseMessage($message);
                break;
            case MessageType::PUBLISH_COMPLETE:
                $this->handlePublishCompleteMessage($message);
                break;
            case MessageType::SUBSCRIBE_ACKNOWLEDGEMENT:
                $this->handleSubscribeAcknowledgementMessage($message);
                break;
            case MessageType::UNSUBSCRIBE_ACKNOWLEDGEMENT:
                $this->handleUnsubscribeAcknowledgementMessage($message);
                break;
            case MessageType::PING_RESPONSE:
                // Set the ping response expectation to null, so we know the broker responded.
                $this->logger->debug('Received ping response from the broker.');
                $this->runtime->getPingTimer()->clearPingResponseExpectation();
                break;
            default:
                // Other message types are not relevant for the broker-to-client direction.
                break;
        }
    }

    /**
     * Handles a PUBACK response to an outgoing QoS 1 publish.
     *
     * Receiving an acknowledgement allows us to remove the published message from the retry queue.
     */
    private function handlePublishAcknowledgementMessage(Message $message): void
    {
        $removed = $this->repository->removePendingOutgoing(
            (int) $message->getMessageId(),
            OutgoingKind::PUBLISH,
            OutgoingState::AWAITING_ACK
        );

        if ($removed === null) {
            $this->logger->notice(message: 'Received publish acknowledgement from the broker for already acknowledged message.', context: [
                'messageId' => $message->getMessageId()
            ]);
        }
    }

    /**
     * Handles a PUBREC response to an outgoing QoS 2 publish.
     *
     * Receiving a receipt allows us to mark the published message as received.
     */
    private function handlePublishReceiptMessage(Message $message): void
    {
        $messageId         = (int) $message->getMessageId();
        $pendingRecord     = $this->repository->getPendingOutgoing($messageId);
        $isDuplicatePubRel = !$pendingRecord instanceof PendingPublish || $pendingRecord->isAwaitingPubComp();
        $now               = $this->runtime->currentDateTimeImmutable();
        $updated           = $this->repository->markOutgoingPublishReceived($messageId, $now);

        if ($updated === null) {
            $this->logger->notice(message: 'Received publish receipt from the broker for already acknowledged message.', context: [
                'messageId' => $message->getMessageId()
            ]);
        } else {
            $this->repository->recordOutgoingTransmission($updated->messageId, $now);
        }

        // We always reply blindly to keep the flow moving. A PUBREC for an exchange that
        // is already awaiting PUBCOMP is a retransmission and requires DUP on MQTT 3.1.
        $this->sendPublishRelease($messageId, $isDuplicatePubRel);
    }

    /**
     * Handles an incoming PUBREL packet for a QoS 2 incoming publish.
     *
     * When the broker tells us we can release the received published message, we deliver it to subscribed callbacks.
     */
    private function handlePublishReleaseMessage(Message $message): void
    {
        $messageId      = (int) $message->getMessageId();
        $pendingMessage = $this->repository->getPendingIncoming($messageId);

        if ($pendingMessage === null) {
            $this->logger->notice(message: 'Received publish release from the broker for already released message.', context: [
                'messageId' => $messageId,
            ]);
        } else {
            $this->deliverPublishedMessage(
                topic: $pendingMessage->message->topic,
                message: $pendingMessage->message->payload,
                qualityOfServiceLevel: QualityOfService::EXACTLY_ONCE,
                retained: $pendingMessage->message->retain,
                subscriptionRecords: $pendingMessage->matchingSubscriptions
            );

            $this->repository->removePendingIncoming($messageId);
        }

        // Always reply with the PUBCOMP packet so it stops resending it.
        $this->sendPublishComplete($messageId);
    }

    /**
     * Handles a PUBCOMP response to an outgoing QoS 2 publish.
     *
     * Receiving a completion allows us to remove a published message from the retry queue.
     */
    private function handlePublishCompleteMessage(Message $message): void
    {
        $removed = $this->repository->removePendingOutgoing(
            (int) $message->getMessageId(),
            OutgoingKind::PUBLISH,
            OutgoingState::AWAITING_PUBCOMP
        );

        if ($removed === null) {
            $this->logger->notice(message: 'Received publish completion from the broker for already acknowledged message.', context: [
                'messageId' => $message->getMessageId(),
            ]);
        }
    }

    /**
     * Handles a SUBACK response to an outgoing SUBSCRIBE request.
     *
     * @throws ProtocolViolationException If the broker acknowledged more or fewer subscriptions than requested.
     */
    private function handleSubscribeAcknowledgementMessage(Message $message): void
    {
        $messageId      = (int) $message->getMessageId();
        $pendingMessage = $this->repository->getPendingOutgoing($messageId);

        if (!$pendingMessage instanceof PendingSubscribe) {
            $this->logger->notice(message: 'Received subscribe acknowledgement from the broker for already acknowledged request.', context: [
                'messageId' => $messageId,
            ]);

            return;
        }

        $acknowledgedQualityOfServices = $message->getAcknowledgedQualityOfServices();

        if (count($pendingMessage->subscriptions) !== count($acknowledgedQualityOfServices)) {
            throw new ProtocolViolationException(sprintf(
                'The MQTT broker responded with a different amount of QoS acknowledgements (%d) than we expected (%d).',
                count($acknowledgedQualityOfServices),
                count($pendingMessage->subscriptions)
            ));
        }

        $accepted      = [];
        $acceptedFlags = [];

        foreach ($pendingMessage->subscriptions as $index => $subscription) {
            $filter = $subscription->topicFilter;
            $source = $this->repository->getSubscriptionSourceSequence($filter);

            // A late SUBACK for an older request must not bind its callback or mark the
            // filter verified when a newer request already established the active record.
            if ($source !== null && $source > $pendingMessage->sequence) {
                $acceptedFlags[$filter] = null;

                continue;
            }

            $qualityOfService = $acknowledgedQualityOfServices[$index];

            // Starting from MQTT 3.1.1, the broker is able to reject individual subscriptions.
            // Instead of failing the whole bulk, we log the incident and skip the single subscription.
            if ($qualityOfService === 128) {
                $this->logger->notice(message: 'The broker rejected the subscription to [{topicFilter}].', context: [
                    'topicFilter' => $subscription->topicFilter,
                ]);

                $acceptedFlags[$filter] = false;

                continue;
            }

            // It may happen that the server registers our subscription
            // with a lower quality of service than requested, in this
            // case this is the one that we will record.
            $accepted[]             = $subscription->withQualityOfService($qualityOfService);
            $acceptedFlags[$filter] = true;
        }

        $removed = $this->repository->completeSubscribe($messageId, $accepted);

        if ($removed === null) {
            return;
        }

        $this->applySubscribeAcknowledgement($removed, $acceptedFlags);
    }

    /**
     * Handles an UNSUBACK response to an outgoing UNSUBSCRIBE request.
     */
    private function handleUnsubscribeAcknowledgementMessage(Message $message): void
    {
        $messageId      = (int) $message->getMessageId();
        $pendingMessage = $this->repository->getPendingOutgoing($messageId);

        if (!$pendingMessage instanceof PendingUnsubscribe) {
            $this->logger->notice(message: 'Received unsubscribe acknowledgement from the broker for already acknowledged request.', context: [
                'messageId' => $messageId,
            ]);

            return;
        }

        $keepFilters = [];
        foreach ($pendingMessage->topicFilters as $topicFilter) {
            $activeSourceSequence = $this->repository->getSubscriptionSourceSequence($topicFilter);

            // Only an already-completed newer subscription survives a successful UNSUBACK.
            // A newer pending SUBSCRIBE is not safe to retain: if its SUBACK is rejected,
            // the broker subscription is gone and the local state must reflect that.
            if ($activeSourceSequence !== null && $activeSourceSequence > $pendingMessage->sequence) {
                $keepFilters[] = $topicFilter;
            }
        }

        $removed = $this->repository->completeUnsubscribe($messageId, $keepFilters);

        if ($removed === null) {
            return;
        }

        foreach ($removed->topicFilters as $topicFilter) {
            if (!in_array($topicFilter, $keepFilters, true)) {
                unset($this->verifiedSubscriptionFilters[$topicFilter]);
            }
        }
    }

    /**
     * Handles an incoming PUBLISH packet.
     *
     * @throws DataTransferException
     */
    private function handleIncomingPublish(Message $message): void
    {
        $messageId = $message->getMessageId();

        if ($message->getQualityOfService() === QualityOfService::EXACTLY_ONCE && $messageId !== null) {
            // QoS 2, part 1. Snapshot the matching subscription records before acknowledging so
            // later subscribe/unsubscribe changes cannot alter the recipients of this exchange.
            $receivedMessage = new ReceivedMessage(
                topic: (string) $message->getTopic(),
                payload: (string) $message->getContent(),
                qualityOfService: QualityOfService::EXACTLY_ONCE,
                retain: $message->getRetained(),
                packetId: $messageId
            );

            $this->repository->insertPendingIncoming(new PendingIncomingPublish(
                messageId: $messageId,
                message: $receivedMessage,
                expiresAt: null,
                matchingSubscriptions: $this->matchingSubscriptions((string) $message->getTopic(), includePendingWithActive: true),
                receivedAt: $this->runtime->currentDateTimeImmutable()
            ));

            // Always acknowledge, even if we received it multiple times.
            $this->sendPublishReceived($messageId);

            // We only deliver this published message as soon as we receive a publish release.
            return;
        }

        // For QoS 0 and QoS 1 we can deliver right away.
        $this->deliverPublishedMessage(
            (string) $message->getTopic(),
            (string) $message->getContent(),
            $message->getQualityOfService(),
            $message->getRetained()
        );

        if ($message->getQualityOfService() === QualityOfService::AT_LEAST_ONCE && $messageId !== null) {
            // Acknowledge only after all matching callbacks and hooks had the chance to process the message.
            $this->sendPublishAcknowledgement($messageId);
        }
    }

    /**
     * Applies runtime callback binding and verification rules after a SUBACK was committed.
     *
     * @param array<string, bool|null> $acceptedFlags Null marks an accepted older request superseded by a newer active record.
     */
    private function applySubscribeAcknowledgement(PendingSubscribe $removed, array $acceptedFlags): void
    {
        $registry  = $this->runtime->getSubscriptionRegistry();
        $operation = $this->pendingSubscribeOperations[$removed->messageId] ?? [];
        unset($this->pendingSubscribeOperations[$removed->messageId]);

        foreach ($removed->subscriptions as $subscription) {
            $filter = $subscription->topicFilter;
            $meta   = $operation[$filter] ?? null;
            $flag   = $acceptedFlags[$filter] ?? null;

            if ($flag === null) {
                continue;
            }

            if ($flag) {
                if ($meta !== null && !$meta['bindNow']) {
                    $registry->bind($filter, $meta['callback']);
                }

                $this->verifiedSubscriptionFilters[$filter] = true;

                continue;
            }

            if ($meta !== null) {
                if ($meta['isNew'] || $meta['bindNow']) {
                    if ($meta['priorExists']) {
                        $registry->bind($filter, $meta['priorCallback']);
                    } else {
                        $registry->remove($filter);
                    }
                }

                continue;
            }

            if ($this->findActiveSubscription($filter) === null) {
                $registry->remove($filter);
            }
        }
    }

    /**
     * Determines if all queues are empty.
     */
    protected function allQueuesAreEmpty(): bool
    {
        return $this->repository->countPendingOutgoing() === 0 &&
               $this->repository->countPendingIncoming() === 0;
    }

    /**
     * Returns durable subscription records matching the topic.
     *
     * When $includePendingWithActive is true, pending SUBSCRIBE requests are always merged into
     * the result (latest per filter overrides the established record), as required for the QoS 2
     * incoming snapshot (§7.4). Otherwise pending requests are only used when no established
     * subscription matches (MQTT 3.1.1 allows delivery before SUBACK).
     *
     * @return SubscriptionRecord[]
     */
    private function matchingSubscriptions(string $topic, bool $includePendingWithActive = false): array
    {
        $subscribers = [];

        foreach ($this->repository->getSubscriptions() as $subscription) {
            if ($subscription->matchesTopic($topic)) {
                $subscribers[$subscription->topicFilter] = $subscription;
            }
        }

        if (!$includePendingWithActive && $subscribers !== []) {
            return array_values($subscribers);
        }

        // MQTT 3.1.1 section 3.8.4 allows the broker to deliver a PUBLISH before SUBACK.
        // Let the latest pending SUBSCRIBE per filter override the established record.
        foreach ($this->repository->getPendingOutgoingMessages() as $request) {
            if (!$request instanceof PendingSubscribe) {
                continue;
            }

            foreach ($request->subscriptions as $subscription) {
                if ($subscription->matchesTopic($topic)) {
                    $subscribers[$subscription->topicFilter] = $subscription;
                }
            }
        }

        return array_values($subscribers);
    }

    /**
     * Delivers a published message to subscribed callbacks.
     *
     * @param SubscriptionRecord[]|null $subscriptionRecords
     */
    protected function deliverPublishedMessage(
        string $topic,
        string $message,
        int $qualityOfServiceLevel,
        bool $retained = false,
        ?array $subscriptionRecords = null,
    ): void
    {
        $subscribers = $subscriptionRecords ?? $this->matchingSubscriptions($topic);
        $registry    = $this->runtime->getSubscriptionRegistry();

        $this->logger->debug(
            message: 'Delivering message received on topic [{topic}] with QoS [{qos}] '
                . 'from the broker to [{subscribers}] subscribers.',
            context: [
                'topic' => $topic,
                'message' => $message,
                'qos' => $qualityOfServiceLevel,
                'subscribers' => count($subscribers),
            ]
        );

        foreach ($subscribers as $subscriber) {
            $callback = $registry->getCallback($subscriber->topicFilter);

            if ($callback === null) {
                $this->logger->debug(message: 'Skipping delivery for topic [{topic}] because no callback is bound for [{topicFilter}].', context: [
                    'topic' => $topic,
                    'topicFilter' => $subscriber->topicFilter,
                ]);

                continue;
            }

            try {
                call_user_func($callback, $topic, $message, $retained, $subscriber->getMatchedWildcards($topic));
            } catch (\Throwable $e) {
                $this->logger->error(message: 'Subscriber callback threw exception for published message on topic [{topic}].', context: [
                    'topic' => $topic,
                    'message' => $message,
                    'exception' => $e,
                ]);
            }
        }

        $this->runMessageReceivedEventHandlers($topic, $message, $qualityOfServiceLevel, $retained);
    }

    /**
     * Republishes pending messages.
     *
     * @throws DataTransferException
     * @throws InvalidMessageException
     */
    protected function resendPendingMessages(): void
    {
        $cutoff     = UtcTime::now($this->runtime->getClock())
            ->plusSeconds(-$this->runtime->getSettings()->getResendTimeout())
            ->toDateTimeImmutable();
        $messages   = $this->orderPendingOutgoingForReplay($this->repository->getPendingOutgoingLastSentBefore($cutoff));
        $generation = $this->runtime->getConnectionGeneration();

        foreach ($messages as $pending) {
            $now      = $this->runtime->currentDateTimeImmutable();
            $recorded = $this->repository->recordOutgoingTransmission($pending->messageId, $now);

            if ($recorded === null) {
                continue;
            }

            if ($recorded instanceof PendingPublish) {
                if ($recorded->isAwaitingPubComp()) {
                    $this->sendPublishRelease($recorded->messageId, true);
                } else {
                    $this->logger->debug(message: 'Re-publishing pending message to the broker.', context: [
                        'messageId' => $recorded->messageId,
                    ]);

                    $this->publishMessage(
                        topic: $recorded->topicName,
                        message: $recorded->payload,
                        qualityOfService: $recorded->qualityOfService,
                        retain: $recorded->retain,
                        messageId: $recorded->messageId,
                        isDuplicate: true
                    );
                }
            } elseif ($recorded instanceof PendingSubscribe) {
                $this->logger->debug(message: 'Re-sending pending subscribe request to the broker.', context: [
                    'messageId' => $recorded->messageId,
                ]);

                $data = $this->messageProcessor->buildSubscribeMessage($recorded->messageId, $recorded->subscriptions, true);
                $this->writeToSocketWithAutoReconnect($data);
            } elseif ($recorded instanceof PendingUnsubscribe) {
                $this->logger->debug(message: 'Re-sending pending unsubscribe request to the broker.', context: [
                    'messageId' => $recorded->messageId,
                ]);

                $data = $this->messageProcessor->buildUnsubscribeMessage($recorded->messageId, $recorded->topicFilters, true);
                $this->writeToSocketWithAutoReconnect($data);
            } else {
                throw new InvalidMessageException('Unexpected message type encountered while resending pending messages.');
            }

            if ($this->runtime->getConnectionGeneration() !== $generation) {
                // Reconnect recovery replays the complete durable pending set; stop this scan.
                return;
            }
        }
    }

    /**
     * Sends a publish acknowledgement for the given message identifier.
     *
     * @throws DataTransferException
     */
    protected function sendPublishAcknowledgement(int $messageId): void
    {
        $this->logger->debug(
            message: 'Sending publish acknowledgement to the broker (message id: {messageId}).',
            context: ['messageId' => $messageId]
        );

        $this->writeToSocketWithAutoReconnect($this->messageProcessor->buildPublishAcknowledgementMessage($messageId));
    }

    /**
     * Sends a publish received message for the given message identifier.
     *
     * @throws DataTransferException
     */
    protected function sendPublishReceived(int $messageId): void
    {
        $this->logger->debug(
            message: 'Sending publish received message to the broker (message id: {messageId}).',
            context: ['messageId' => $messageId]
        );

        $this->writeToSocketWithAutoReconnect($this->messageProcessor->buildPublishReceivedMessage($messageId));
    }

    /**
     * Sends a publish release message for the given message identifier.
     *
     * @throws DataTransferException
     */
    protected function sendPublishRelease(int $messageId, bool $isDuplicate = false): void
    {
        $this->logger->debug(
            message: 'Sending publish release message to the broker (message id: {messageId}).',
            context: ['messageId' => $messageId]
        );

        $this->writeToSocketWithAutoReconnect($this->messageProcessor->buildPublishReleaseMessage($messageId, $isDuplicate));
    }

    /**
     * Sends a publish complete message for the given message identifier.
     *
     * @throws DataTransferException
     */
    protected function sendPublishComplete(int $messageId): void
    {
        $this->logger->debug(
            message: 'Sending publish complete message to the broker (message id: {messageId}).',
            context: ['messageId' => $messageId]
        );

        $this->writeToSocketWithAutoReconnect($this->messageProcessor->buildPublishCompleteMessage($messageId));
    }

    /**
     * Sends a ping message to the broker to keep the connection alive.
     *
     * @throws DataTransferException
     */
    protected function ping(): void
    {
        $this->logger->debug('Sending ping to the broker to keep the connection alive.');

        $this->writeToSocketWithAutoReconnect($this->messageProcessor->buildPingRequestMessage());

        // Set the deadline for receiving a PINGRESP message according to MQTT specification requirements.
        $this->runtime->getPingTimer()->expectPingResponse();
    }

    /**
     * Handles a ping timeout by closing the socket and trying to reconnect if configured to do so.
     *
     * @throws DataTransferException
     */
    protected function handlePingTimeout(): void
    {
        $this->runtime->handlePingTimeout();
    }

    /**
     * Sends a disconnect message to the broker. Does not close the socket.
     *
     * @throws DataTransferException
     */
    protected function sendDisconnect(): void
    {
        $data = $this->messageProcessor->buildDisconnectMessage();

        $this->logger->debug('Sending disconnect package to the broker.');

        $this->writeToSocketWithAutoReconnect($data);
    }

    /**
     * Writes some data to the socket. If configured, this method will try to reconnect
     * in case of transmission errors.
     *
     * @throws DataTransferException
     */
    protected function writeToSocketWithAutoReconnect(string $data, ?int $length = null): void
    {
        $this->runtime->writeToSocketWithAutoReconnect($data, $length);
    }

    /**
     * Writes some data to the socket. If a {@see $length} is given, and it is shorter
     * than the data, only {@see $length} amount of bytes will be sent.
     *
     * @throws DataTransferException
     */
    protected function writeToSocket(string $data, ?int $length = null): void
    {
        $this->runtime->writeToSocket($data, $length);
    }

    /**
     * Reads data from the socket and tries to reconnect if configured to do so.
     *
     * @throws DataTransferException
     */
    protected function readFromSocketWithAutoReconnect(int $limit = ClientRuntime::SOCKET_READ_BUFFER_SIZE, bool $withoutBlocking = false): string
    {
        return $this->runtime->readFromSocketWithAutoReconnect($limit, $withoutBlocking);
    }

    /**
     * Reads data from the socket. If the second parameter {@see $withoutBlocking} is set to true,
     * a maximum of {@see $limit} bytes will be read and returned. If {@see $withoutBlocking} is set to false,
     * the method will wait until {@see $limit} bytes have been received.
     *
     * @throws DataTransferException
     */
    protected function readFromSocket(int $limit = ClientRuntime::SOCKET_READ_BUFFER_SIZE, bool $withoutBlocking = false): string
    {
        return $this->runtime->readFromSocket($limit, $withoutBlocking);
    }

    /**
     * Reads a byte range during the handshake without changing the protected readFromSocket() signature.
     *
     * @throws DataTransferException
     */
    private function readDuringHandshake(int $limit, float $deadline): string
    {
        $remaining = $deadline - $this->monotonicSeconds();
        if ($remaining <= 0.0) {
            throw new DataTransferException(
                code: DataTransferException::EXCEPTION_RX_DATA,
                error: 'Reading data from the socket timed out.'
            );
        }

        $timeout = min($remaining, (float) $this->runtime->getSettings()->getSocketTimeout());

        return $this->runtime->readFromSocket($limit, false, $timeout);
    }

    /**
     * Returns a monotonic timestamp in seconds, falling back to wall-clock time on 32-bit PHP builds.
     */
    private function monotonicSeconds(): float
    {
        try {
            return (float) $this->runtime->getClock()->monotonicNanoseconds() / 1_000_000_000;
        } catch (\TypeError) {
            return $this->runtime->getClock()->now();
        }
    }

    /**
     * Reads all the available data from the socket using non-blocking mode.
     *
     * @throws DataTransferException
     */
    protected function readAllAvailableDataFromSocket(bool $withAutoReconnectIfConfigured = false): string
    {
        return $this->runtime->readAllAvailableDataFromSocket($withAutoReconnectIfConfigured);
    }

    /**
     * Closes the socket connection immediately, without flushing queued data.
     */
    protected function closeSocket(): void
    {
        $this->runtime->closeTransport();
    }
}
