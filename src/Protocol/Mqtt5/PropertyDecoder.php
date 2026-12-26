<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\UserProperty;

/**
 * Decodes one MQTT 5 property section while enforcing packet-specific rules.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class PropertyDecoder
{
    /**
     * Reads a complete property section from the given reader.
     *
     * The section starts with its Variable Byte Integer property length, which is
     * consumed from the reader, followed by the properties themselves.
     */
    public static function readSection(WireReader $reader, PropertyContext $context, string $packetName): PropertyBag
    {
        $length = $reader->readVariableByteInteger($packetName . ' property length');

        $sectionReader = new WireReader($reader->readBytes($length, $packetName . ' properties'));
        $bag           = new PropertyBag();
        $counts        = [];

        while (!$sectionReader->isConsumed()) {
            $identifierValue = $sectionReader->readVariableByteInteger($packetName . ' property identifier');
            $identifier      = PropertyIdentifier::tryFrom($identifierValue);

            if ($identifier === null) {
                throw new InvalidMessageException(sprintf(
                    'The %s packet contains the unknown property identifier 0x%02X.',
                    $packetName,
                    $identifierValue
                ));
            }

            if (!$identifier->isAllowedIn($context)) {
                throw new ProtocolViolationException(sprintf(
                    'The %s property is not valid in a %s packet',
                    $identifier->label(),
                    $context->value
                ));
            }

            $count = $counts[$identifier->value] ?? 0;

            if ($count > 0 && !$identifier->allowsMultipleIn($context)) {
                throw new ProtocolViolationException(sprintf(
                    'The %s property must not appear more than once in a %s packet',
                    $identifier->label(),
                    $context->value
                ));
            }

            $value = self::readValue($sectionReader, $identifier, $packetName);
            PropertyValueValidator::validate($identifier, $value);

            $bag->add($identifier, $value);
            $counts[$identifier->value] = $count + 1;
        }

        return $bag;
    }

    /**
     * Reads one property value according to its wire type.
     */
    private static function readValue(
        WireReader $reader,
        PropertyIdentifier $identifier,
        string $packetName,
    ): int|string|UserProperty
    {
        return match ($identifier->valueType()) {
            PropertyValueType::BYTE              => $reader->readByte($identifier->label()),
            PropertyValueType::TWO_BYTE_INTEGER  => $reader->readTwoByteInteger($identifier->label()),
            PropertyValueType::FOUR_BYTE_INTEGER => $reader->readFourByteInteger($identifier->label()),
            PropertyValueType::VARIABLE_BYTE     => $reader->readVariableByteInteger($identifier->label()),
            PropertyValueType::UTF8_STRING       => $reader->readUtf8String($identifier->label()),
            PropertyValueType::BINARY_DATA       => $reader->readBinaryData($identifier->label()),
            PropertyValueType::UTF8_STRING_PAIR  => new UserProperty(
                name: $reader->readUtf8String($packetName . ' user property name'),
                value: $reader->readUtf8String($packetName . ' user property value')
            ),
        };
    }
}
