<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\ConnectionSettings;
use PHPUnit\Framework\TestCase;

/**
 * Tests TLS crypto method configuration defaults and immutability.
 *
 * @package Tests\Unit
 */
class ConnectionSettingsTest extends TestCase
{
    public function testTlsCryptoMethodDefaultsToTls12AndTls13(): void
    {
        $settings = new ConnectionSettings();

        $this->assertSame(
            STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            $settings->getTlsCryptoMethod()
        );
    }

    public function testTlsCryptoMethodCanBeConfigured(): void
    {
        $settings = (new ConnectionSettings())->setTlsCryptoMethod(STREAM_CRYPTO_METHOD_ANY_CLIENT);

        $this->assertSame(STREAM_CRYPTO_METHOD_ANY_CLIENT, $settings->getTlsCryptoMethod());
    }
}
