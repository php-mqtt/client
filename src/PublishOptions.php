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
    }

    /**
     * Returns publish options with all optional properties absent.
     */
    public static function none(): self
    {
        return new self();
    }
}
