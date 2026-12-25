<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\Protocol\Packet;
use PhpMqtt\Client\ReasonCode;

/**
 * Deterministic state machine for the MQTT 5 connection handshake.
 *
 * Only AUTH, CONNACK and DISCONNECT packets are legal while the handshake is
 * in progress. The state machine validates packet ordering, transitioning
 * rules and server DISCONNECT properties, but leaves encoding, reading,
 * authentication callbacks and error translation to the protocol driver.
 * Enhanced authentication is bounded to {@see self::MAX_AUTH_ROUNDS} broker
 * AUTH challenges.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class ConnectionHandshake
{
    /**
     * Maximum number of broker AUTH challenges accepted during the handshake.
     */
    public const MAX_AUTH_ROUNDS = 8;

    private ConnectionHandshakeState $state = ConnectionHandshakeState::AWAITING_CONNACK;

    private ?ConnAckPacket $connAck = null;

    private ?DisconnectPacket $disconnect = null;

    private int $authPacketCount = 0;

    /**
     * Creates a new connection handshake state machine.
     */
    public function __construct(
        private string $clientId,
        private Mqtt5ConnectionOptions $options,
        private bool $hasLocalSessionState = true,
    )
    {
    }

    /**
     * Returns the current handshake state.
     */
    public function getState(): ConnectionHandshakeState
    {
        return $this->state;
    }

    /**
     * Returns the accepted CONNACK packet, if the handshake received one.
     */
    public function getConnAck(): ?ConnAckPacket
    {
        return $this->connAck;
    }

    /**
     * Returns the accepted DISCONNECT packet, if the broker sent one.
     */
    public function getDisconnect(): ?DisconnectPacket
    {
        return $this->disconnect;
    }

    /**
     * Returns the number of accepted AUTH packets during the handshake.
     */
    public function getAuthPacketCount(): int
    {
        return $this->authPacketCount;
    }

    /**
     * Validates and accepts one incoming handshake packet.
     *
     * @throws ProtocolViolationException If the packet is not allowed in the current state or violates MQTT 5 rules.
     */
    public function accept(Packet $packet): void
    {
        if ($this->state->isTerminal()) {
            throw new ProtocolViolationException(sprintf(
                'Received a %s packet during the MQTT 5 connection handshake after it already reached the [%s] state',
                $packet->getType()->value,
                $this->state->value
            ));
        }

        if ($packet instanceof AuthPacket) {
            $this->acceptAuth($packet);

            return;
        }

        if ($packet instanceof ConnAckPacket) {
            $this->acceptConnAck($packet);

            return;
        }

        if ($packet instanceof DisconnectPacket) {
            $this->acceptDisconnect($packet);

            return;
        }

        throw new ProtocolViolationException(sprintf(
            'Expected an AUTH, CONNACK or DISCONNECT packet during the MQTT 5 connection handshake, received %s',
            $packet->getType()->value
        ));
    }

    /**
     * Validates and accepts an AUTH packet during the handshake.
     */
    private function acceptAuth(AuthPacket $packet): void
    {
        if ($packet->reasonCode !== ReasonCode::CONTINUE_AUTHENTICATION) {
            throw new ProtocolViolationException(sprintf(
                'The AUTH reason code [%s] is not valid during the MQTT 5 connection handshake',
                $packet->reasonCode->name
            ));
        }

        if ($this->options->authenticationMethod === null) {
            throw new ProtocolViolationException('Received an AUTH packet although enhanced authentication was not requested');
        }

        if ($packet->authenticationMethod === null || $packet->authenticationMethod !== $this->options->authenticationMethod) {
            throw new ProtocolViolationException('The AUTH authentication method does not match the method requested in CONNECT');
        }

        if ($this->authPacketCount >= self::MAX_AUTH_ROUNDS) {
            throw new ProtocolViolationException(sprintf(
                'The connection handshake exceeded the maximum number of %d AUTH rounds',
                self::MAX_AUTH_ROUNDS
            ));
        }

        $this->state = ConnectionHandshakeState::AUTHENTICATING;
        $this->authPacketCount++;
    }

    /**
     * Rejects a DISCONNECT packet received before a successful CONNACK.
     */
    private function acceptDisconnect(DisconnectPacket $packet): void
    {
        throw new ProtocolViolationException(
            'The broker must not send a DISCONNECT packet before a successful CONNACK'
        );
    }

    /**
     * Validates and accepts a CONNACK packet during the handshake.
     */
    private function acceptConnAck(ConnAckPacket $packet): void
    {
        if (!$this->options->requestResponseInformation && $packet->properties->responseInformation !== null) {
            throw new ProtocolViolationException(
                'The broker sent Response Information although it was not requested in CONNECT'
            );
        }

        if ($this->options->authenticationMethod === null && $packet->properties->authenticationMethod !== null) {
            throw new ProtocolViolationException(
                'The broker sent an Authentication Method in CONNACK although enhanced authentication was not requested'
            );
        }

        if ($packet->reasonCode->isError()) {
            $this->state   = ConnectionHandshakeState::FAILED;
            $this->connAck = $packet;

            return;
        }

        if ($packet->properties->authenticationMethod !== $this->options->authenticationMethod) {
            throw new ProtocolViolationException(
                'A successful CONNACK must include the authentication method requested in CONNECT'
            );
        }

        if ($this->options->cleanStart && $packet->sessionPresent) {
            throw new ProtocolViolationException('A CONNACK with the session present flag set is invalid after a CONNECT with Clean Start set to 1');
        }

        if ($packet->sessionPresent && !$this->hasLocalSessionState) {
            throw new ProtocolViolationException(
                'The broker reported an existing session although the client has no local session state to resume'
            );
        }

        if ($packet->properties->assignedClientIdentifier !== null && $this->clientId !== '') {
            throw new ProtocolViolationException(
                'The broker sent an assigned client identifier although the client supplied a non-empty client identifier'
            );
        }

        if ($packet->properties->assignedClientIdentifier === null && $this->clientId === '') {
            throw new ProtocolViolationException(
                'The broker accepted a connection with an empty client identifier but did not assign a client identifier'
            );
        }

        if ($packet->properties->assignedClientIdentifier === '') {
            throw new ProtocolViolationException(
                'The broker assigned an empty client identifier'
            );
        }

        $this->state   = ConnectionHandshakeState::COMPLETED;
        $this->connAck = $packet;
    }
}
