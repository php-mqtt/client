<?php

declare(strict_types=1);

namespace Tests\Harness;

use RuntimeException;

/**
 * A minimal raw-socket MQTT 5 connection used by broker smoke tests.
 *
 * It intentionally bypasses the library client so broker capability and
 * protocol behavior can be verified independently of the client implementation.
 *
 * @package Tests\Harness
 */
final class BrokerConnection
{
    /** @var resource|null */
    private $socket = null;

    /**
     * BrokerConnection constructor.
     */
    public function __construct(
        private string $host,
        private int $port,
        private float $timeout = 3.0,
    ) {
    }

    /**
     * Opens the TCP connection to the broker.
     */
    public function open(): void
    {
        $errno  = 0;
        $errstr = '';

        $socket = @stream_socket_client(
            sprintf('tcp://%s:%d', $this->host, $this->port),
            $errno,
            $errstr,
            $this->timeout
        );

        if ($socket === false) {
            throw new RuntimeException(sprintf( // NOSONAR
                'Could not connect to the MQTT 5 broker at %s:%d (%d: %s). Is a Mosquitto 2.x broker running?',
                $this->host,
                $this->port,
                $errno,
                $errstr
            ));
        }

        stream_set_blocking($socket, true);

        $this->socket = $socket;
    }

    /**
     * Writes the complete packet to the broker.
     */
    public function send(string $packet): void
    {
        $socket  = $this->requireSocket();
        $length  = strlen($packet);
        $written = 0;

        while ($written < $length) {
            $result = @fwrite($socket, substr($packet, $written));

            if ($result === false || $result === 0) {
                throw new RuntimeException('Failed to write an MQTT 5 packet to the broker.'); // NOSONAR
            }

            $written += $result;
        }
    }

    /**
     * Reads one complete packet from the broker or throws on timeout/EOF.
     */
    public function readPacket(?float $timeout = null): string
    {
        $packet = $this->tryReadPacket($timeout ?? $this->timeout);

        if ($packet === null) {
            throw new RuntimeException(sprintf( // NOSONAR
                'Timed out after %.1fs waiting for an MQTT 5 packet from %s:%d.',
                $timeout ?? $this->timeout,
                $this->host,
                $this->port
            ));
        }

        return $packet;
    }

    /**
     * Reads one complete packet from the broker, returning null on timeout.
     */
    public function tryReadPacket(?float $timeout = null): ?string
    {
        $socket  = $this->requireSocket();
        $timeout = $timeout ?? $this->timeout;

        if (!$this->waitForData($socket, $timeout)) {
            return null;
        }

        $header = fread($socket, 1);

        if ($header === '' || $header === false) {
            if (feof($socket)) {
                throw new RuntimeException('The broker closed the connection unexpectedly.'); // NOSONAR
            }

            return null;
        }

        $lengthBytes = '';
        $remaining   = 0;
        $multiplier  = 1;
        $bytes       = 0;

        do {
            $byte         = $this->readExact($socket, 1, $timeout);
            $lengthBytes .= $byte;
            $remaining   += (ord($byte) & 0x7F) * $multiplier;
            $multiplier  *= 128;
            $bytes++;

            if ($bytes > 4) {
                throw new RuntimeException('The broker sent a malformed remaining length.'); // NOSONAR
            }
        } while ((ord($byte) & 0x80) !== 0);

        $body = $remaining > 0 ? $this->readExact($socket, $remaining, $timeout) : '';

        return $header . $lengthBytes . $body;
    }

    /**
     * Sends a normal DISCONNECT packet and closes the socket.
     */
    public function disconnect(int $reasonCode = 0): void
    {
        if ($this->socket !== null) {
            $this->send(Mqtt5Wire::disconnect($reasonCode));
        }

        $this->close();
    }

    /**
     * Closes the socket without sending a DISCONNECT packet.
     */
    public function close(): void
    {
        if ($this->socket !== null) {
            @fclose($this->socket);
            $this->socket = null;
        }
    }

    /**
     * Determines whether the socket is currently open.
     */
    public function isOpen(): bool
    {
        return $this->socket !== null;
    }

    /**
     * Closes the socket when the connection object is destroyed.
     */
    public function __destruct()
    {
        $this->close();
    }

    /**
     * Returns the open socket or throws if the connection was not opened.
     *
     * @return resource
     */
    private function requireSocket()
    {
        if ($this->socket === null) {
            throw new RuntimeException('The broker connection has not been opened yet.'); // NOSONAR
        }

        return $this->socket;
    }

    /**
     * Waits until the socket has data available or the timeout expires.
     *
     * @param resource $socket
     */
    private function waitForData($socket, float $timeout): bool
    {
        $read   = [$socket];
        $write  = null;
        $except = null;

        $seconds      = (int) floor($timeout);
        $microseconds = (int) round(($timeout - $seconds) * 1_000_000);

        $ready = @stream_select($read, $write, $except, $seconds, $microseconds);

        if ($ready === false) {
            throw new RuntimeException('stream_select() failed while reading from the broker.'); // NOSONAR
        }

        return $ready > 0;
    }

    /**
     * Reads exactly the given number of bytes from the socket.
     *
     * @param resource $socket
     */
    private function readExact($socket, int $length, float $timeout): string
    {
        $data = '';

        while (strlen($data) < $length) {
            if (!$this->waitForData($socket, $timeout)) {
                throw new RuntimeException(sprintf( // NOSONAR
                    'Timed out after %.1fs waiting for %d more byte(s) from the broker.',
                    $timeout,
                    $length - strlen($data)
                ));
            }

            $chunk = fread($socket, $length - strlen($data));

            if ($chunk === '' || $chunk === false) {
                if (feof($socket)) {
                    throw new RuntimeException('The broker closed the connection in the middle of a packet.'); // NOSONAR
                }

                continue;
            }

            $data .= $chunk;
        }

        return $data;
    }
}
