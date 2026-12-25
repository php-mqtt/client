<?php

declare(strict_types=1);

namespace Tests\Harness;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Contracts\Transport;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\DataTransferException;

/**
 * An in-memory {@see Transport} backed by a {@see ScriptedPeer}.
 *
 * The transport turns client writes into peer input and peer responses into
 * client reads. Outbound bytes can be fragmented into arbitrary chunk sizes or
 * coalesced into a single read, which makes packet boundary edge cases
 * deterministic. Blocking reads with no queued data fail immediately instead of
 * waiting on wall-clock time.
 *
 * @package Tests\Harness
 */
final class FakePeerTransport implements Transport
{
    public bool $connected = false;
    public bool $peerClosed = false;
    public int $connectAttempts = 0;
    public ?ConnectionSettings $settings = null;

    /** @var string[] */
    public array $written = [];

    /** @var int[] */
    public array $readChunkSizes = [];

    public int $maxReadSize = 0;
    public bool $throwOnBlockingReadWhenEmpty = true;

    private ScriptedPeer $peer;

    /**
     * FakePeerTransport constructor.
     */
    public function __construct(ScriptedPeer $peer)
    {
        $this->peer = $peer;
        $this->peer->attachTransport($this);
    }

    /**
     * {@inheritDoc}
     */
    public function connect(ConnectionSettings $settings): void
    {
        $this->connectAttempts++;

        if ($this->peer->shouldFailConnect()) {
            throw new ConnectingToBrokerFailedException(
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED,
                'Simulated connection failure.'
            );
        }

        $this->settings   = $settings;
        $this->connected  = true;
        $this->peerClosed = false;

        $this->peer->openConnection();
    }

    /**
     * {@inheritDoc}
     */
    public function write(string $data, ?int $length = null): int
    {
        if (!$this->connected || $this->peerClosed) {
            throw new DataTransferException(
                DataTransferException::EXCEPTION_TX_DATA,
                'The connection is not open.'
            );
        }

        $data = substr($data, 0, $length ?? strlen($data));

        $this->written[] = $data;

        $this->peer->writeFromClient($data);

        return strlen($data);
    }

    /**
     * {@inheritDoc}
     */
    public function read(int $limit = 8192, bool $withoutBlocking = false, ?float $timeout = null): string
    {
        $available = $this->peer->outboundLength();

        if ($available === 0) {
            if ($withoutBlocking) {
                return '';
            }

            if ($this->peerClosed || !$this->connected) {
                throw new DataTransferException(
                    DataTransferException::EXCEPTION_RX_DATA,
                    'The connection was closed by the peer.'
                );
            }

            if ($this->throwOnBlockingReadWhenEmpty) {
                throw new DataTransferException(
                    DataTransferException::EXCEPTION_RX_DATA,
                    'No data is available for a blocking read.'
                );
            }

            return '';
        }

        $size = $limit;

        if ($this->readChunkSizes !== []) {
            $size = min($size, array_shift($this->readChunkSizes));
        }

        if ($this->maxReadSize > 0) {
            $size = min($size, $this->maxReadSize);
        }

        return $this->peer->readOutbound(max(1, $size));
    }

    /**
     * {@inheritDoc}
     */
    public function waitForReadable(int $microseconds): ?bool
    {
        return $this->peer->outboundLength() > 0;
    }

    /**
     * {@inheritDoc}
     */
    public function shutdownWrite(): void
    {
        $this->connected = false;
    }

    /**
     * {@inheritDoc}
     */
    public function close(): void
    {
        $this->connected = false;

        $this->peer->closeConnection(true);
    }

    /**
     * {@inheritDoc}
     */
    public function isConnected(): bool
    {
        return $this->connected && !$this->peerClosed;
    }

    /**
     * Marks the connection as closed from the peer side while keeping queued bytes readable.
     */
    public function closeFromPeer(): void
    {
        $this->peerClosed = true;
        $this->connected  = false;
    }

    /**
     * Appends one-shot read chunk sizes used to fragment the next reads.
     */
    public function queueReadChunks(int ...$sizes): void
    {
        $this->readChunkSizes = array_merge($this->readChunkSizes, $sizes);
    }

    /**
     * Limits the number of bytes returned by every read.
     */
    public function setMaxReadSize(int $size): void
    {
        $this->maxReadSize = $size;
    }

    /**
     * Returns the number of response bytes waiting to be read by the client.
     */
    public function outboundBytesAvailable(): int
    {
        return $this->peer->outboundLength();
    }
}
