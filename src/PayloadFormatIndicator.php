<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

/**
 * The MQTT 5 payload format indicator values.
 *
 * @package PhpMqtt\Client
 */
enum PayloadFormatIndicator: int
{
    case UNSPECIFIED = 0;
    case UTF8        = 1;
}
