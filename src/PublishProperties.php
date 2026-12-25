<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

use PhpMqtt\Client\Concerns\ValidatesMqtt5Options;

/**
 * Immutable typed MQTT 5 properties of a received PUBLISH packet.
 *
 * @package PhpMqtt\Client
 */
final class PublishProperties
{
    use ValidatesMqtt5Options;

    /**
     * Creates new publish properties.
     *
     * @param UserProperty[] $userProperties
     * @param int[] $subscriptionIdentifiers
     */
    public function __construct(
        public readonly ?PayloadFormatIndicator $payloadFormatIndicator = null,
        public readonly ?int $messageExpiryInterval = null,
        public readonly ?string $contentType = null,
        public readonly ?string $responseTopic = null,
        public readonly ?string $correlationData = null,
        public readonly array $userProperties = [],
        public readonly ?int $topicAlias = null,
        public readonly array $subscriptionIdentifiers = [],
    )
    {
        if ($this->messageExpiryInterval !== null) {
            self::validateRange('message expiry interval', $this->messageExpiryInterval, 0, 4_294_967_295);
        }

        if ($this->contentType !== null) {
            self::validateMqttString('content type', $this->contentType);
        }

        if ($this->responseTopic !== null) {
            self::validateTopicName('response topic', $this->responseTopic);
        }

        self::validateUserProperties($this->userProperties);

        if ($this->topicAlias !== null) {
            self::validateRange('topic alias', $this->topicAlias, 1, 65535);
        }

        foreach ($this->subscriptionIdentifiers as $index => $subscriptionIdentifier) {
            if (!is_int($subscriptionIdentifier)) {
                throw new \InvalidArgumentException(sprintf(
                    'The subscription identifier at index [%s] must be an integer.',
                    (string) $index
                ));
            }

            self::validateSubscriptionIdentifier($subscriptionIdentifier);
        }
    }

    /**
     * Returns publish properties with all optional properties absent.
     */
    public static function none(): self
    {
        return new self();
    }
}
