<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\RetainHandling;

/**
 * Typed subscription request entry of an MQTT 5 SUBSCRIBE packet.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class SubscriptionTopic
{
    /**
     * Creates a new subscription entry.
     */
    public function __construct(
        public readonly string $topicFilter,
        public readonly int $qualityOfService = QualityOfService::AT_MOST_ONCE,
        public readonly bool $noLocal = false,
        public readonly bool $retainAsPublished = false,
        public readonly RetainHandling $retainHandling = RetainHandling::SEND_ALWAYS,
    )
    {
    }
}
