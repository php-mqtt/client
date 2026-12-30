<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Transport;

use InvalidArgumentException;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Contracts\Clock;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\DataTransferException;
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

    private const HANDSHAKE_MAX_BYTES = 16_384;

    /**
     * @var array<string, string>
     */
    private array $headers;

    private string $rawBuffer         = '';
    private string $payloadBuffer     = '';
    private ?int $fragmentedOpcode    = null;
    private string $fragmentedPayload = '';
    private bool $closeSent           = false;
    private LoggerInterface $webSocketLogger;
    private Clock $webSocketClock;
    private WebSocketFrameCodec $codec;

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
        array $headers = [],
    )
    {
        if (!str_starts_with($this->path, '/') || preg_match(pattern: '/[\x00-\x20\x7f#]/', subject: $this->path)) {
            throw new InvalidArgumentException(message: 'The WebSocket path must start with / and contain no spaces, controls or fragment.');
        }

        $this->validateHeaders($headers);
        $this->headers         = $headers;
        $this->webSocketLogger = $logger;
        $this->webSocketClock  = $clock;
        $this->codec           = new WebSocketFrameCodec();

        parent::__construct($this->webSocketHost, $this->webSocketPort, $logger, $clock);
    }

    /**
     * {@inheritDoc}
     */
    public function connect(ConnectionSettings $settings): void
    {
        $this->resetWebSocketState();

        parent::connect($settings);

        try {
            $this->performHandshake($settings);
        } catch (ConnectingToBrokerFailedException $exception) {
            $this->close();

            throw $exception;
        } catch (DataTransferException) {
            $this->close();

            throw new ConnectingToBrokerFailedException(
                code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_SOCKET_ERROR,
                error: 'WebSocket handshake failed: the broker closed the connection or stopped responding.'
            );
        }
    }

    /**
     * Performs the HTTP Upgrade handshake using raw parent stream operations.
     */
    private function performHandshake(ConnectionSettings $settings): void
    {
        $key    = base64_encode(random_bytes(length: 16));
        $header = "GET {$this->path} HTTP/1.1\r\n"
            . "Host: {$this->buildHostHeader()}\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: {$key}\r\n"
            . "Sec-WebSocket-Version: 13\r\n"
            . "Sec-WebSocket-Protocol: mqtt\r\n";

        foreach ($this->headers as $name => $value) {
            $header .= "{$name}: {$value}\r\n";
        }

        parent::write($header . "\r\n");

        $deadline = $this->webSocketClock->monotonicNanoseconds() + $settings->getConnectTimeout() * 1_000_000_000;
        $response = '';

        while (!str_contains($response, "\r\n\r\n")) {
            $remaining = $deadline - $this->webSocketClock->monotonicNanoseconds();
            if ($remaining <= 0) {
                $this->failHandshake('timed out while waiting for the HTTP Upgrade response');
            }

            $response .= parent::read(1, false, $remaining / 1_000_000_000);

            if (strlen($response) > self::HANDSHAKE_MAX_BYTES) {
                $this->failHandshake('HTTP Upgrade response headers exceed the maximum size');
            }
        }

        $headerEnd = strpos($response, "\r\n\r\n");
        if ($headerEnd === false) {
            $this->failHandshake('incomplete HTTP Upgrade response headers');
        }

        $headerText = substr($response, 0, $headerEnd);
        $lines      = explode("\r\n", $headerText);
        $statusLine = array_shift($lines);

        if (!is_string($statusLine) || preg_match('/^HTTP\/1\.1 101(?: .*)?$/i', $statusLine) !== 1) {
            $this->failHandshake('unexpected HTTP status in Upgrade response');
        }

        $headers = [];
        foreach ($lines as $line) {
            $separator = strpos($line, ':');
            if ($separator === false) {
                $this->failHandshake('malformed HTTP header in Upgrade response');
            }

            $name  = strtolower(trim(substr($line, 0, $separator)));
            $value = trim(substr($line, $separator + 1));

            if ($name === '') {
                $this->failHandshake('malformed HTTP header in Upgrade response');
            }

            $headers[$name] = isset($headers[$name]) ? $headers[$name] . ', ' . $value : $value;
        }

        if (!isset($headers['upgrade']) || strtolower($headers['upgrade']) !== 'websocket') {
            $this->failHandshake('missing or invalid Upgrade header');
        }

        $connectionTokens = array_map('trim', explode(',', strtolower($headers['connection'] ?? '')));
        if (!in_array('upgrade', $connectionTokens, true)) {
            $this->failHandshake('missing or invalid Connection header');
        }

        if (!isset($headers['sec-websocket-accept']) || !hash_equals($this->calculateAccept($key), $headers['sec-websocket-accept'])) {
            $this->failHandshake('missing or invalid Sec-WebSocket-Accept header');
        }

        if (!isset($headers['sec-websocket-protocol']) || strtolower($headers['sec-websocket-protocol']) !== 'mqtt') {
            $this->failHandshake('the broker did not select the mqtt WebSocket subprotocol');
        }

        $this->webSocketLogger->debug('WebSocket handshake completed successfully.');
    }

    /**
     * Builds the Host header value, bracketing unbracketed IPv6 literals.
     */
    private function buildHostHeader(): string
    {
        $host = $this->webSocketHost;

        if (str_contains($host, ':') && !(str_starts_with($host, '[') && str_ends_with($host, ']'))) {
            $host = '[' . $host . ']';
        }

        return $host . ':' . $this->webSocketPort;
    }

    /**
     * Calculates the RFC 6455 Sec-WebSocket-Accept header value.
     */
    private function calculateAccept(string $key): string
    {
        return base64_encode(sha1(string: $key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', binary: true));
    }

    /**
     * Closes the connection and fails the handshake with a safe reason.
     */
    private function failHandshake(string $reason): never
    {
        $this->close();

        throw new ConnectingToBrokerFailedException(
            code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_SOCKET_ERROR,
            error: 'WebSocket handshake failed: ' . $reason . '.'
        );
    }

    /**
     * Resets WebSocket stream state before opening a connection.
     */
    private function resetWebSocketState(): void
    {
        $this->rawBuffer         = '';
        $this->payloadBuffer     = '';
        $this->fragmentedOpcode  = null;
        $this->fragmentedPayload = '';
        $this->closeSent         = false;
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
