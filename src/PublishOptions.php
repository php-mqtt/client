<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

use PhpMqtt\Client\Concerns\ValidatesMqtt5Options;

/**
 * Immutable MQTT 5 options for a published message.
 *
 * All properties are optional. A null value means that the corresponding MQTT 5
 * property is not included in the PUBLISH packet.
 *
 * @package PhpMqtt\Client
 */
final class PublishOptions
{
    use ValidatesMqtt5Options;

    /**
     * Creates new publish options.
     *
     * @param UserProperty[] $userProperties
     */
    public function __construct(
        public readonly ?PayloadFormatIndicator $payloadFormatIndicator = null,
        public readonly ?int $messageExpiryInterval = null,
        public readonly ?string $contentType = null,
        public readonly ?string $responseTopic = null,
        public readonly ?string $correlationData = null,
        public readonly array $userProperties = [],
        public readonly ?int $topicAlias = null,
    )
    {
        if ($this->messageExpiryInterval !== null) {
            self::validateRange(field: 'message expiry interval', value: $this->messageExpiryInterval, minimum: 0, maximum: 4_294_967_295);
        }

        if ($this->contentType !== null) {
            self::validateMqttString(field: 'content type', value: $this->contentType);
        }

        if ($this->responseTopic !== null) {
            self::validateTopicName(field: 'response topic', topic: $this->responseTopic);
        }

        self::validateUserProperties($this->userProperties);

        if ($this->topicAlias !== null) {
            self::validateRange(field: 'topic alias', value: $this->topicAlias, minimum: 1, maximum: 65535);
        }
    }

    /**
     * Returns publish options with all optional properties absent.
     */
    public static function none(): self
    {
        return new self();
    }
}
