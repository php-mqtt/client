<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\Contracts\Repository;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\Protocol\PacketCodec;
use PhpMqtt\Client\Protocol\Session;
use PhpMqtt\Client\ServerDisconnect;

/**
 * Shared mutable state of one MQTT 5 protocol driver instance.
 *
 * The driver and its collaborators operate on the same connection-scoped state,
 * so it is kept in this internal context object instead of being duplicated.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class Mqtt5DriverContext
{
    public PacketCodec $codec;

    public string $clientId;

    public ?Repository $repository = null;

    public ?Mqtt5Session $session = null;

    public ?Mqtt5ConnectionOptions $connectOptions = null;

    public ?ServerDisconnect $lastServerDisconnect = null;

    public ?\Closure $authenticationHandler = null;

    public bool $hasConnectedBefore = false;

    public ?int $negotiatedSessionExpiryInterval = null;

    /**
     * Creates a new MQTT 5 driver context.
     */
    public function __construct(string $clientId = '', ?PacketCodec $codec = null)
    {
        $this->clientId = $clientId;
        $this->codec    = $codec ?? new Mqtt5PacketCodec();
    }

    /**
     * Returns the repository bound during the last connection attempt.
     *
     * @throws \LogicException
     */
    public function getRepository(): Repository
    {
        if ($this->repository === null) {
            throw new \LogicException('The MQTT 5 protocol driver is not connected to a repository.');
        }

        return $this->repository;
    }

    /**
     * Returns the active MQTT 5 session, preferring the most recent connection attempt.
     */
    public function getSession(Session $session): Mqtt5Session
    {
        if ($this->session !== null) {
            return $this->session;
        }

        if ($session instanceof Mqtt5Session) {
            return $session;
        }

        throw new \LogicException('The MQTT 5 protocol driver does not have an active session.');
    }

    /**
     * Returns the active session tracked by the driver.
     *
     * @throws \LogicException
     */
    public function getSessionFromDriver(): Mqtt5Session
    {
        if ($this->session === null) {
            throw new \LogicException('The MQTT 5 protocol driver does not have an active session.');
        }

        return $this->session;
    }
}
