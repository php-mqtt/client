<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\UserProperty;

/**
 * Encodes one MQTT 5 property section while enforcing packet-specific rules.
 *
 * The encoder rejects properties that are not allowed in its context and
 * properties that appear more often than permitted.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class PropertyEncoder
{
    /**
     * The encoded property bytes without the leading property length.
     */
    private string $encoded = '';

    /**
     * The number of occurrences of each property identifier.
     *
     * @var array<int, int>
     */
    private array $counts = [];

    /**
     * Creates a new property encoder for the given packet context.
     */
    public function __construct(
        private readonly PropertyContext $context,
    )
    {
    }

    /**
     * Adds one property to the section.
     */
    public function add(PropertyIdentifier $identifier, int|string|UserProperty $value): void
    {
        if (!$identifier->isAllowedIn($this->context)) {
            throw new ProtocolViolationException(sprintf(
                'The %s property is not valid in a %s packet',
                $identifier->label(),
                $this->context->value
            ));
        }

        $count = $this->counts[$identifier->value] ?? 0;

        if ($count > 0 && !$identifier->allowsMultipleIn($this->context)) {
            throw new ProtocolViolationException(sprintf(
                'The %s property must not appear more than once in a %s packet',
                $identifier->label(),
                $this->context->value
            ));
        }

        PropertyValueValidator::validate($identifier, $value);

        $this->encoded .= Wire::encodeVariableByteInteger($identifier->value);

        $this->encoded .= match ($identifier->valueType()) {
            PropertyValueType::BYTE              => chr($value),
            PropertyValueType::TWO_BYTE_INTEGER  => Wire::encodeTwoByteInteger($value),
            PropertyValueType::FOUR_BYTE_INTEGER => Wire::encodeFourByteInteger($value),
            PropertyValueType::VARIABLE_BYTE     => Wire::encodeVariableByteInteger($value),
            PropertyValueType::UTF8_STRING       => Wire::encodeUtf8String($value, $identifier->label()),
            PropertyValueType::BINARY_DATA       => Wire::encodeBinaryData($value, $identifier->label()),
            PropertyValueType::UTF8_STRING_PAIR  => Wire::encodeUtf8String(value: $value->name, field: 'user property name')
                . Wire::encodeUtf8String(value: $value->value, field: 'user property value'),
        };

        $this->counts[$identifier->value] = $count + 1;
    }

    /**
     * Returns the complete property section including its leading property length.
     */
    public function finish(): string
    {
        return Wire::encodeVariableByteInteger(strlen($this->encoded)) . $this->encoded;
    }
}
