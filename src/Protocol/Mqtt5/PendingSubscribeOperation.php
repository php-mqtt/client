<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\AcknowledgementHandle;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\Subscription;

/**
 * Tracks one logical MQTT 5 subscribe operation across one or more SUBSCRIBE packets.
 *
 * Multiple packets are only required when the subscriptions of a single
 * {@see \PhpMqtt\Client\SubscribeOptions} request carry different subscription
 * identifiers or user properties, because those properties are packet-level on the wire.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class PendingSubscribeOperation
{
    /**
     * All requested subscriptions indexed by their original position in the request.
     *
     * @var array<int, Subscription>
     */
    public array $subscriptionsByIndex = [];

    /**
     * Mapping of SUBSCRIBE packet identifiers to the original request indices in that packet.
     *
     * @var array<int, int[]>
     */
    public array $packetIndices = [];

    /**
     * SUBACK reason codes collected so far, indexed by the original request position.
     *
     * @var array<int, ReasonCode>
     */
    public array $reasonCodesByIndex = [];

    /**
     * Creates a new pending subscribe operation.
     */
    public function __construct(
        public readonly AcknowledgementHandle $handle,
        public readonly int $firstPacketId,
    )
    {
    }
}
