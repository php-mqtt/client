<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

/**
 * The connection scheme of an {@see Endpoint}.
 *
 * The scheme alone selects the transport and whether TLS is used. Default ports follow
 * the IANA MQTT ports for `tcp`/`tls` and the HTTP/HTTPS defaults for `ws`/`wss`.
 *
 * @package PhpMqtt\Client
 */
enum EndpointScheme: string
{
    case TCP = 'tcp';
    case TLS = 'tls';
    case WS  = 'ws';
    case WSS = 'wss';

    /**
     * Determines whether the scheme uses TLS.
     */
    public function isTls(): bool
    {
        return $this === self::TLS || $this === self::WSS;
    }

    /**
     * Determines whether the scheme uses the WebSocket transport.
     */
    public function isWebSocket(): bool
    {
        return $this === self::WS || $this === self::WSS;
    }

    /**
     * Returns the default port for the scheme.
     */
    public function defaultPort(): int
    {
        return match ($this) {
            self::TCP => 1883,
            self::TLS => 8883,
            self::WS => 80,
            self::WSS => 443,
        };
    }
}
