<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Concerns;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Exceptions\ConfigurationInvalidException;
use PhpMqtt\Client\QualityOfService;

/**
 * Provides methods to validate the configuration of the {@see Mqtt3Client} and
 * {@see Mqtt5Client} clients as well as the {@see ConnectionSettings} being
 * used to connect to a broker.
 *
 * @package PhpMqtt\Client\Concerns
 */
trait ValidatesConfiguration
{
    /**
     * Ensures the given connection settings are valid. If they are not valid,
     * which means they are misconfigured, an exception containing information about
     * the configuration error is thrown.
     *
     * @throws ConfigurationInvalidException
     */
    protected function ensureConnectionSettingsAreValid(ConnectionSettings $settings): void
    {
        if ($settings->getConnectTimeout() < 1) {
            throw new ConfigurationInvalidException('The connect timeout cannot be less than 1 second.');
        }

        if ($settings->getSocketTimeout() < 1) {
            throw new ConfigurationInvalidException('The socket timeout cannot be less than 1 second.');
        }

        if ($settings->getResendTimeout() < 1) {
            throw new ConfigurationInvalidException('The resend timeout cannot be less than 1 second.');
        }

        if ($settings->getKeepAliveInterval() < 1 || $settings->getKeepAliveInterval() > 65535) {
            throw new ConfigurationInvalidException('The keep alive interval must be a value in the range of 1 to 65535 seconds.');
        }

        if ($settings->getMaxReconnectAttempts() < 1) {
            throw new ConfigurationInvalidException('The maximum reconnect attempts cannot be fewer than 1.');
        }

        if ($settings->getDelayBetweenReconnectAttempts() < 0) {
            throw new ConfigurationInvalidException('The delay between reconnect attempts cannot be lower than 0.');
        }

        if ($settings->getUsername() !== null && trim($settings->getUsername()) === '') {
            throw new ConfigurationInvalidException('The username may not consist of white space only.');
        }

        if ($settings->getLastWillTopic() !== null && trim($settings->getLastWillTopic()) === '') {
            throw new ConfigurationInvalidException('The last will topic may not consist of white space only.');
        }

        if ($settings->getLastWillQualityOfService() < QualityOfService::AT_MOST_ONCE
            || $settings->getLastWillQualityOfService() > QualityOfService::EXACTLY_ONCE) {
            throw new ConfigurationInvalidException('The QoS for the last will must be a value in the range of 0 to 2.');
        }
    }

    /**
     * Ensures the given endpoint and its TLS settings are valid for establishing a connection.
     *
     * @throws ConfigurationInvalidException
     */
    protected function ensureEndpointIsValid(Endpoint $endpoint): void
    {
        $endpoint->getTlsSettings()?->validateForConnection();
    }
}
