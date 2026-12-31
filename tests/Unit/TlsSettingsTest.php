<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use PhpMqtt\Client\Exceptions\ConfigurationInvalidException;
use PhpMqtt\Client\TlsSettings;
use PHPUnit\Framework\TestCase;

/**
 * Tests the TlsSettings value object validation and defaults.
 *
 * @package Tests\Unit
 */
class TlsSettingsTest extends TestCase
{
    public function testDefaultsPreservePreviousTlsBehavior(): void
    {
        $settings = new TlsSettings();

        $this->assertTrue($settings->verifyPeer);
        $this->assertTrue($settings->verifyPeerName);
        $this->assertFalse($settings->allowSelfSigned);
        $this->assertNull($settings->certificateAuthorityFile);
        $this->assertNull($settings->certificateAuthorityPath);
        $this->assertNull($settings->clientCertificateFile);
        $this->assertNull($settings->clientCertificateKeyFile);
        $this->assertNull($settings->clientCertificateKeyPassphrase);
        $this->assertNull($settings->alpn);
        $this->assertNull($settings->peerName);
        $this->assertSame(
            STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            $settings->cryptoMethod
        );
        $this->assertSame(TlsSettings::DEFAULT_CRYPTO_METHOD, $settings->cryptoMethod);
    }

    public function testCryptoMethodCanBeConfigured(): void
    {
        $settings = new TlsSettings(cryptoMethod: STREAM_CRYPTO_METHOD_ANY_CLIENT);

        $this->assertSame(STREAM_CRYPTO_METHOD_ANY_CLIENT, $settings->cryptoMethod);
    }

    public function testShouldVerifyPeerDefaultsToTrue(): void
    {
        $this->assertTrue((new TlsSettings())->shouldVerifyPeer());
    }

    public function testShouldVerifyPeerIsFalseOnlyWhenDisabledWithoutCertificateAuthority(): void
    {
        $this->assertFalse((new TlsSettings(verifyPeer: false))->shouldVerifyPeer());
        $this->assertTrue((new TlsSettings(verifyPeer: false, certificateAuthorityFile: __FILE__))->shouldVerifyPeer());
        $this->assertTrue((new TlsSettings(verifyPeer: false, certificateAuthorityPath: __DIR__))->shouldVerifyPeer());
    }

    public function testRejectsClientCertificateKeyWithoutCertificate(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('client certificate key file without a client certificate file');

        new TlsSettings(clientCertificateKeyFile: __FILE__); // NOSONAR
    }

    public function testRejectsPassphraseWithoutKeyFile(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('client certificate key passphrase without key file');

        new TlsSettings(clientCertificateFile: __FILE__, clientCertificateKeyPassphrase: 'secret'); // NOSONAR
    }

    /**
     * @dataProvider emptyAlpnProvider
     */
    public function testRejectsEmptyOrWhitespaceAlpn(string $alpn): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('TLS ALPN');

        new TlsSettings(alpn: $alpn); // NOSONAR
    }

    /**
     * @return array<string, array{string}>
     */
    public function emptyAlpnProvider(): array
    {
        return [
            'empty' => [''],
            'space' => [' '],
            'whitespace' => ["\t\n"],
        ];
    }

    /**
     * @dataProvider invalidCryptoMethodProvider
     */
    public function testRejectsNonPositiveCryptoMethod(int $cryptoMethod): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('TLS crypto method');

        new TlsSettings(cryptoMethod: $cryptoMethod); // NOSONAR
    }

    /**
     * @return array<string, array{int}>
     */
    public function invalidCryptoMethodProvider(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
        ];
    }

    /**
     * @dataProvider validPeerNameProvider
     */
    public function testAcceptsValidPeerNames(string $peerName): void
    {
        $settings = new TlsSettings(peerName: $peerName);

        $this->assertSame($peerName, $settings->peerName);
    }

    /**
     * @return array<string, array{string}>
     */
    public function validPeerNameProvider(): array
    {
        return [
            'hostname' => ['cert.example.com'],
            'single label' => ['localhost'],
            'single hyphenated label' => ['a-b'],
            'IPv4' => ['127.0.0.1'],
            'IPv6' => ['::1'],
            'IPv6 full' => ['2001:db8::1'],
        ];
    }

    /**
     * @dataProvider invalidPeerNameProvider
     */
    public function testRejectsInvalidPeerNames(string $peerName): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('TLS peer name');

        new TlsSettings(peerName: $peerName); // NOSONAR
    }

    /**
     * @return array<string, array{string}>
     */
    public function invalidPeerNameProvider(): array
    {
        return [
            'empty' => [''],
            'space' => ['cert example.com'],
            'control' => ["cert\x01example.com"],
            'crlf' => ["cert\r\nexample.com"],
            'bracketed IPv6' => ['[::1]'],
            'zone' => ['fe80::1%eth0'],
            'slash' => ['cert/host'],
            'question mark' => ['cert?host'],
            'fragment' => ['cert#host'],
            'authority delimiter' => ['cert@host'],
            'underscore' => ['cert_host.example.com'],
            'leading dot' => ['.example.com'],
            'empty label' => ['example..com'],
            'leading hyphen' => ['-bad.example.com'],
            'trailing hyphen' => ['bad-.example.com'],
            'invalid IPv4' => ['999.999.999.999'],
            'invalid IPv6' => ['fe80::gg'],
            'too long label' => [str_repeat('a', 64) . '.example.com'],
        ];
    }

    public function testValidateForConnectionAcceptsExistingFilesAndDirectories(): void
    {
        $settings = new TlsSettings(
            certificateAuthorityFile: __FILE__,
            certificateAuthorityPath: __DIR__,
            clientCertificateFile: __FILE__,
            clientCertificateKeyFile: __FILE__,
        );

        $settings->validateForConnection();

        $this->assertTrue(true);
    }

    /**
     * @dataProvider invalidCertificateConfigurationProvider
     */
    public function testValidateForConnectionRejectsMissingPaths(TlsSettings $settings): void
    {
        $this->expectException(ConfigurationInvalidException::class);

        $settings->validateForConnection();
    }

    /**
     * @return array<string, array{TlsSettings}>
     */
    public function invalidCertificateConfigurationProvider(): array
    {
        return [
            'missing CA file' => [new TlsSettings(certificateAuthorityFile: __DIR__ . '/not_existing_file')],
            'CA path is not a directory' => [new TlsSettings(certificateAuthorityPath: __FILE__)],
            'missing client certificate file' => [new TlsSettings(clientCertificateFile: __DIR__ . '/not_existing_file')],
            'missing client key file' => [new TlsSettings(
                clientCertificateFile: __FILE__,
                clientCertificateKeyFile: __DIR__ . '/not_existing_file',
            )],
        ];
    }
}
