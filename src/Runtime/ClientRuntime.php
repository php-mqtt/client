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

    private ?ConnectionSettings $settings = null;
    private ?MqttClient $client           = null;
    private bool $connected               = false;
    private bool $interrupted             = false;
    private int $bytesReceived            = 0;
    private int $bytesSent                = 0;
    private int $connectionGeneration     = 0;

    private static ?DateTimeZone $utcTimezone = null;

    /** @var \Closure(): void|null */
    private ?\Closure $connectionClosedHandler = null;

    /** @var \Closure(bool): void|null */
    private ?\Closure $reconnectHandler = null;

    private EventHookRegistry $hooks;
    private PingTimer $pingTimer;
    private ReceiveBuffer $receiveBuffer;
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
        $this->hooks                = new EventHookRegistry($this->logger);
        $this->pingTimer            = new PingTimer($this->clock);
        $this->receiveBuffer        = new ReceiveBuffer();
        $this->subscriptionRegistry = new SubscriptionRegistry();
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
     * Returns the registry holding all client lifecycle event handlers.
     */
    public function getHooks(): EventHookRegistry
    {
        return $this->hooks;
    }

    /**
     * Returns the keep-alive ping timer of the runtime.
     */
    public function getPingTimer(): PingTimer
    {
        return $this->pingTimer;
    }

    /**
     * Returns the receive buffer of the runtime.
     */
    public function getReceiveBuffer(): ReceiveBuffer
    {
        return $this->receiveBuffer;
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

        $this->pingTimer->setSettings($settings);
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
        $this->connected = false;
        $this->pingTimer->reset();
        $this->transport->connect($this->getSettings());
    }

    /**
     * Closes the underlying transport and marks the runtime as disconnected.
     */
    public function closeTransport(): void
    {
        $wasConnected = $this->connected;

        $this->transport->close();
        $this->connected = false;
        $this->pingTimer->reset();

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
        $this->connected = false;
        $this->pingTimer->reset();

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
        $this->pingTimer->clearPingResponseExpectation();
        $this->connected = true;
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
        $timestamp    = $this->clock->now();
        $seconds      = (int) floor($timestamp);
        $microseconds = (int) round(($timestamp - $seconds) * 1_000_000);

        if ($microseconds >= 1_000_000) {
            ++$seconds;
            $microseconds = 0;
        }

        self::$utcTimezone ??= new DateTimeZone('UTC');

        return (new DateTimeImmutable(sprintf('@%d.%06d', $seconds, $microseconds)))
            ->setTimezone(self::$utcTimezone);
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
     * Handles a ping timeout by closing the transport and trying to reconnect if configured to do so.
     *
     * @throws DataTransferException
     */
    public function handlePingTimeout(): void
    {
        if (!$this->pingTimer->isPingResponseOverdue()) {
            return;
        }

        $this->logger->warning(
            'The broker did not respond to our ping request within the configured keep alive interval. Assuming the connection is dead.'
        );

        $this->closeTransport();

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
        $this->pingTimer->markPingSent();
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
        $result = null;
        $chunks = null;

        while (true) {
            $buffer = ($withAutoReconnectIfConfigured && $this->getSettings()->shouldReconnectAutomatically())
                ? $this->readFromSocketWithAutoReconnect(self::SOCKET_READ_BUFFER_SIZE, true)
                : $this->readFromSocket(self::SOCKET_READ_BUFFER_SIZE, true);

            if ($result === null) {
                $result = $buffer;
            } else {
                if ($chunks === null) {
                    $chunks = [$result];
                }

                $chunks[] = $buffer;
            }

            if (strlen($buffer) < self::SOCKET_READ_BUFFER_SIZE) {
                break;
            }
        }

        if ($chunks !== null) {
            return implode('', $chunks);
        }

        return $result ?? '';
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
}
