<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Exceptions;

/**
 * Exception to be thrown when an MQTT 5 operation requests a feature or limit
 * which is not supported by the negotiated broker capabilities.
 *
 * @package PhpMqtt\Client\Exceptions
 */
class UnsupportedFeatureException extends MqttClientException
{
}
