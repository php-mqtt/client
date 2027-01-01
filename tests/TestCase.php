<?php

declare(strict_types=1);

namespace Tests;

/**
 * A base class for all tests.
 *
 * @package Tests
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    protected string $mqttBrokerHost;
    protected int $mqttBrokerPort;
    protected int $mqttBrokerPortWithAuthentication;
    protected int $mqttBrokerTlsPort;
    protected int $mqttBrokerTlsWithClientCertificatePort;
    protected int $mqttBrokerWebSocketPort;
    protected int $mqttBrokerWebSocketTlsPort;

    protected string $mqttProxyHost = '';
    protected int $mqttProxyPort = 0;

    protected ?string $mqttBrokerUsername = null;
    protected ?string $mqttBrokerPassword = null;

    protected ?string $mqttProxyUsername = null;
    protected ?string $mqttProxyPassword = null;

    protected bool $skipTlsTests;
    protected string $tlsCertificateDirectory;

    /**
     * {@inheritdoc}
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->mqttBrokerHost                         = getenv('MQTT_BROKER_HOST');
        $this->mqttBrokerPort                         = intval(getenv('MQTT_BROKER_PORT'));
        $this->mqttBrokerPortWithAuthentication       = intval(getenv('MQTT_BROKER_PORT_WITH_AUTHENTICATION'));
        $this->mqttBrokerTlsPort                      = intval(getenv('MQTT_BROKER_TLS_PORT'));
        $this->mqttBrokerTlsWithClientCertificatePort = intval(getenv('MQTT_BROKER_TLS_WITH_CLIENT_CERT_PORT'));
        $this->mqttBrokerWebSocketPort                = intval(getenv('MQTT_BROKER_WEBSOCKET_PORT'));
        $this->mqttBrokerWebSocketTlsPort             = intval(getenv('MQTT_BROKER_WEBSOCKET_TLS_PORT'));

        $this->mqttBrokerUsername                     = getenv('MQTT_BROKER_USERNAME') ?: null;
        $this->mqttBrokerPassword                     = getenv('MQTT_BROKER_PASSWORD') ?: null;

        $this->mqttProxyHost     = getenv('MQTT_BROKER_PROXY_HOST') ?: '';
        $this->mqttProxyPort     = intval(getenv('MQTT_BROKER_PROXY_PORT'));
        $this->mqttProxyUsername = getenv('MQTT_BROKER_PROXY_USERNAME') ?: null;
        $this->mqttProxyPassword = getenv('MQTT_BROKER_PROXY_PASSWORD') ?: null;

        $this->tlsCertificateDirectory = rtrim(getenv('TLS_CERT_DIR') ?: '.ci/tls', '/');
        $this->skipTlsTests            = getenv('SKIP_TLS_TESTS') === 'true';

        foreach (['ca.crt', 'client.crt', 'client.key', 'client2.crt', 'client2.key'] as $certificateFile) {
            if (!is_file($this->tlsCertificateDirectory . '/' . $certificateFile)) {
                $this->skipTlsTests = true;
                break;
            }
        }
    }

    /**
     * Generates a unique client identifier so broker-backed tests stay isolated.
     *
     * The identifier is kept within the 23 character MQTT 3.1 client identifier limit.
     */
    protected function uniqueClientId(string $prefix = 'test-client'): string
    {
        return substr($prefix, 0, 15) . bin2hex(random_bytes(4));
    }

    /**
     * Generates a unique topic name so retained messages and subscriptions stay isolated.
     */
    protected function uniqueTopic(string $suffix = 'topic'): string
    {
        return 'test/' . bin2hex(random_bytes(8)) . '/' . $suffix;
    }
}
