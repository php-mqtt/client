<?php

declare(strict_types=1);

namespace Tests\Unit;

use InvalidArgumentException;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\EndpointScheme;
use PhpMqtt\Client\TlsSettings;
use PHPUnit\Framework\TestCase;

/**
 * Tests the Endpoint value object validation and factory helpers.
 *
 * @package Tests\Unit
 */
class EndpointTest extends TestCase
{
    /**
     * @dataProvider schemeProvider
     */
    public function testSchemeAttributesAndDefaultPorts(
        EndpointScheme $scheme,
        bool $isTls,
        bool $isWebSocket,
        int $defaultPort,
    ): void {
        $this->assertSame($isTls, $scheme->isTls());
        $this->assertSame($isWebSocket, $scheme->isWebSocket());
        $this->assertSame($defaultPort, $scheme->defaultPort());

        $endpoint = new Endpoint($scheme, 'broker.example.com');

        $this->assertSame($scheme, $endpoint->getScheme());
        $this->assertSame($scheme, $endpoint->scheme);
        $this->assertSame($defaultPort, $endpoint->getPort());
        $this->assertSame($isTls, $endpoint->isTls());
        $this->assertSame($isWebSocket, $endpoint->isWebSocket());
        if ($isTls) {
            $this->assertEquals(new TlsSettings(), $endpoint->getTlsSettings());
        } else {
            $this->assertNull($endpoint->getTlsSettings());
        }
        $this->assertSame('/', $endpoint->getWebSocketPath());
        $this->assertSame([], $endpoint->getWebSocketHeaders());
    }

    /**
     * @return array<string, array{EndpointScheme, bool, bool, int}>
     */
    public function schemeProvider(): array
    {
        return [
            'tcp' => [EndpointScheme::TCP, false, false, 1883],
            'tls' => [EndpointScheme::TLS, true, false, 8883],
            'ws' => [EndpointScheme::WS, false, true, 80],
            'wss' => [EndpointScheme::WSS, true, true, 443],
        ];
    }

    /**
     * @dataProvider schemeProvider
     */
    public function testExplicitPortOverridesSchemeDefault(EndpointScheme $scheme): void
    {
        $endpoint = new Endpoint($scheme, 'broker.example.com', 9000);

        $this->assertSame(9000, $endpoint->getPort());
    }

    /**
     * @dataProvider invalidPortProvider
     */
    public function testRejectsInvalidPort(int $port): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The broker port must be between 1 and 65535.');

        new Endpoint(EndpointScheme::TCP, 'broker.example.com', $port); // NOSONAR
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

    /**
     * @dataProvider plaintextSchemeProvider
     */
    public function testRejectsTlsSettingsForPlaintextSchemes(EndpointScheme $scheme): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('TLS settings require the tls or wss scheme.');

        new Endpoint($scheme, 'broker.example.com', tls: new TlsSettings()); // NOSONAR
    }

    /**
     * @return array<string, array{EndpointScheme}>
     */
    public function plaintextSchemeProvider(): array
    {
        return [
            'tcp' => [EndpointScheme::TCP],
            'ws' => [EndpointScheme::WS],
        ];
    }

    /**
     * @dataProvider tlsSchemeProvider
     */
    public function testTlsSchemeNormalizesMissingTlsSettingsToDefaults(EndpointScheme $scheme): void
    {
        $endpoint = new Endpoint($scheme, 'broker.example.com');

        $this->assertInstanceOf(TlsSettings::class, $endpoint->getTlsSettings());
        $this->assertTrue($endpoint->getTlsSettings()->verifyPeer);
    }

    /**
     * @dataProvider tlsSchemeProvider
     */
    public function testTlsSchemeKeepsExplicitTlsSettings(EndpointScheme $scheme): void
    {
        $tls      = new TlsSettings(verifyPeer: false);
        $endpoint = new Endpoint($scheme, 'broker.example.com', tls: $tls);

        $this->assertSame($tls, $endpoint->getTlsSettings());
    }

    /**
     * @return array<string, array{EndpointScheme}>
     */
    public function tlsSchemeProvider(): array
    {
        return [
            'tls' => [EndpointScheme::TLS],
            'wss' => [EndpointScheme::WSS],
        ];
    }

    /**
     * @dataProvider nonWebSocketSchemeProvider
     */
    public function testRejectsWebSocketPathForNonWebSocketSchemes(EndpointScheme $scheme): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('WebSocket path/headers require the ws or wss scheme.');

        new Endpoint($scheme, 'broker.example.com', webSocketPath: '/mqtt'); // NOSONAR
    }

    /**
     * @dataProvider nonWebSocketSchemeProvider
     */
    public function testRejectsWebSocketHeadersForNonWebSocketSchemes(EndpointScheme $scheme): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('WebSocket path/headers require the ws or wss scheme.');

        new Endpoint($scheme, 'broker.example.com', webSocketHeaders: ['X-Tenant' => 'acme']); // NOSONAR
    }

    /**
     * @return array<string, array{EndpointScheme}>
     */
    public function nonWebSocketSchemeProvider(): array
    {
        return [
            'tcp' => [EndpointScheme::TCP],
            'tls' => [EndpointScheme::TLS],
        ];
    }

    /**
     * @dataProvider validHostProvider
     */
    public function testStoresValidHostVerbatim(string $host): void
    {
        $endpoint = new Endpoint(EndpointScheme::TCP, $host);

        $this->assertSame($host, $endpoint->getHost());
    }

    /**
     * @return array<string, array{string}>
     */
    public function validHostProvider(): array
    {
        return [
            'IPv4' => ['127.0.0.1'],
            'hostname' => ['broker.example.com'],
            'bare IPv6' => ['::1'],
            'bracketed IPv6' => ['[::1]'],
            'scoped IPv6' => ['fe80::1%eth0'],
            'bracketed scoped IPv6' => ['[fe80::1%eth0]'],
        ];
    }

    /**
     * @dataProvider invalidHostProvider
     */
    public function testRejectsInvalidHost(string $host): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The broker host');

        new Endpoint(EndpointScheme::TCP, $host); // NOSONAR
    }

    /**
     * @return array<string, array{string}>
     */
    public function invalidHostProvider(): array
    {
        return [
            'empty' => [''],
            'whitespace' => ['broker host'],
            'control character' => ["broker\x01host"],
            'nul byte' => ["broker\0host"],
            'slash' => ['broker/host'],
            'backslash' => ['broker\\host'],
            'query delimiter' => ['broker?host'],
            'fragment delimiter' => ['broker#host'],
            'authority delimiter' => ['broker@host'],
            'host with port' => ['broker.example.com:1883'],
            'malformed brackets' => ['[::1'],
            'empty brackets' => ['[]'],
            'bracketed non-IPv6' => ['[127.0.0.1]'],
            'stray brackets' => ['broker]evil['],
            'invalid IPv6' => ['fe80::gg%eth0'],
            'empty zone' => ['fe80::1%'],
            'invalid zone characters' => ['fe80::1%eth:0'],
            'zone without IPv6' => ['broker%zone'],
        ];
    }

    /**
     * @dataProvider invalidWebSocketPathProvider
     */
    public function testRejectsInvalidWebSocketPath(string $path): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The WebSocket path');

        new Endpoint(EndpointScheme::WS, 'broker.example.com', webSocketPath: $path); // NOSONAR
    }

    /**
     * @return array<string, array{string}>
     */
    public function invalidWebSocketPathProvider(): array
    {
        return [
            'empty' => [''],
            'missing leading slash' => ['mqtt'],
            'space' => ['/bad path'],
            'newline' => ["/bad\npath"],
            'fragment' => ['/mqtt#fragment'],
        ];
    }

    /**
     * @dataProvider invalidWebSocketHeadersProvider
     *
     * @param array<mixed, mixed> $headers
     */
    public function testRejectsInvalidWebSocketHeaders(array $headers): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Endpoint(EndpointScheme::WS, 'broker.example.com', webSocketHeaders: $headers); // NOSONAR
    }

    /**
     * @return array<string, array{array<mixed, mixed>}>
     */
    public function invalidWebSocketHeadersProvider(): array
    {
        return [
            'integer key' => [[0 => 'x']],
            'integer value' => [['X-Test' => 1]],
            'invalid name' => [['Bad Header' => 'x']],
            'empty name' => [['' => 'x']],
            'crlf value' => [['X-Test' => "ok\r\nInjected: yes"]],
            'nul value' => [['X-Test' => "ok\0bad"]],
            'control value' => [['X-Test' => "ok\x01bad"]],
            'duplicate case-insensitive' => [['X-Test' => 'a', 'x-test' => 'b']],
            'host override' => [['Host' => 'evil.example.com']],
            'upgrade override' => [['upgrade' => 'h2c']],
            'connection override' => [['Connection' => 'close']],
            'any sec-websocket header' => [['Sec-WebSocket-Protocol' => 'mqttv3.1']],
            'content length override' => [['Content-Length' => '5']],
            'transfer encoding override' => [['Transfer-Encoding' => 'chunked']],
            'te override' => [['TE' => 'trailers']],
            'trailer override' => [['Trailer' => 'X-Test']],
            'expect override' => [['Expect' => '100-continue']],
        ];
    }

    public function testStoresWebSocketPathAndHeaders(): void
    {
        $headers  = ['Origin' => 'https://app.example.com', 'X-Tenant' => 'acme'];
        $endpoint = Endpoint::createWebSocket('broker.example.com', 8083, '/mqtt', $headers);

        $this->assertSame(EndpointScheme::WS, $endpoint->getScheme());
        $this->assertSame('/mqtt', $endpoint->getWebSocketPath());
        $this->assertSame($headers, $endpoint->getWebSocketHeaders());
    }

    public function testStaticCreateHelpersUseExpectedDefaults(): void
    {
        $tcp = Endpoint::createTcp('broker.example.com');
        $this->assertSame(EndpointScheme::TCP, $tcp->getScheme());
        $this->assertSame(1883, $tcp->getPort());
        $this->assertNull($tcp->getTlsSettings());

        $tls = Endpoint::createTls('broker.example.com');
        $this->assertSame(EndpointScheme::TLS, $tls->getScheme());
        $this->assertSame(8883, $tls->getPort());
        $this->assertInstanceOf(TlsSettings::class, $tls->getTlsSettings());

        $ws = Endpoint::createWebSocket('broker.example.com');
        $this->assertSame(EndpointScheme::WS, $ws->getScheme());
        $this->assertSame(80, $ws->getPort());
        $this->assertSame('/', $ws->getWebSocketPath());
        $this->assertSame([], $ws->getWebSocketHeaders());

        $wss = Endpoint::createSecureWebSocket('broker.example.com');
        $this->assertSame(EndpointScheme::WSS, $wss->getScheme());
        $this->assertSame(443, $wss->getPort());
        $this->assertInstanceOf(TlsSettings::class, $wss->getTlsSettings());
    }

    public function testStaticCreateHelpersForwardOverrides(): void
    {
        $tlsSettings = new TlsSettings(verifyPeer: false);
        $headers     = ['Authorization' => 'Bearer token'];

        $tls = Endpoint::createTls('broker.example.com', 9883, $tlsSettings);
        $this->assertSame(9883, $tls->getPort());
        $this->assertSame($tlsSettings, $tls->getTlsSettings());

        $ws = Endpoint::createWebSocket('broker.example.com', 8083, '/mqtt', $headers);
        $this->assertSame(8083, $ws->getPort());
        $this->assertSame('/mqtt', $ws->getWebSocketPath());
        $this->assertSame($headers, $ws->getWebSocketHeaders());

        $wss = Endpoint::createSecureWebSocket('broker.example.com', 9443, $tlsSettings, '/mqtt', $headers);
        $this->assertSame(9443, $wss->getPort());
        $this->assertSame($tlsSettings, $wss->getTlsSettings());
        $this->assertSame('/mqtt', $wss->getWebSocketPath());
        $this->assertSame($headers, $wss->getWebSocketHeaders());
    }
}
