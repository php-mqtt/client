<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Contracts;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\DataTransferException;

/**
 * A byte-stream transport used by the client runtime.
 *
 * Implementations are responsible for opening the connection (including TLS)
 * and for reading from and writing to the underlying stream. The runtime owns
 * the protocol-neutral state such as buffers, timers, hooks and reconnect
 * scheduling on top of this transport.
 *
 * @package PhpMqtt\Client\Contracts
 */
interface Transport
{
    /**
     * Opens a connection to the broker using the given settings.
     *
     * @throws ConnectingToBrokerFailedException
     */
    public function connect(ConnectionSettings $settings): void;

    /**
     * Writes the given data to the transport. If {@see $length} is given and shorter
     * than the data, only {@see $length} bytes are written. Implementations must
     * attempt to finish partial writes within the configured socket timeout and
     * return the number of bytes written, or throw if the write could not complete.
     *
     * @throws DataTransferException
     */
    public function write(string $data, ?int $length = null): int;

    /**
     * Reads data from the transport. When {@see $withoutBlocking} is true, at most
     * {@see $limit} currently available bytes are returned. Otherwise the method
     * waits until {@see $limit} bytes have been received, the stream reaches EOF,
     * or the optional timeout (in seconds) expires.
     *
     * @throws DataTransferException
     */
    public function read(int $limit = 8192, bool $withoutBlocking = false, ?float $timeout = null): string;

    /**
     * Waits until the transport becomes readable or the given timeout elapses.
     *
     * Returns true when the transport is readable, false when the timeout
     * elapsed, or null when the transport cannot be selected.
     */
    public function waitForReadable(int $microseconds): ?bool;

    /**
     * Shuts down the write side of the transport, if supported.
     */
    public function shutdownWrite(): void;

    /**
     * Closes the transport immediately without flushing queued data.
     */
    public function close(): void;

    /**
     * Returns whether the transport currently holds an open connection.
     */
    public function isConnected(): bool;
}
