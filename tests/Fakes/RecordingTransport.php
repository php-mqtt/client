<?php

declare(strict_types=1);

namespace Tests\Fakes;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Contracts\Transport;

/**
 * Transport decorator that records each written MQTT packet into a shared event log.
 *
 * The first byte and (for QoS > 0 publishes and acknowledgement packets) the packet identifier
 * are decoded so tests can correlate wire writes with repository transitions.
 *
 * @package Tests\Fakes
 */
final class RecordingTransport implements Transport
{
    private const PACKET_NAMES = [
        1  => 'CONNECT',
        2  => 'CONNACK',
        3  => 'PUBLISH',
        4  => 'PUBACK',
        5  => 'PUBREC',
        6  => 'PUBREL',
        7  => 'PUBCOMP',
        8  => 'SUBSCRIBE',
        9  => 'SUBACK',
        10 => 'UNSUBSCRIBE',
        11 => 'UNSUBACK',
        12 => 'PINGREQ',
        13 => 'PINGRESP',
        14 => 'DISCONNECT',
    ];

    public function __construct(
        private readonly Transport $transport,
        private readonly RepositoryEventLog $log,
    )
    {
    }

    /**
     * {@inheritDoc}
     */
    public function connect(ConnectionSettings $settings): void
    {
        $this->transport->connect($settings);
    }

    /**
     * {@inheritDoc}
     */
    public function write(string $data, ?int $length = null): int
    {
        $written = $this->transport->write($data, $length);
        $payload = substr($data, 0, $written);

        if ($payload !== '') {
            $this->log->record($this->describePacket($payload));
        }

        return $written;
    }

    /**
     * {@inheritDoc}
     */
    public function read(int $limit = 8192, bool $withoutBlocking = false, ?float $timeout = null): string
    {
        return $this->transport->read($limit, $withoutBlocking, $timeout);
    }

    /**
     * {@inheritDoc}
     */
    public function waitForReadable(int $microseconds): ?bool
    {
        return $this->transport->waitForReadable($microseconds);
    }

    /**
     * {@inheritDoc}
     */
    public function shutdownWrite(): void
    {
        $this->transport->shutdownWrite();
    }

    /**
     * {@inheritDoc}
     */
    public function close(): void
    {
        $this->transport->close();
    }

    /**
     * {@inheritDoc}
     */
    public function isConnected(): bool
    {
        return $this->transport->isConnected();
    }

    /**
     * Builds a readable event name such as `wire.PUBLISH#1` for the written MQTT packet.
     */
    private function describePacket(string $packet): string
    {
        if (strlen($packet) < 2) {
            return 'wire.INCOMPLETE';
        }

        $header      = ord($packet[0]);
        $type        = $header >> 4;
        $flags       = $header & 0x0F;
        $name        = self::PACKET_NAMES[$type] ?? ('TYPE' . $type);
        $offset      = 1;
        $multiplier  = 1;
        $remaining   = 0;

        do {
            if (!isset($packet[$offset])) {
                return 'wire.' . $name;
            }

            $byte        = ord($packet[$offset]);
            $remaining  += ($byte & 0x7F) * $multiplier;
            $multiplier *= 128;
            $offset++;
        } while (($byte & 0x80) !== 0 && $offset < strlen($packet));

        $packetId = $this->extractPacketId($packet, $offset, $type, $flags, $remaining);

        return 'wire.' . $name . ($packetId === null ? '' : '#' . $packetId);
    }

    /**
     * Extracts the packet identifier from the variable header of packets that carry one.
     */
    private function extractPacketId(string $packet, int $offset, int $type, int $flags, int $remaining): ?int
    {
        if ($type === 3) {
            if ((($flags >> 1) & 0x03) === 0) {
                return null;
            }

            if (strlen($packet) < $offset + 2) {
                return null;
            }

            $topicLength = (ord($packet[$offset]) << 8) | ord($packet[$offset + 1]);
            $idOffset    = $offset + 2 + $topicLength;

            if (strlen($packet) < $idOffset + 2) {
                return null;
            }

            return (ord($packet[$idOffset]) << 8) | ord($packet[$idOffset + 1]);
        }

        if (in_array($type, [4, 5, 6, 7, 8, 10, 9, 11], true) && $remaining >= 2) {
            if (strlen($packet) < $offset + 2) {
                return null;
            }

            return (ord($packet[$offset]) << 8) | ord($packet[$offset + 1]);
        }

        return null;
    }
}
