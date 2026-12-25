<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

/**
 * The MQTT 5 protocol versions supported by the MQTT 5 client.
 *
 * Version enums are kept per protocol family so that MQTT 3 and MQTT 5 define
 * their own enums without sharing unsupported values between implementations.
 *
 * @package PhpMqtt\Client
 */
enum Mqtt5ProtocolVersion: string
{
    case MQTT_5_0 = '5.0';

    /**
     * Returns the MQTT protocol level byte sent in the CONNECT packet.
     */
    public function protocolLevel(): int
    {
        return 5;
    }
}
