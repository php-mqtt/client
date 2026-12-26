<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

/**
 * The wire data type of an MQTT 5 property value.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
enum PropertyValueType: string
{
    case BYTE              = 'byte';
    case TWO_BYTE_INTEGER  = 'two_byte_integer';
    case FOUR_BYTE_INTEGER = 'four_byte_integer';
    case VARIABLE_BYTE     = 'variable_byte_integer';
    case UTF8_STRING       = 'utf8_string';
    case BINARY_DATA       = 'binary_data';
    case UTF8_STRING_PAIR  = 'utf8_string_pair';
}
