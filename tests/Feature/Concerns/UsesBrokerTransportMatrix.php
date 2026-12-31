<?php

declare(strict_types=1);

namespace Tests\Feature\Concerns;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\ProxySettings;
use PhpMqtt\Client\TlsSettings;

/**
 * Shared broker, endpoint and proxy helpers for the v4 transport matrix tests.
 *
 * Expects to be used by a {@see \Tests\TestCase} subclass that provides the broker and proxy
 * environment properties.
 *
 * @package Tests\Feature\Concerns
 */
trait UsesBrokerTransportMatrix
{
    private function endpointFor(string $scheme): Endpoint
    {
        $certificateAuthorityFile = $this->tlsCertificateDirectory . '/ca.crt';

        return match ($scheme) {
            'tcp' => Endpoint::createTcp($this->mqttBrokerHost, $this->mqttBrokerPort),
            'tls' => Endpoint::createTls(
                $this->mqttBrokerHost,
                $this->mqttBrokerTlsPort,
                new TlsSettings(certificateAuthorityFile: $certificateAuthorityFile),
            ),
            'ws' => Endpoint::createWebSocket($this->mqttBrokerHost, $this->mqttBrokerWebSocketPort, '/mqtt'),
            'wss' => Endpoint::createSecureWebSocket(
                $this->mqttBrokerHost,
                $this->mqttBrokerWebSocketTlsPort,
                new TlsSettings(certificateAuthorityFile: $certificateAuthorityFile),
                '/mqtt',
            ),
            default => throw new \InvalidArgumentException('Unsupported scheme ' . $scheme),
        };
    }

    private function proxySettings(): ProxySettings
    {
        return new ProxySettings(
            host: $this->mqttProxyHost,
            port: $this->mqttProxyPort,
            username: $this->mqttProxyUsername,
            password: $this->mqttProxyPassword,
        );
    }

    private function requireScheme(string $scheme): void
    {
        if (($scheme === 'tls' || $scheme === 'wss') && $this->skipTlsTests) {
            $this->markTestSkipped('TLS tests are disabled.');
        }

        $port = match ($scheme) {
            'tcp' => $this->mqttBrokerPort,
            'tls' => $this->mqttBrokerTlsPort,
            'ws' => $this->mqttBrokerWebSocketPort,
            'wss' => $this->mqttBrokerWebSocketTlsPort,
            default => 0,
        };

        if ($port <= 0) {
            $this->markTestSkipped(sprintf('The broker port for the %s endpoint is not configured.', $scheme));
        }
    }

    private function requireProxy(): void
    {
        if ($this->mqttProxyHost === '' || $this->mqttProxyPort <= 0) {
            $this->markTestSkipped('Proxy tests are disabled.');
        }
    }

    private function requireIpv6Broker(int $port): void
    {
        $socket = @stream_socket_client('tcp://[::1]:' . $port, $errorCode, $errorMessage, 1);

        if ($socket === false) {
            if (getenv('MQTT_BROKER_REQUIRE_IPV6') === '1') {
                $this->fail('The test broker is not reachable through IPv6 loopback [::1] although MQTT_BROKER_REQUIRE_IPV6 is enabled.');
            }

            $this->markTestSkipped('The test broker is not reachable through IPv6 loopback [::1].');
        }

        fclose($socket);
    }
}
