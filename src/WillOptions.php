<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

use PhpMqtt\Client\Concerns\ValidatesMqtt5Options;

/**
 * Immutable options describing the MQTT 5 will message of a client.
 *
 * Will properties are kept separate from regular connection properties, as MQTT 5
 * encodes them in the Will Properties section of the CONNECT packet.
 *
 * @package PhpMqtt\Client
 */
final class WillOptions
{
    use ValidatesMqtt5Options;

    /**
     * Creates new will options.
     *
     * @param UserProperty[] $userProperties
     */
    public function __construct(
        public readonly string $topic,
        public readonly string $payload,
        public readonly int $qualityOfService = QualityOfService::AT_MOST_ONCE,
        public readonly bool $retain = false,
        public readonly int $willDelayInterval = 0,
        public readonly ?PayloadFormatIndicator $payloadFormatIndicator = null,
        public readonly ?int $messageExpiryInterval = null,
        public readonly ?string $contentType = null,
        public readonly ?string $responseTopic = null,
        public readonly ?string $correlationData = null,
        public readonly array $userProperties = [],
    )
    {
        self::validateTopicName(field: 'will topic', topic: $this->topic);
        self::validateRange(
            field: 'will quality of service',
            value: $this->qualityOfService,
            minimum: QualityOfService::AT_MOST_ONCE,
            maximum: QualityOfService::EXACTLY_ONCE
        );
        self::validateRange(field: 'will delay interval', value: $this->willDelayInterval, minimum: 0, maximum: 4_294_967_295);

        if ($this->messageExpiryInterval !== null) {
            self::validateRange(field: 'will message expiry interval', value: $this->messageExpiryInterval, minimum: 0, maximum: 4_294_967_295);
        }

        if ($this->contentType !== null) {
            self::validateMqttString(field: 'will content type', value: $this->contentType);
        }

        if ($this->responseTopic !== null) {
            self::validateTopicName(field: 'will response topic', topic: $this->responseTopic);
        }

        self::validateUserProperties($this->userProperties);
    }

    /**
     * Returns the will delay interval which is effective for the given session expiry interval.
     *
     * MQTT 5.0 ignores the Will Delay Interval when the Session Expiry Interval is zero and
     * publishes a delayed will at the latest when the session expires. The broker enforces
     * this; the helper makes the interaction explicit for callers.
     */
    public function getEffectiveWillDelayInterval(int $sessionExpiryInterval): int
    {
        self::validateRange(field: 'session expiry interval', value: $sessionExpiryInterval, minimum: 0, maximum: 4_294_967_295);

        if ($sessionExpiryInterval === 0) {
            return 0;
        }

        return min($this->willDelayInterval, $sessionExpiryInterval);
    }
}
