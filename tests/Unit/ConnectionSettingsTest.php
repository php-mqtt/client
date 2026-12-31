<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\ConnectionSettings;
use PHPUnit\Framework\TestCase;

/**
 * Tests that TLS configuration no longer lives on ConnectionSettings.
 *
 * @package Tests\Unit
 */
class ConnectionSettingsTest extends TestCase
{
    /**
     * @dataProvider removedTlsMethodProvider
     */
    public function testTlsConfigurationMethodsWereRemoved(string $method): void
    {
        $this->assertFalse(method_exists(ConnectionSettings::class, $method));
    }

    /**
     * @return array<string, array{string}>
     */
    public function removedTlsMethodProvider(): array
    {
        return [
            'setUseTls' => ['setUseTls'],
            'shouldUseTls' => ['shouldUseTls'],
            'setTlsVerifyPeer' => ['setTlsVerifyPeer'],
            'shouldTlsVerifyPeer' => ['shouldTlsVerifyPeer'],
            'setTlsVerifyPeerName' => ['setTlsVerifyPeerName'],
            'shouldTlsVerifyPeerName' => ['shouldTlsVerifyPeerName'],
            'setTlsSelfSignedAllowed' => ['setTlsSelfSignedAllowed'],
            'isTlsSelfSignedAllowed' => ['isTlsSelfSignedAllowed'],
            'setTlsCertificateAuthorityFile' => ['setTlsCertificateAuthorityFile'],
            'getTlsCertificateAuthorityFile' => ['getTlsCertificateAuthorityFile'],
            'setTlsCertificateAuthorityPath' => ['setTlsCertificateAuthorityPath'],
            'getTlsCertificateAuthorityPath' => ['getTlsCertificateAuthorityPath'],
            'setTlsClientCertificateFile' => ['setTlsClientCertificateFile'],
            'getTlsClientCertificateFile' => ['getTlsClientCertificateFile'],
            'setTlsClientCertificateKeyFile' => ['setTlsClientCertificateKeyFile'],
            'getTlsClientCertificateKeyFile' => ['getTlsClientCertificateKeyFile'],
            'setTlsClientCertificateKeyPassphrase' => ['setTlsClientCertificateKeyPassphrase'],
            'getTlsClientCertificateKeyPassphrase' => ['getTlsClientCertificateKeyPassphrase'],
            'setTlsAlpn' => ['setTlsAlpn'],
            'getTlsAlpn' => ['getTlsAlpn'],
            'setTlsCryptoMethod' => ['setTlsCryptoMethod'],
            'getTlsCryptoMethod' => ['getTlsCryptoMethod'],
        ];
    }
}
