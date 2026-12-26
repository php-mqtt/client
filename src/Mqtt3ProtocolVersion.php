<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

/**
 * The MQTT 3 protocol versions supported by the MQTT 3 client.
 *
 * Version enums are kept per protocol family so that MQTT 5 can define its own
 * enum without sharing unsupported values between protocol implementations.
 *
 * @package PhpMqtt\Client
 */
enum Mqtt3ProtocolVersion: string
{
    case MQTT_3_1   = '3.1';
    case MQTT_3_1_1 = '3.1.1';
}
