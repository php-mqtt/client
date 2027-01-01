<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

use PhpMqtt\Client\Concerns\ValidatesMqtt5Options;

/**
 * Opt-in policy for automatic outbound MQTT 5 topic-alias compression.
 *
 * When a policy is configured through {@see Mqtt5ConnectionOptions}, the client
 * assigns topic aliases to outbound publish topics on the current connection and
 * sends alias-only PUBLISH packets for topics with an established mapping. The
 * policy never enables itself; without one the client keeps the default behavior
 * of sending the full topic name on every PUBLISH packet.
 *
 * The effective alias capacity is the smaller of {@see $maximumAliases} and the
 * broker's negotiated CONNACK Topic Alias Maximum. Aliases are reused in least
 * recently used order once the capacity is exhausted. Existing manual alias
 * mappings created through {@see PublishOptions::$topicAlias} are never evicted
 * by the automatic policy; when no automatic alias can be assigned, the publish
 * falls back to a full-topic PUBLISH packet without a topic alias.
 *
 * @package PhpMqtt\Client
 */
final class OutboundTopicAliasPolicy
{
    use ValidatesMqtt5Options;

    /**
     * Creates a new automatic outbound topic-alias policy.
     *
     * @param int $maximumAliases Maximum number of aliases the policy may assign on one connection (1 to 65535).
     */
    public function __construct(
        public readonly int $maximumAliases = 65535,
    )
    {
        self::validateRange(field: 'maximum topic aliases', value: $this->maximumAliases, minimum: 1, maximum: 65535);
    }
}
