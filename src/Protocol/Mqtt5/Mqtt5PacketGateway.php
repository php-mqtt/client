<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Protocol\Packet;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\Runtime\ClientRuntime;

/**
 * Packet encoding, decoding and socket writing for the MQTT 5 protocol driver.
 *
 * Enforces the negotiated maximum packet size in both directions and centralizes
 * the reconnect behavior of outbound writes.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class Mqtt5PacketGateway
{
    /**
     * Creates a new packet gateway.
     */
    public function __construct(
        private Mqtt5DriverContext $context,
    )
    {
    }

    /**
     * Encodes an outbound packet and enforces the negotiated maximum packet size including fixed header.
     *
     * @throws ProtocolViolationException
     */
    public function encodeOutboundPacket(Mqtt5Session $session, Packet $packet): string
    {
        $encoded = $this->context->codec->encode($packet);

        $this->assertOutboundPacketSize($session, $packet, strlen($encoded));

        return $encoded;
    }

    /**
     * Enforces the negotiated maximum packet size for an already encoded outbound packet.
     *
     * @throws ProtocolViolationException
     */
    public function assertOutboundPacketSize(Mqtt5Session $session, Packet $packet, int $size): void
    {
        $maximum = $session->getConnectionInfo()?->maximumPacketSize;

        if ($maximum !== null && $size > $maximum) {
            throw new ProtocolViolationException(sprintf(
                'The outbound %s packet size [%d] exceeds the maximum packet size [%d] negotiated by the broker',
                $packet->getType()->value,
                $size,
                $maximum
            ));
        }
    }

    /**
     * Reads and decodes the next complete packet during the handshake.
     *
     * @throws ConnectingToBrokerFailedException
     */
    public function readNextPacket(
        ClientRuntime $runtime,
        ConnectionSettings $settings,
        float $startedAt,
        int $maximumPacketSize,
    ): Packet
    {
        while (true) {
            $packet        = null;
            $requiredBytes = -1;

            $decoded = $this->context->codec->tryDecode(
                $runtime->getReceiveBuffer()->raw(),
                $packet,
                $requiredBytes,
                $runtime->getReceiveBuffer()->offset()
            );

            $this->assertInboundPacketSizeWithinLimit($requiredBytes, $maximumPacketSize);

            if ($decoded) {
                $runtime->getReceiveBuffer()->consume($requiredBytes);

                /** @var Packet $packet */
                return $packet;
            }

            if ($runtime->now() - $startedAt > $settings->getConnectTimeout()) {
                throw new ConnectingToBrokerFailedException(
                    code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_BROKER_UNAVAILABLE,
                    error: 'The broker did not acknowledge the connection attempt within the configured connection timeout period.'
                );
            }

            $bytesToRead = $requiredBytes > 0
                ? max(1, $requiredBytes - $runtime->getReceiveBuffer()->length())
                : 1;

            $remainingConnectTimeout = $settings->getConnectTimeout() - ($runtime->now() - $startedAt);

            if ($remainingConnectTimeout <= 0) {
                throw new ConnectingToBrokerFailedException(
                    code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_BROKER_UNAVAILABLE,
                    error: 'The broker did not acknowledge the connection attempt within the configured connection timeout period.'
                );
            }

            $chunk = $runtime->readFromSocket(limit: $bytesToRead, withoutBlocking: false, timeout: $remainingConnectTimeout);

            if ($chunk !== '') {
                $runtime->getReceiveBuffer()->append($chunk);
            }
        }
    }

    /**
     * Returns the maximum inbound packet size configured for the active connection.
     */
    public function maximumInboundPacketSize(ClientRuntime $runtime): int
    {
        return $runtime->getSettings()->getMqtt5Options()?->maximumPacketSize ?? 268_435_455;
    }

    /**
     * Enforces the client's maximum inbound packet size as soon as the remaining length is known.
     *
     * @throws ProtocolViolationException
     */
    public function assertInboundPacketSizeWithinLimit(
        int $requiredBytes,
        int $maximumPacketSize,
        ?Mqtt5Session $session = null,
        ?ClientRuntime $runtime = null,
    ): void
    {
        if ($requiredBytes > 0 && $requiredBytes > $maximumPacketSize) {
            $message = sprintf(
                'The incoming packet size [%d] exceeds the maximum packet size [%d]',
                $requiredBytes,
                $maximumPacketSize
            );

            if ($session !== null && $runtime !== null) {
                $this->failWithDisconnect($session, $runtime, ReasonCode::PACKET_TOO_LARGE, $message);
            }

            throw new ProtocolViolationException($message);
        }
    }

    /**
     * Validates the packet currently at the start of the receive buffer without buffering its body.
     *
     * @throws ProtocolViolationException
     */
    public function assertBufferedInboundPacketSize(ClientRuntime $runtime, int $maximumPacketSize, ?Mqtt5Session $session = null): void
    {
        $packet        = null;
        $requiredBytes = -1;

        $this->context->codec->tryDecode(
            $runtime->getReceiveBuffer()->raw(),
            $packet,
            $requiredBytes,
            $runtime->getReceiveBuffer()->offset()
        );

        $this->assertInboundPacketSizeWithinLimit($requiredBytes, $maximumPacketSize, $session, $runtime);
    }

    /**
     * Sends a protocol-error DISCONNECT and aborts processing of the offending packet.
     *
     * @throws ProtocolViolationException
     */
    public function failWithDisconnect(
        Mqtt5Session $session,
        ClientRuntime $runtime,
        ReasonCode $reasonCode,
        string $message,
    ): never
    {
        try {
            $runtime->writeToSocket($this->encodeOutboundPacket($session, new DisconnectPacket($reasonCode)));
        } catch (\Throwable) {
            // The transport may already be unusable; preserve the protocol exception below.
        }

        throw new ProtocolViolationException($message);
    }

    /**
     * Writes a PUBLISH packet, rebuilding or replaying pending state on reconnect.
     *
     * @throws DataTransferException
     */
    public function writePublishPacket(ClientRuntime $runtime, string $encoded, PublishPacket $packet): bool
    {
        try {
            $runtime->writeToSocket($encoded);

            return true;
        } catch (DataTransferException $e) {
            if (!$runtime->getSettings()->shouldReconnectAutomatically()) {
                throw $e;
            }

            try {
                $runtime->reconnect();
            } catch (ConnectingToBrokerFailedException) {
                throw $e;
            }

            if ($packet->qualityOfService === QualityOfService::AT_MOST_ONCE) {
                // QoS 0 has no retry semantics. Reconnect may restore the client, but the
                // ambiguous QoS 0 PUBLISH is not sent again.
                return false;
            }

            // QoS 1/2 messages were replayed from logical pending state while connecting.
            return false;
        }
    }

    /**
     * Writes a queued packet, reconnecting if configured. Returns false when a reconnect took over.
     *
     * @throws DataTransferException
     */
    public function writeFlushedPacket(ClientRuntime $runtime, string $encoded, bool $allowReconnect = true): bool
    {
        try {
            $runtime->writeToSocket($encoded);

            return true;
        } catch (DataTransferException $e) {
            if (!$allowReconnect || !$runtime->getSettings()->shouldReconnectAutomatically()) {
                throw $e;
            }

            try {
                $runtime->reconnect();
            } catch (ConnectingToBrokerFailedException) {
                throw $e;
            }

            return false;
        }
    }

    /**
     * Writes a PUBREL packet. On reconnect the pending QoS 2 message state causes PUBREL replay.
     *
     * @throws DataTransferException
     */
    public function writePubRelPacket(ClientRuntime $runtime, int $packetId): void
    {
        $encoded = $this->encodeOutboundPacket($this->context->getSessionFromDriver(), new PubRelPacket($packetId));

        try {
            $runtime->writeToSocket($encoded);
        } catch (DataTransferException $e) {
            if (!$runtime->getSettings()->shouldReconnectAutomatically()) {
                throw $e;
            }

            try {
                $runtime->reconnect();
            } catch (ConnectingToBrokerFailedException) {
                throw $e;
            }
        }
    }
}
