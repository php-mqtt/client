<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\PayloadFormatIndicator;
use PhpMqtt\Client\PublishProperties;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\UserProperty;

/**
 * Encodes the variable header and payload of an MQTT 5 PUBLISH packet.
 *
 * The encoder validates all PUBLISH fields before writing any bytes and is shared
 * by the packet codec so that encoding stays a pure function over the typed packet.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class PublishBodyCodec
{
    private const FIELD_PUBLISH_TOPIC = 'PUBLISH topic name';

    /**
     * Encodes the variable header and payload of a PUBLISH packet.
     *
     * @throws ProtocolViolationException If the packet violates MQTT 5 PUBLISH rules.
     * @throws InvalidMessageException If the payload or topic is not valid MQTT UTF-8.
     */
    public static function encode(PublishPacket $packet): string
    {
        self::assertEncodable($packet);

        $encodedProperties = self::encodeProperties($packet->properties);
        $topicLength       = strlen($packet->topic);

        if ($topicLength > 65_535) {
            throw new InvalidMessageException(sprintf(
                'The %s exceeds the maximum length of 65535 bytes.',
                self::FIELD_PUBLISH_TOPIC
            ));
        }

        // The topic was already validated as MQTT UTF-8 above, so avoid validating it twice.
        $body = pack('n', $topicLength) . $packet->topic;

        if ($packet->qualityOfService > QualityOfService::AT_MOST_ONCE) {
            $body .= Wire::encodeTwoByteInteger(value: $packet->packetId);
        }

        return $body . $encodedProperties . $packet->payload;
    }

    /**
     * Validates a PUBLISH packet before it is encoded.
     */
    private static function assertEncodable(PublishPacket $packet): void
    {
        self::assertRange(
            value: $packet->qualityOfService,
            minimum: QualityOfService::AT_MOST_ONCE,
            maximum: QualityOfService::EXACTLY_ONCE,
            field: 'PUBLISH quality of service'
        );

        if ($packet->qualityOfService === QualityOfService::AT_MOST_ONCE && $packet->duplicate) {
            throw new ProtocolViolationException('The DUP flag must be zero for a QoS 0 PUBLISH');
        }

        Wire::validateTopicName(topicName: $packet->topic, field: self::FIELD_PUBLISH_TOPIC, allowEmpty: true);

        if ($packet->topic === '' && $packet->properties->topicAlias === null) {
            throw new ProtocolViolationException('An empty PUBLISH topic name requires a topic alias');
        }

        if ($packet->qualityOfService === QualityOfService::AT_MOST_ONCE) {
            if ($packet->packetId !== null) {
                throw new ProtocolViolationException('A QoS 0 PUBLISH must not contain a packet identifier');
            }
        } else {
            if ($packet->packetId === null) {
                throw new ProtocolViolationException('A QoS 1 or QoS 2 PUBLISH requires a packet identifier');
            }

            self::assertRange(value: $packet->packetId, minimum: 1, maximum: 65_535, field: 'PUBLISH packet identifier');
        }

        if ($packet->properties->payloadFormatIndicator === PayloadFormatIndicator::UTF8) {
            Wire::validateUtf8Payload(value: $packet->payload, field: 'PUBLISH payload');
        }
    }

    /**
     * Encodes the property section of a PUBLISH packet.
     */
    private static function encodeProperties(PublishProperties $properties): string
    {
        $hasProperties = $properties->payloadFormatIndicator !== null
            || $properties->messageExpiryInterval !== null
            || $properties->topicAlias !== null
            || $properties->responseTopic !== null
            || $properties->correlationData !== null
            || $properties->userProperties !== []
            || $properties->subscriptionIdentifiers !== []
            || $properties->contentType !== null;

        if (!$hasProperties) {
            return "\x00";
        }

        $encoder = new PropertyEncoder(context: PropertyContext::PUBLISH);

        if ($properties->payloadFormatIndicator !== null) {
            $encoder->add(
                identifier: PropertyIdentifier::PAYLOAD_FORMAT_INDICATOR,
                value: $properties->payloadFormatIndicator->value
            );
        }

        if ($properties->messageExpiryInterval !== null) {
            $encoder->add(identifier: PropertyIdentifier::MESSAGE_EXPIRY_INTERVAL, value: $properties->messageExpiryInterval);
        }

        if ($properties->topicAlias !== null) {
            $encoder->add(identifier: PropertyIdentifier::TOPIC_ALIAS, value: $properties->topicAlias);
        }

        if ($properties->responseTopic !== null) {
            $encoder->add(identifier: PropertyIdentifier::RESPONSE_TOPIC, value: $properties->responseTopic);
        }

        if ($properties->correlationData !== null) {
            $encoder->add(identifier: PropertyIdentifier::CORRELATION_DATA, value: $properties->correlationData);
        }

        foreach ($properties->userProperties as $userProperty) {
            if (!$userProperty instanceof UserProperty) {
                throw new ProtocolViolationException('A user property must be a UserProperty instance');
            }

            $encoder->add(identifier: PropertyIdentifier::USER_PROPERTY, value: $userProperty);
        }

        foreach ($properties->subscriptionIdentifiers as $subscriptionIdentifier) {
            if (!is_int($subscriptionIdentifier)) {
                throw new ProtocolViolationException('A PUBLISH subscription identifier must be an integer');
            }

            $encoder->add(identifier: PropertyIdentifier::SUBSCRIPTION_IDENTIFIER, value: $subscriptionIdentifier);
        }

        if ($properties->contentType !== null) {
            $encoder->add(identifier: PropertyIdentifier::CONTENT_TYPE, value: $properties->contentType);
        }

        return $encoder->finish();
    }

    /**
     * Asserts that a value lies within the given inclusive range.
     *
     * @throws ProtocolViolationException If the value is out of range.
     */
    private static function assertRange(int $value, int $minimum, int $maximum, string $field): void
    {
        if ($value < $minimum || $value > $maximum) {
            throw new ProtocolViolationException(sprintf(
                'The %s must be in the range of %d to %d, got %d',
                $field,
                $minimum,
                $maximum,
                $value
            ));
        }
    }
}
