<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace Tests\Feature;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\TlsSettings;
use Tests\TestCase;

/**
 * Tests that the client is able to connect to a broker using TLS.
 *
 * @package Tests\Feature
 */
class ConnectWithTlsSettingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if ($this->skipTlsTests) {
            $this->markTestSkipped('TLS tests are disabled.');
        }
    }

    public function test_connecting_with_tls_but_without_further_configuration_throws_for_self_signed_certificate(): void
    {
        $client = new Mqtt3Client(
            Endpoint::createTls($this->mqttBrokerHost, $this->mqttBrokerTlsPort),
            $this->uniqueClientId('test-tls-settings')
        );

        $this->expectException(ConnectingToBrokerFailedException::class);
        $this->expectExceptionCode(ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_TLS_ERROR);

        $client->connect(new ConnectionSettings(), true);
    }

    public function test_connecting_with_tls_with_ignored_self_signed_certificate_works_as_intended(): void
    {
        $client = new Mqtt3Client(
            Endpoint::createTls(
                $this->mqttBrokerHost,
                $this->mqttBrokerTlsPort,
                new TlsSettings(
                    verifyPeer: false,
                    verifyPeerName: false,
                    allowSelfSigned: true,
                ),
            ),
            $this->uniqueClientId('test-tls-settings')
        );

        $client->connect(new ConnectionSettings(), true);

        $this->assertTrue($client->isConnected());

        $client->disconnect();
    }

    public function test_connecting_with_tls_with_validated_self_signed_certificate_using_cafile__works_as_intended(): void
    {
        $client = new Mqtt3Client(
            Endpoint::createTls(
                $this->mqttBrokerHost,
                $this->mqttBrokerTlsPort,
                new TlsSettings(
                    certificateAuthorityFile: $this->tlsCertificateDirectory . '/ca.crt',
                ),
            ),
            $this->uniqueClientId('test-tls-settings')
        );

        $client->connect(new ConnectionSettings(), true);

        $this->assertTrue($client->isConnected());

        $client->disconnect();
    }

    public function test_connecting_with_tls_with_validated_self_signed_certificate_using_capath_works_as_intended(): void
    {
        $client = new Mqtt3Client(
            Endpoint::createTls(
                $this->mqttBrokerHost,
                $this->mqttBrokerTlsPort,
                new TlsSettings(
                    certificateAuthorityPath: $this->tlsCertificateDirectory,
                ),
            ),
            $this->uniqueClientId('test-tls-settings')
        );

        $client->connect(new ConnectionSettings(), true);

        $this->assertTrue($client->isConnected());

        $client->disconnect();
    }

    public function test_connecting_with_tls_and_client_certificate_with_validated_self_signed_certificate_works_as_intended(): void
    {
        $client = new Mqtt3Client(
            Endpoint::createTls(
                $this->mqttBrokerHost,
                $this->mqttBrokerTlsWithClientCertificatePort,
                new TlsSettings(
                    certificateAuthorityFile: $this->tlsCertificateDirectory . '/ca.crt',
                    clientCertificateFile: $this->tlsCertificateDirectory . '/client.crt',
                    clientCertificateKeyFile: $this->tlsCertificateDirectory . '/client.key',
                ),
            ),
            $this->uniqueClientId('test-tls-settings')
        );

        $client->connect(new ConnectionSettings(), true);

        $this->assertTrue($client->isConnected());

        $client->disconnect();
    }

    public function test_connecting_with_tls_and_passphrase_protected_client_certificate_with_validated_self_signed_certificate_works_as_intended(): void
    {
        $client = new Mqtt3Client(
            Endpoint::createTls(
                $this->mqttBrokerHost,
                $this->mqttBrokerTlsWithClientCertificatePort,
                new TlsSettings(
                    certificateAuthorityFile: $this->tlsCertificateDirectory . '/ca.crt',
                    clientCertificateFile: $this->tlsCertificateDirectory . '/client2.crt',
                    clientCertificateKeyFile: $this->tlsCertificateDirectory . '/client2.key',
                    clientCertificateKeyPassphrase: 's3cr3t',
                ),
            ),
            $this->uniqueClientId('test-tls-settings')
        );

        $client->connect(new ConnectionSettings(), true);

        $this->assertTrue($client->isConnected());

        $client->disconnect();
    }
}
