<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Runtime;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Contracts\Clock;
use PhpMqtt\Client\Contracts\MqttClient;
use PhpMqtt\Client\Contracts\Transport;
use PhpMqtt\Client\Exceptions\ClientNotConnectedToBrokerException;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\MessageContext;
use PhpMqtt\Client\ServerDisconnect;
use Psr\Log\LoggerInterface;

/**
 * Protocol-neutral client runtime.
 *
 * The runtime owns the shared state and behavior of MQTT clients: the transport
 * lifecycle, read/write handling including auto-reconnect, receive buffer
 * management, ping timers, hooks, byte counters, reconnect scheduling and
 * common errors. Protocol specific packet handling stays in the client.
 *
 * @internal
 * @package PhpMqtt\Client\Runtime
 */
class ClientRuntime
{
    public const SOCKET_READ_BUFFER_SIZE = 8192;

    private ?ConnectionSettings $settings     = null;
    private ?MqttClient $client               = null;
    private string $buffer                    = '';
    private int $bufferOffset                 = 0;
    private bool $connected                   = false;
    private bool $interrupted                 = false;
    private int $bytesReceived                = 0;
    private int $bytesSent                    = 0;
    private ?float $lastPingAt                = null;
    private ?float $pingResponseExpectedUntil = null;
    private ?int $connectionKeepAliveInterval = null;
    private int $connectionGeneration         = 0;

    /** @var \Closure(): void|null */
    private ?\Closure $connectionClosedHandler = null;

    /** @var \Closure(bool): void|null */
    private ?\Closure $reconnectHandler = null;

    /** @var \SplObjectStorage<object, null> */
    private \SplObjectStorage $loopEventHandlers;

    /** @var \SplObjectStorage<object, null> */
    private \SplObjectStorage $publishEventHandlers;

    /** @var \SplObjectStorage<object, null> */
    private \SplObjectStorage $messageReceivedEventHandlers;

    /** @var \SplObjectStorage<object, null> */
    private \SplObjectStorage $connectedEventHandlers;

    /** @var \SplObjectStorage<object, null> */
    private \SplObjectStorage $serverDisconnectEventHandlers;

    private SubscriptionRegistry $subscriptionRegistry;

    /**
     * ClientRuntime constructor.
     */
    public function __construct(
        private Transport $transport,
        private Clock $clock,
        private LoggerInterface $logger,
    )
    {
        $this->loopEventHandlers             = new \SplObjectStorage();
        $this->publishEventHandlers          = new \SplObjectStorage();
        $this->messageReceivedEventHandlers  = new \SplObjectStorage();
        $this->connectedEventHandlers        = new \SplObjectStorage();
        $this->serverDisconnectEventHandlers = new \SplObjectStorage();
        $this->subscriptionRegistry          = new SubscriptionRegistry();
    }

    /**
     * Returns the logger used by the runtime.
     */
    public function getLogger(): LoggerInterface
    {
        return $this->logger;
    }

    /**
     * Returns the process-local subscription callback registry.
     */
    public function getSubscriptionRegistry(): SubscriptionRegistry
    {
        return $this->subscriptionRegistry;
    }

    /**
     * Returns the clock used by the runtime.
     */
    public function getClock(): Clock
    {
        return $this->clock;
    }

    /**
     * Sets the client instance used for hook invocation.
     */
    public function setClient(MqttClient $client): void
    {
        $this->client = $client;
    }

    /**
     * Returns the client instance used for hook invocation, if configured.
     */
    public function getClient(): ?MqttClient
    {
        return $this->client;
    }

    /**
     * Sets the settings used for the current and future connections.
     */
    public function setSettings(ConnectionSettings $settings): void
    {
        $this->settings = $settings;
    }

    /**
     * Returns the active connection settings.
     */
    public function getSettings(): ConnectionSettings
    {
        if ($this->settings === null) {
            throw new \LogicException('Connection settings have not been configured yet.');
        }

        return $this->settings;
    }

    /**
     * Registers the callback used to re-establish a connection while reconnecting.
     *
     * @param \Closure(bool): void $handler
     */
    public function setReconnectHandler(\Closure $handler): void
    {
        $this->reconnectHandler = $handler;
    }

    /**
     * Opens the underlying transport using the active settings.
     *
     * @throws ConnectingToBrokerFailedException
     */
    public function openTransport(): void
    {
        $this->connected                   = false;
        $this->connectionKeepAliveInterval = null;
        $this->lastPingAt                  = null;
        $this->pingResponseExpectedUntil   = null;
        $this->transport->connect($this->getSettings());
    }

    /**
     * Sets the keep alive interval negotiated for the current connection, without
     * modifying the immutable connection settings.
     */
    public function setConnectionKeepAliveInterval(?int $keepAliveInterval): void
    {
        $this->connectionKeepAliveInterval = $keepAliveInterval;
    }

    /**
     * Returns the keep alive interval negotiated for the current connection, if any.
     */
    public function getConnectionKeepAliveInterval(): ?int
    {
        return $this->connectionKeepAliveInterval;
    }

    /**
     * Returns the keep alive interval effectively used for the current connection.
     *
     * A value negotiated by the broker takes precedence over the configured value.
     */
    public function getEffectiveKeepAliveInterval(): int
    {
        return $this->connectionKeepAliveInterval ?? $this->getSettings()->getKeepAliveInterval();
    }

    /**
     * Closes the underlying transport and marks the runtime as disconnected.
     */
    public function closeTransport(): void
    {
        $wasConnected = $this->connected;

        $this->transport->close();
        $this->connected                   = false;
        $this->connectionKeepAliveInterval = null;
        $this->lastPingAt                  = null;
        $this->pingResponseExpectedUntil   = null;

        if ($wasConnected) {
            $this->notifyConnectionClosed();
        }
    }

    /**
     * Shuts down the write side of the transport and marks the runtime as disconnected.
     */
    public function shutdownTransport(): void
    {
        if ($this->transport->isConnected()) {
            $this->logger->debug('Closing the socket to the broker.');
        }

        $wasConnected = $this->connected;

        $this->transport->shutdownWrite();
        $this->connected                   = false;
        $this->connectionKeepAliveInterval = null;
        $this->lastPingAt                  = null;
        $this->pingResponseExpectedUntil   = null;

        if ($wasConnected) {
            $this->notifyConnectionClosed();
        }
    }

    /**
     * Registers a callback invoked when an established connection transitions to disconnected.
     *
     * @param \Closure(): void|null $handler
     */
    public function setConnectionClosedHandler(?\Closure $handler): void
    {
        $this->connectionClosedHandler = $handler;
    }

    /**
     * Invokes the connection-closed handler once for a live-to-disconnected transition.
     */
    private function notifyConnectionClosed(): void
    {
        if ($this->connectionClosedHandler !== null) {
            ($this->connectionClosedHandler)();
        }
    }

    /**
     * Marks the runtime as connected after the protocol handshake succeeded.
     */
    public function markConnected(): void
    {
        $this->pingResponseExpectedUntil = null;
        $this->connected                 = true;
    }

    /**
     * Returns whether the runtime is in a connected state.
     */
    public function isConnected(): bool
    {
        return $this->connected;
    }

    /**
     * Ensures the client is connected to a broker (or at least thinks it is).
     * This method does not account for closed sockets.
     *
     * @throws ClientNotConnectedToBrokerException
     */
    public function ensureConnected(): void
    {
        if (!$this->connected) {
            throw new ClientNotConnectedToBrokerException(
                'The client is not connected to a broker. The requested operation is impossible at this point.'
            );
        }
    }

    /**
     * Returns the total number of received bytes, across reconnects.
     */
    public function getReceivedBytes(): int
    {
        return $this->bytesReceived;
    }

    /**
     * Returns the total number of sent bytes, across reconnects.
     */
    public function getSentBytes(): int
    {
        return $this->bytesSent;
    }

    /**
     * Sets the interrupted flag, instructing the loop to exit.
     */
    public function interrupt(): void
    {
        $this->interrupted = true;
    }

    /**
     * Consumes a pending interrupt signal. Returns true if the loop should exit.
     */
    public function consumeInterrupt(): bool
    {
        if (!$this->interrupted) {
            return false;
        }

        $this->interrupted = false;

        return true;
    }

    /**
     * Appends data to the receive buffer.
     */
    public function appendToBuffer(string $data): void
    {
        if ($this->bufferOffset > 0) {
            $this->buffer       = substr($this->buffer, $this->bufferOffset);
            $this->bufferOffset = 0;
        }

        $this->buffer .= $data;
    }

    /**
     * Returns the unread portion of the receive buffer.
     */
    public function getBuffer(): string
    {
        return $this->bufferOffset === 0 ? $this->buffer : substr($this->buffer, $this->bufferOffset);
    }

    /**
     * Returns the full underlying receive buffer, including already consumed bytes.
     */
    public function getRawBuffer(): string
    {
        return $this->buffer;
    }

    /**
     * Returns the number of consumed bytes at the beginning of the underlying receive buffer.
     */
    public function getBufferOffset(): int
    {
        return $this->bufferOffset;
    }

    /**
     * Replaces the receive buffer contents.
     */
    public function setBuffer(string $buffer): void
    {
        $this->buffer       = $buffer;
        $this->bufferOffset = 0;
    }

    /**
     * Removes the given number of bytes from the beginning of the receive buffer.
     */
    public function consumeBuffer(int $length): void
    {
        if ($length < 0) {
            throw new \InvalidArgumentException(sprintf('The number of bytes to consume must not be negative, got %d.', $length));
        }

        if ($length >= $this->bufferLength()) {
            $this->buffer       = '';
            $this->bufferOffset = 0;

            return;
        }

        $this->bufferOffset += $length;
    }

    /**
     * Returns the number of bytes currently held in the receive buffer.
     */
    public function bufferLength(): int
    {
        return strlen($this->buffer) - $this->bufferOffset;
    }

    /**
     * Returns the current wall-clock time in seconds with microseconds.
     */
    public function now(): float
    {
        return $this->clock->now();
    }

    /**
     * Returns the current wall-clock time as a DateTime instance.
     */
    public function currentDateTime(): DateTime
    {
        $dateTime = DateTime::createFromFormat(format: 'U.u', datetime: sprintf('%.6F', $this->clock->now()));
        if ($dateTime === false) {
            return new DateTime();
        }

        return $dateTime->setTimezone(new DateTimeZone(date_default_timezone_get()));
    }

    /**
     * Returns the current wall-clock time as an immutable UTC DateTime instance.
     */
    public function currentDateTimeImmutable(): DateTimeImmutable
    {
        return \PhpMqtt\Client\Persistence\UtcTime::now($this->clock)->toDateTimeImmutable();
    }

    /**
     * Sleeps for the given amount of microseconds using the injected clock.
     */
    public function sleepMicroseconds(int $microseconds): void
    {
        $this->clock->sleepMicroseconds($microseconds);
    }

    /**
     * Waits for the transport to become readable.
     *
     * Returns true when data is available, false when the wait timed out, or
     * null when the transport cannot be selected and the caller should sleep.
     */
    public function waitForReadable(int $microseconds): ?bool
    {
        return $this->transport->waitForReadable($microseconds);
    }

    /**
     * Returns the next time the broker expects to be pinged.
     */
    public function nextPingAt(): float
    {
        $keepAliveInterval = $this->getEffectiveKeepAliveInterval();

        if ($keepAliveInterval <= 0) {
            return INF;
        }

        return ($this->lastPingAt ?? 0.0) + $keepAliveInterval;
    }

    /**
     * Returns whether it is time to send a keep-alive ping.
     */
    public function shouldSendPing(): bool
    {
        $keepAliveInterval = $this->getEffectiveKeepAliveInterval();

        if ($keepAliveInterval <= 0) {
            return false;
        }

        return $this->nextPingAt() <= $this->clock->now();
    }

    /**
     * Marks the start of the window in which a ping response is expected.
     */
    public function expectPingResponse(): void
    {
        $keepAliveInterval = $this->getEffectiveKeepAliveInterval();

        $this->pingResponseExpectedUntil = $keepAliveInterval > 0
            ? $this->clock->now() + $keepAliveInterval
            : null;
    }

    /**
     * Clears the pending ping response expectation.
     */
    public function clearPingResponseExpectation(): void
    {
        $this->pingResponseExpectedUntil = null;
    }

    /**
     * Handles a ping timeout by closing the transport and trying to reconnect if configured to do so.
     *
     * @throws DataTransferException
     */
    public function handlePingTimeout(): void
    {
        if ($this->pingResponseExpectedUntil === null || $this->clock->now() < $this->pingResponseExpectedUntil) {
            return;
        }

        $this->logger->warning(
            'The broker did not respond to our ping request within the configured keep alive interval. Assuming the connection is dead.'
        );

        $this->closeTransport();

        $this->lastPingAt                = null;
        $this->pingResponseExpectedUntil = null;

        if (!$this->getSettings()->shouldReconnectAutomatically()) {
            throw new DataTransferException(
                code: DataTransferException::EXCEPTION_RX_DATA,
                error: 'No ping response received in time. The connection is dead.'
            );
        }

        $this->reconnect();
    }

    /**
     * Writes some data to the socket. If a {@see $length} is given, and it is shorter
     * than the data, only {@see $length} amount of bytes will be sent.
     *
     * @throws DataTransferException
     */
    public function writeToSocket(string $data, ?int $length = null): void
    {
        $calculatedLength = strlen($data);
        $length           = min($length ?? $calculatedLength, $calculatedLength);

        try {
            $written = $this->transport->write($data, $length);
        } catch (DataTransferException $e) {
            if (!$this->transport->isConnected()) {
                $wasConnected    = $this->connected;
                $this->connected = false;

                if ($wasConnected) {
                    $this->notifyConnectionClosed();
                }
            }

            throw $e;
        }

        $this->bytesSent += $written;

        // Never log raw packet bytes: MQTT packets may contain credentials, passwords,
        // will payloads or enhanced authentication data that must not reach log sinks.
        $this->logger->debug(message: 'Sent {bytes} bytes over the socket.', context: ['bytes' => $written]);

        // After writing successfully to the socket, the broker should have received a new message from us.
        // Because we only need to send a ping if no other messages are delivered, we can safely reset the ping timer.
        $this->lastPingAt = $this->clock->now();
    }

    /**
     * Writes data to the socket and tries to reconnect if configured to do so.
     *
     * @throws DataTransferException
     */
    public function writeToSocketWithAutoReconnect(string $data, ?int $length = null): void
    {
        try {
            $this->writeToSocket($data, $length);
        } catch (DataTransferException $e) {
            if (!$this->getSettings()->shouldReconnectAutomatically()) {
                throw $e;
            }

            try {
                $this->reconnect();
            } catch (ConnectingToBrokerFailedException) {
                $this->logger->error('Automatically reconnecting to the broker while writing data to the socket failed.');

                // Throw the original exception.
                throw $e;
            }

            // Do not retry the original bytes after reconnecting. Reconnect recovery rebuilds
            // and replays durable pending operations from the repository; retrying stale bytes
            // would duplicate persisted operations or resend obsolete acknowledgements.
        }
    }

    /**
     * Returns the monotonically increasing connection generation, incremented after a successful reconnect.
     */
    public function getConnectionGeneration(): int
    {
        return $this->connectionGeneration;
    }

    /**
     * Reads data from the socket. If the second parameter {@see $withoutBlocking} is set to true,
     * a maximum of {@see $limit} bytes will be read and returned. If {@see $withoutBlocking} is set to false,
     * the method will wait until {@see $limit} bytes have been received.
     *
     * @throws DataTransferException
     */
    public function readFromSocket(int $limit = self::SOCKET_READ_BUFFER_SIZE, bool $withoutBlocking = false, ?float $timeout = null): string
    {
        if (!$withoutBlocking) {
            $this->logger->debug(message: 'Waiting for {bytes} bytes of data.', context: ['bytes' => $limit]);
        }

        try {
            $result = $this->transport->read($limit, $withoutBlocking, $timeout);
        } catch (DataTransferException $e) {
            if (!$this->transport->isConnected()) {
                $wasConnected    = $this->connected;
                $this->connected = false;

                if ($wasConnected) {
                    $this->notifyConnectionClosed();
                }
            }

            throw $e;
        }

        $this->bytesReceived += strlen($result);

        // Never log raw packet bytes: MQTT packets may contain credentials, passwords,
        // will payloads or enhanced authentication data that must not reach log sinks.
        if ($withoutBlocking) {
            $this->logger->debug(message: 'Read {bytes} bytes from the socket (without blocking).', context: ['bytes' => strlen($result)]);
        } else {
            $this->logger->debug(message: 'Read {bytes} bytes from the socket.', context: ['bytes' => strlen($result)]);
        }

        return $result;
    }

    /**
     * Reads data from the socket and tries to reconnect if configured to do so.
     *
     * @throws DataTransferException
     */
    public function readFromSocketWithAutoReconnect(int $limit = self::SOCKET_READ_BUFFER_SIZE, bool $withoutBlocking = false): string
    {
        try {
            return $this->readFromSocket($limit, $withoutBlocking);
        } catch (DataTransferException $e) {
            if (!$this->getSettings()->shouldReconnectAutomatically()) {
                throw $e;
            }

            try {
                $this->reconnect();
            } catch (ConnectingToBrokerFailedException) {
                $this->logger->error('Automatically reconnecting to the broker while reading data from the socket failed.');

                // Throw the original exception.
                throw $e;
            }

            // Retry reading from the socket. If this fails again, the exception is thrown as-is.
            return $this->readFromSocket($limit, $withoutBlocking);
        }
    }

    /**
     * Reads all the available data from the socket using non-blocking mode.
     *
     * @throws DataTransferException
     */
    public function readAllAvailableDataFromSocket(bool $withAutoReconnectIfConfigured = false): string
    {
        $result = '';

        while (true) {
            $buffer = ($withAutoReconnectIfConfigured && $this->getSettings()->shouldReconnectAutomatically())
                ? $this->readFromSocketWithAutoReconnect(self::SOCKET_READ_BUFFER_SIZE, true)
                : $this->readFromSocket(self::SOCKET_READ_BUFFER_SIZE, true);

            $result .= $buffer;

            if (strlen($buffer) < self::SOCKET_READ_BUFFER_SIZE) {
                break;
            }
        }

        return $result;
    }

    /**
     * Attempts to reconnect to the broker. If a connection cannot be established within the configured
     * number of retries, the last caught exception is thrown.
     *
     * @throws ConnectingToBrokerFailedException
     */
    public function reconnect(): void
    {
        if ($this->reconnectHandler === null) {
            throw new \LogicException('No reconnect handler has been configured.');
        }

        $settings                      = $this->getSettings();
        $maxReconnectAttempts          = $settings->getMaxReconnectAttempts();
        $delayBetweenReconnectAttempts = $settings->getDelayBetweenReconnectAttempts();

        for ($i = 1; $i <= $maxReconnectAttempts; $i++) {
            try {
                ($this->reconnectHandler)(true);
                $this->connectionGeneration++;

                return;
            } catch (ConnectingToBrokerFailedException $e) {
                if ($i === $maxReconnectAttempts) {
                    throw $e;
                }

                if ($delayBetweenReconnectAttempts > 0) {
                    $this->clock->sleepMicroseconds($delayBetweenReconnectAttempts * 1000);
                }
            }
        }
    }

    /**
     * Registers a loop event handler which is called each iteration of the loop.
     */
    public function registerLoopEventHandler(\Closure $callback): void
    {
        $this->loopEventHandlers->offsetSet($callback);
    }

    /**
     * Unregisters a loop event handler.
     */
    public function unregisterLoopEventHandler(?\Closure $callback = null): void
    {
        if ($callback === null) {
            $this->loopEventHandlers->removeAll($this->loopEventHandlers);
        } else {
            $this->loopEventHandlers->offsetUnset($callback);
        }
    }

    /**
     * Runs all registered loop event handlers with the given parameters.
     * Each event handler is executed in a try-catch block to avoid spilling exceptions.
     */
    public function runLoopEventHandlers(MqttClient $client, float $elapsedTime): void
    {
        foreach ($this->loopEventHandlers as $handler) {
            try {
                call_user_func($handler, $client, $elapsedTime);
            } catch (\Throwable $e) {
                $this->logger->error(message: 'Loop hook callback threw exception.', context: ['exception' => $e]);
            }
        }
    }

    /**
     * Registers a publish event handler which is called when a message is published.
     */
    public function registerPublishEventHandler(\Closure $callback): void
    {
        $this->publishEventHandlers->offsetSet($callback);
    }

    /**
     * Unregisters a publish event handler.
     */
    public function unregisterPublishEventHandler(?\Closure $callback = null): void
    {
        if ($callback === null) {
            $this->publishEventHandlers->removeAll($this->publishEventHandlers);
        } else {
            $this->publishEventHandlers->offsetUnset($callback);
        }
    }

    /**
     * Runs all the registered publish event handlers with the given parameters.
     * Each event handler is executed in a try-catch block to avoid spilling exceptions.
     */
    public function runPublishEventHandlers(
        MqttClient $client,
        string $topic,
        string $message,
        ?int $messageId,
        int $qualityOfService,
        bool $retain,
    ): void
    {
        foreach ($this->publishEventHandlers as $handler) {
            try {
                call_user_func($handler, $client, $topic, $message, $messageId, $qualityOfService, $retain);
            } catch (\Throwable $e) {
                $this->logger->error(message: 'Publish hook callback threw exception for published message on topic [{topic}].', context: [
                    'topic' => $topic,
                    'exception' => $e,
                ]);
            }
        }
    }

    /**
     * Registers an event handler which is called when a message is received from the broker.
     */
    public function registerMessageReceivedEventHandler(\Closure $callback): void
    {
        $this->messageReceivedEventHandlers->offsetSet($callback);
    }

    /**
     * Unregisters a message received event handler.
     */
    public function unregisterMessageReceivedEventHandler(?\Closure $callback = null): void
    {
        if ($callback === null) {
            $this->messageReceivedEventHandlers->removeAll($this->messageReceivedEventHandlers);
        } else {
            $this->messageReceivedEventHandlers->offsetUnset($callback);
        }
    }

    /**
     * Runs all the registered message received event handlers with the given parameters.
     * Each event handler is executed in a try-catch block to avoid spilling exceptions.
     *
     * MQTT 5 clients may pass an optional {@see \PhpMqtt\Client\MessageContext} as sixth
     * argument. Existing handlers declaring five parameters keep working unchanged.
     */
    public function runMessageReceivedEventHandlers(
        MqttClient $client,
        string $topic,
        string $message,
        int $qualityOfService,
        bool $retained,
        ?MessageContext $context = null,
    ): void
    {
        foreach ($this->messageReceivedEventHandlers as $handler) {
            try {
                if ($context !== null) {
                    call_user_func($handler, $client, $topic, $message, $qualityOfService, $retained, $context);
                } else {
                    call_user_func($handler, $client, $topic, $message, $qualityOfService, $retained);
                }
            } catch (\Throwable $e) {
                $this->logger->error(message: 'Received message hook callback threw exception for received message on topic [{topic}].', context: [
                    'topic' => $topic,
                    'exception' => $e,
                ]);
            }
        }
    }

    /**
     * Registers an event handler which is called when the client established a connection to the broker.
     */
    public function registerConnectedEventHandler(\Closure $callback): void
    {
        $this->connectedEventHandlers->offsetSet($callback);
    }

    /**
     * Unregisters a connected event handler.
     */
    public function unregisterConnectedEventHandler(?\Closure $callback = null): void
    {
        if ($callback === null) {
            $this->connectedEventHandlers->removeAll($this->connectedEventHandlers);
        } else {
            $this->connectedEventHandlers->offsetUnset($callback);
        }
    }

    /**
     * Runs all registered connected event handlers.
     * Each event handler is executed in a try-catch block to avoid spilling exceptions.
     */
    public function runConnectedEventHandlers(MqttClient $client, bool $isAutoReconnect): void
    {
        foreach ($this->connectedEventHandlers as $handler) {
            try {
                call_user_func($handler, $client, $isAutoReconnect);
            } catch (\Throwable $e) {
                $this->logger->error(message: 'Connected hook callback threw exception.', context: ['exception' => $e]);
            }
        }
    }

    /**
     * Registers an event handler which is called when the broker sends a DISCONNECT packet.
     */
    public function registerServerDisconnectEventHandler(\Closure $callback): void
    {
        $this->serverDisconnectEventHandlers->offsetSet($callback);
    }

    /**
     * Unregisters a server disconnect event handler.
     */
    public function unregisterServerDisconnectEventHandler(?\Closure $callback = null): void
    {
        if ($callback === null) {
            $this->serverDisconnectEventHandlers->removeAll($this->serverDisconnectEventHandlers);
        } else {
            $this->serverDisconnectEventHandlers->offsetUnset($callback);
        }
    }

    /**
     * Runs all registered server disconnect event handlers.
     * Each event handler is executed in a try-catch block to avoid spilling exceptions.
     */
    public function runServerDisconnectEventHandlers(MqttClient $client, ServerDisconnect $disconnect): void
    {
        foreach ($this->serverDisconnectEventHandlers as $handler) {
            try {
                call_user_func($handler, $client, $disconnect);
            } catch (\Throwable $e) {
                $this->logger->error(message: 'Server disconnect hook callback threw exception.', context: ['exception' => $e]);
            }
        }
    }
}
