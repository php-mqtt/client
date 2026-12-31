<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\ProxySettings;
use PHPUnit\Framework\TestCase;

/**
 * Tests proxy configuration validation and connection settings integration.
 *
 * @package Tests\Unit
 */
class ProxySettingsTest extends TestCase
{
    public function testStoresProxyConfigurationAndSupportsCredentials(): void
    {
        $proxy = new ProxySettings('proxy.example.com', 3128, 'user', 'secret');

        $this->assertSame('proxy.example.com', $proxy->host);
        $this->assertSame(3128, $proxy->port);
        $this->assertSame('user', $proxy->username);
        $this->assertSame('secret', $proxy->password);

        $withoutCredentials = new ProxySettings('proxy.example.com', 3128);
        $this->assertNull($withoutCredentials->username);
        $this->assertNull($withoutCredentials->password);
    }

    /**
     * @dataProvider invalidHostProvider
     */
    public function testRejectsInvalidHost(string $host): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ProxySettings($host, 3128); // NOSONAR
    }

    /**
     * @return array<string, array{string}>
     */
    public function invalidHostProvider(): array
    {
        return [
            'empty' => [''],
            'whitespace' => ['proxy host'],
            'crlf injection' => ["proxy\r\nX-Injected: yes"],
            'nul byte' => ["proxy\0host"],
            'path delimiter' => ['proxy/host'],
            'authority delimiter' => ['proxy@host'],
            'host with port' => ['127.0.0.1:3128'],
            'malformed brackets' => ['[::1'],
            'non-ipv6 bracketed host' => ['[127.0.0.1]'],
            'stray brackets in hostname' => ['broker]evil['],
            'empty ipv6 zone' => ['fe80::%'],
            'zone without ipv6 address' => ['proxy%zone'],
            'zone containing colon' => ['fe80::1%eth0:3128'],
            'invalid zone characters' => ['[fe80::1%eth:0]'],
            'invalid ipv6' => ['[gggg::1]'],
        ];
    }

    /**
     * @dataProvider validIpv6HostProvider
     */
    public function testAcceptsIpv6ProxyHosts(string $host): void
    {
        $proxy = new ProxySettings($host, 3128);

        $this->assertSame($host, $proxy->host);
    }

    /**
     * @return array<string, array{string}>
     */
    public function validIpv6HostProvider(): array
    {
        return [
            'unbracketed' => ['::1'],
            'bracketed' => ['[::1]'],
            'unbracketed with zone' => ['fe80::1%eth0'],
            'bracketed with zone' => ['[fe80::1%eth0]'],
        ];
    }

    /**
     * @dataProvider invalidPortProvider
     */
    public function testRejectsInvalidPort(int $port): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ProxySettings('proxy.example.com', $port); // NOSONAR
    }

    /**
     * @return array<string, array{int}>
     */
    public function invalidPortProvider(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
            'too large' => [65_536],
        ];
    }

    public function testRejectsEmptyOrControlCharacterUsername(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ProxySettings('proxy.example.com', 3128, "user\0name"); // NOSONAR
    }

    public function testRejectsEmptyUsername(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ProxySettings('proxy.example.com', 3128, ''); // NOSONAR
    }

    public function testRejectsUsernameContainingColon(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ProxySettings('proxy.example.com', 3128, 'user:name'); // NOSONAR
    }

    public function testRejectsControlCharacterPassword(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ProxySettings('proxy.example.com', 3128, 'user', "pass\r\nword"); // NOSONAR
    }

    public function testRejectsPasswordWithoutUsername(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ProxySettings('proxy.example.com', 3128, password: 'secret'); // NOSONAR
    }

    public function testConnectionSettingsProxyIsImmutableAndNullable(): void
    {
        $base  = new ConnectionSettings();
        $proxy = new ProxySettings('proxy.example.com', 3128);

        $configured = $base->setProxy($proxy);

        $this->assertNull($base->getProxy());
        $this->assertSame($proxy, $configured->getProxy());
        $this->assertNull($configured->setProxy(null)->getProxy());
    }
}
