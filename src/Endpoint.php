<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

use InvalidArgumentException;

/**
 * Immutable broker endpoint description.
 *
 * The endpoint is the single source of truth for the scheme, host, port, TLS settings
 * and WebSocket path/headers. The scheme alone determines whether TLS and the WebSocket
 * transport are used.
 *
 * @package PhpMqtt\Client
 */
final class Endpoint
{
    private const WEB_SOCKET_RESERVED_HEADERS = [
        'host',
        'upgrade',
        'connection',
        'sec-websocket-key',
        'sec-websocket-version',
        'sec-websocket-protocol',
        'sec-websocket-extensions',
        'content-length',
        'transfer-encoding',
        'te',
        'trailer',
        'expect',
    ];

    private readonly string $host;
    private readonly int $port;
    private readonly ?TlsSettings $tls;
    private readonly string $webSocketPath;

    /** @var array<string, string> */
    private readonly array $webSocketHeaders;

    /**
     * Creates a new endpoint.
     *
     * @param array<string, string> $webSocketHeaders Additional HTTP headers for the WebSocket Upgrade request.
     */
    public function __construct(
        public readonly EndpointScheme $scheme,
        string $host,
        ?int $port = null,
        ?TlsSettings $tls = null,
        string $webSocketPath = '/',
        array $webSocketHeaders = [],
    )
    {
        if (!$scheme->isTls() && $tls !== null) {
            throw new InvalidArgumentException('TLS settings require the tls or wss scheme.');
        }

        if (!$scheme->isWebSocket() && ($webSocketPath !== '/' || $webSocketHeaders !== [])) {
            throw new InvalidArgumentException('WebSocket path/headers require the ws or wss scheme.');
        }

        $hostError = HostAddress::validationError($host);
        if ($hostError !== null) {
            throw new InvalidArgumentException('The broker host ' . $hostError);
        }

        $port ??= $scheme->defaultPort();

        if ($port < 1 || $port > 65_535) {
            throw new InvalidArgumentException('The broker port must be between 1 and 65535.');
        }

        if ($scheme->isWebSocket()) {
            if (!str_starts_with($webSocketPath, '/')
                || preg_match('/[\x00-\x20\x7f#]/', $webSocketPath) === 1
            ) {
                throw new InvalidArgumentException(
                    'The WebSocket path must start with / and contain no spaces, controls or fragment.'
                );
            }

            self::validateWebSocketHeaders($webSocketHeaders);
        }

        $this->host             = $host;
        $this->port             = $port;
        $this->tls              = $scheme->isTls() ? ($tls ?? new TlsSettings()) : null;
        $this->webSocketPath    = $webSocketPath;
        $this->webSocketHeaders = $webSocketHeaders;
    }

    /**
     * Creates a plain TCP endpoint (defaults to port 1883).
     */
    public static function createTcp(string $host, int $port = 1883): self
    {
        return new self(
            scheme: EndpointScheme::TCP,
            host: $host,
            port: $port,
        );
    }

    /**
     * Creates a TLS endpoint (defaults to port 8883).
     */
    public static function createTls(string $host, int $port = 8883, ?TlsSettings $tls = null): self
    {
        return new self(
            scheme: EndpointScheme::TLS,
            host: $host,
            port: $port,
            tls: $tls,
        );
    }

    /**
     * Creates a WebSocket endpoint (defaults to port 80 and path `/`).
     *
     * @param array<string, string> $headers Additional HTTP headers for the Upgrade request.
     */
    public static function createWebSocket(string $host, int $port = 80, string $path = '/', array $headers = []): self
    {
        return new self(
            scheme: EndpointScheme::WS,
            host: $host,
            port: $port,
            webSocketPath: $path,
            webSocketHeaders: $headers,
        );
    }

    /**
     * Creates a secure WebSocket endpoint (defaults to port 443 and path `/`).
     *
     * @param array<string, string> $headers Additional HTTP headers for the Upgrade request.
     */
    public static function createSecureWebSocket(
        string $host,
        int $port = 443,
        ?TlsSettings $tls = null,
        string $path = '/',
        array $headers = [],
    ): self
    {
        return new self(
            scheme: EndpointScheme::WSS,
            host: $host,
            port: $port,
            tls: $tls,
            webSocketPath: $path,
            webSocketHeaders: $headers,
        );
    }

    /**
     * Returns the endpoint scheme.
     */
    public function getScheme(): EndpointScheme
    {
        return $this->scheme;
    }

    /**
     * Returns the broker host as configured.
     */
    public function getHost(): string
    {
        return $this->host;
    }

    /**
     * Returns the broker port, resolving the scheme default when none was configured.
     */
    public function getPort(): int
    {
        return $this->port;
    }

    /**
     * Returns the TLS settings for TLS or secure WebSocket endpoints, or null for plaintext schemes.
     */
    public function getTlsSettings(): ?TlsSettings
    {
        return $this->tls;
    }

    /**
     * Returns the WebSocket request path for WebSocket endpoints, or `/` for other schemes.
     */
    public function getWebSocketPath(): string
    {
        return $this->webSocketPath;
    }

    /**
     * Returns the additional WebSocket Upgrade headers for WebSocket endpoints, or an empty array for other schemes.
     *
     * @return array<string, string>
     */
    public function getWebSocketHeaders(): array
    {
        return $this->webSocketHeaders;
    }

    /**
     * Determines whether the endpoint uses TLS.
     */
    public function isTls(): bool
    {
        return $this->scheme->isTls();
    }

    /**
     * Determines whether the endpoint uses the WebSocket transport.
     */
    public function isWebSocket(): bool
    {
        return $this->scheme->isWebSocket();
    }

    /**
     * Validates the custom WebSocket Upgrade request headers.
     *
     * @param array<mixed, mixed> $headers
     */
    private static function validateWebSocketHeaders(array $headers): void
    {
        $seen = [];

        foreach ($headers as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                throw new InvalidArgumentException('WebSocket header names and values must be strings.');
            }

            if (preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/', $name) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid WebSocket header name "%s".', $name));
            }

            $normalized = strtolower($name);

            if (in_array($normalized, self::WEB_SOCKET_RESERVED_HEADERS, true)
                || str_starts_with($normalized, 'sec-websocket-')
            ) {
                throw new InvalidArgumentException(sprintf(
                    'The WebSocket header "%s" is managed by the transport and cannot be overridden.',
                    $name
                ));
            }

            if (isset($seen[$normalized])) {
                throw new InvalidArgumentException(sprintf('Duplicate WebSocket header "%s".', $name));
            }

            if (preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $value) === 1) {
                throw new InvalidArgumentException(sprintf(
                    'The WebSocket header "%s" contains invalid control characters.',
                    $name
                ));
            }

            $seen[$normalized] = true;
        }
    }
}
