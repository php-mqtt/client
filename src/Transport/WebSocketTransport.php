<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Transport;

use InvalidArgumentException;
use PhpMqtt\Client\Contracts\Clock;
use Psr\Log\LoggerInterface;

/**
 * A WebSocket transport based on the parent TCP/TLS stream transport.
 *
 * @package PhpMqtt\Client\Transport
 */
final class WebSocketTransport extends StreamTransport
{
    private const RESERVED_HEADERS = [
        'host',
        'upgrade',
        'connection',
        'sec-websocket-key',
        'sec-websocket-version',
        'sec-websocket-protocol',
        'sec-websocket-extensions',
    ];

    /**
     * WebSocketTransport constructor.
     *
     * @param array<string, string> $headers Additional HTTP headers for the Upgrade request.
     */
    public function __construct(
        private string $webSocketHost,
        private int $webSocketPort,
        LoggerInterface $logger,
        Clock $clock,
        private string $path = '/',
        private array $headers = [],
    )
    {
        if (!str_starts_with($this->path, '/') || preg_match(pattern: '/[\x00-\x20\x7f#]/', subject: $this->path)) {
            throw new InvalidArgumentException(message: 'The WebSocket path must start with / and contain no spaces, controls or fragment.');
        }

        $this->validateHeaders($this->headers);

        parent::__construct($this->webSocketHost, $this->webSocketPort, $logger, $clock);
    }

    /**
     * Validates the custom Upgrade request headers.
     *
     * @param array<mixed, mixed> $headers
     */
    private function validateHeaders(array $headers): void
    {
        $seen = [];

        foreach ($headers as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                throw new InvalidArgumentException(message: 'WebSocket header names and values must be strings.');
            }

            if (preg_match(pattern: '/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/', subject: $name) !== 1) {
                throw new InvalidArgumentException(message: sprintf('Invalid WebSocket header name "%s".', $name));
            }

            $normalized = strtolower($name);

            if (in_array($normalized, self::RESERVED_HEADERS, true)) {
                throw new InvalidArgumentException(message: sprintf(
                    'The WebSocket header "%s" is managed by the transport and cannot be overridden.',
                    $name
                ));
            }

            if (isset($seen[$normalized])) {
                throw new InvalidArgumentException(message: sprintf('Duplicate WebSocket header "%s".', $name));
            }

            if (preg_match(pattern: '/[\x00-\x08\x0a-\x1f\x7f]/', subject: $value) === 1) {
                throw new InvalidArgumentException(message: sprintf(
                    'The WebSocket header "%s" contains invalid control characters.',
                    $name
                ));
            }

            $seen[$normalized] = true;
        }
    }
}
