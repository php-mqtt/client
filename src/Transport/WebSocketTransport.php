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
        'content-length',
        'transfer-encoding',
        'te',
        'trailer',
        'expect',
    ];

    private const HANDSHAKE_MAX_BYTES = 16_384;

    /**
     * @var array<string, string>
     */
    private array $headers;

    private string $rawBuffer                      = '';
    private string $payloadBuffer                  = '';
    private ?int $fragmentedOpcode                 = null;
    private string $fragmentedPayload              = '';
    private bool $closeSent                        = false;
    private ?DataTransferException $pendingFailure = null;
    private LoggerInterface $webSocketLogger;
    private Clock $webSocketClock;
    private WebSocketFrameCodec $codec;

    /**
     * WebSocketTransport constructor.
     *
     * @param array<string, string> $headers Additional HTTP headers for the Upgrade request.
     */
    public function __construct(
        private string $host,
        private int $port,
        LoggerInterface $logger,
        Clock $clock,
        private string $path = '/',
        array $headers = [],
    )
    {
        if ($this->host === '' || preg_match('/[\x00-\x20\x7f\/\\\\?#@]/', $this->host) === 1) {
            throw new InvalidArgumentException(message: 'The WebSocket host must not be empty or contain whitespace, controls or URI delimiters.');
        }

        if (!str_starts_with($this->path, '/') || preg_match(pattern: '/[\x00-\x20\x7f#]/', subject: $this->path)) {
            throw new InvalidArgumentException(message: 'The WebSocket path must start with / and contain no spaces, controls or fragment.');
        }

        $this->validateHeaders($headers);
        $this->headers         = $headers;
        $this->webSocketLogger = $logger;
        $this->webSocketClock  = $clock;
        $this->codec           = new WebSocketFrameCodec();

        parent::__construct($this->host, $this->port, $logger, $clock);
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

        if (!isset($headers['sec-websocket-protocol']) || $headers['sec-websocket-protocol'] !== 'mqtt') {
            $this->failHandshake('the broker did not select the mqtt WebSocket subprotocol');
        }

        if (isset($headers['sec-websocket-extensions'])) {
            $this->failHandshake('the broker selected an extension that was not offered');
        }

        $this->webSocketLogger->debug('WebSocket handshake completed successfully.');
    }

    /**
     * Builds the Host header value, bracketing unbracketed IPv6 literals.
     */
    private function buildHostHeader(): string
    {
        $host = $this->host;

        if (str_contains($host, ':') && !(str_starts_with($host, '[') && str_ends_with($host, ']'))) {
            $host = '[' . $host . ']';
        }

        return $host . ':' . $this->port;
    }

    /**
     * Calculates the RFC 6455 Sec-WebSocket-Accept header value.
     */
    private function calculateAccept(string $key): string
    {
        return base64_encode(sha1(string: $key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', binary: true)); // NOSONAR - RFC 6455 requires SHA-1.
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
     * {@inheritDoc}
     */
    public function write(string $data, ?int $length = null): int
    {
        $calculatedLength = strlen($data);
        $length           = min($length ?? $calculatedLength, $calculatedLength);

        if ($length <= 0) {
            return 0;
        }

        $frame = $this->codec->encodeBinaryFrame(substr($data, 0, $length));

        parent::write($frame, strlen($frame));

        return $length;
    }

    /**
     * {@inheritDoc}
     */
    public function read(int $limit = 8192, bool $withoutBlocking = false, ?float $timeout = null): string
    {
        if ($limit <= 0) {
            return '';
        }

        if ($this->pendingFailure !== null) {
            $failure = $this->pendingFailure;
            $this->resetWebSocketState();
            parent::close();

            throw $failure;
        }

        if ($withoutBlocking) {
            try {
                $this->processBufferedFrames();
            } catch (DataTransferException $exception) {
                $this->pendingFailure = $exception;

                return '';
            }

            if ($this->payloadBuffer !== '') {
                return $this->takePayload($limit);
            }

            try {
                $chunk = parent::read(8192, true);
            } catch (DataTransferException $exception) {
                $this->pendingFailure = $exception;

                return '';
            }

            if ($chunk !== '') {
                $this->rawBuffer .= $chunk;

                try {
                    $this->processBufferedFrames();
                } catch (DataTransferException $exception) {
                    $this->pendingFailure = $exception;

                    return '';
                }
            }

            return $this->takePayload($limit);
        }

        $result        = '';
        $socketTimeout = $timeout ?? ($this->settings !== null ? $this->settings->getSocketTimeout() : 5);
        $deadline      = $this->webSocketClock->monotonicNanoseconds() + (int) max(0.0, $socketTimeout * 1_000_000_000);

        while (strlen($result) < $limit) {
            try {
                $this->processBufferedFrames();
            } catch (DataTransferException $exception) {
                if ($result !== '') {
                    $this->pendingFailure = $exception;

                    return $result;
                }

                throw $exception;
            }

            if ($this->payloadBuffer !== '') {
                $result .= $this->takePayload($limit - strlen($result));
                continue;
            }

            if ($this->socket === null || feof($this->socket)) {
                $failure = new DataTransferException(
                    code: DataTransferException::EXCEPTION_RX_DATA,
                    error: 'The socket has reached EOF which indicates it has been closed by the broker.'
                );

                $this->close();

                if ($result !== '') {
                    $this->pendingFailure = $failure;

                    return $result;
                }

                throw $failure;
            }

            $remaining = $deadline - $this->webSocketClock->monotonicNanoseconds();
            if ($remaining <= 0) {
                $this->webSocketLogger->error('Reading data from the WebSocket of the broker timed out.');

                $failure = new DataTransferException(
                    code: DataTransferException::EXCEPTION_RX_DATA,
                    error: 'Reading data from the WebSocket timed out.'
                );

                if ($result !== '') {
                    $this->pendingFailure = $failure;

                    return $result;
                }

                throw $failure;
            }

            $readable = parent::waitForReadable((int) intdiv($remaining, 1_000));
            if ($readable === false) {
                continue;
            }

            if ($readable === null) {
                $failure = new DataTransferException(
                    code: DataTransferException::EXCEPTION_RX_DATA,
                    error: 'Waiting for data from the WebSocket failed.'
                );

                if ($result !== '') {
                    $this->pendingFailure = $failure;

                    return $result;
                }

                throw $failure;
            }

            try {
                $chunk = parent::read(8192, true);
            } catch (DataTransferException $exception) {
                if ($result !== '') {
                    $this->pendingFailure = $exception;

                    return $result;
                }

                throw $exception;
            }

            if ($chunk !== '') {
                $this->rawBuffer .= $chunk;
            }
        }

        return $result;
    }

    /**
     * {@inheritDoc}
     */
    public function waitForReadable(int $microseconds): ?bool
    {
        if ($this->payloadBuffer !== '') {
            return true;
        }

        if ($this->pendingFailure !== null) {
            return true;
        }

        if ($this->rawBuffer !== '') {
            $consumed = null;

            try {
                $frame = $this->codec->decode($this->rawBuffer, $consumed);
            } catch (DataTransferException $exception) {
                $this->handleCodecFailure($exception);
            }

            if ($frame !== null) {
                return true;
            }
        }

        return parent::waitForReadable($microseconds);
    }

    /**
     * {@inheritDoc}
     */
    public function shutdownWrite(): void
    {
        $this->sendCloseBestEffort();
        $this->resetWebSocketState();

        parent::shutdownWrite();
    }

    /**
     * {@inheritDoc}
     */
    public function close(): void
    {
        $this->resetWebSocketState();

        parent::close();
    }

    /**
     * Decodes all complete frames currently buffered in the raw buffer.
     */
    private function processBufferedFrames(): void
    {
        while ($this->rawBuffer !== '' && $this->payloadBuffer === '') {
            $consumed = null;

            try {
                $frame = $this->codec->decode($this->rawBuffer, $consumed);
            } catch (DataTransferException $exception) {
                $this->handleCodecFailure($exception);
            }

            if ($frame === null) {
                return;
            }

            $this->rawBuffer = substr($this->rawBuffer, (int) $consumed);
            $this->handleFrame($frame);
        }
    }

    /**
     * Handles one decoded server frame.
     *
     * @param array{fin: bool, opcode: int, payload: string} $frame
     */
    private function handleFrame(array $frame): void
    {
        $opcode = $frame['opcode'];

        if ($opcode === WebSocketFrameCodec::OPCODE_PING) {
            parent::write($this->codec->encodeControlFrame(WebSocketFrameCodec::OPCODE_PONG, $frame['payload']));

            return;
        }

        if ($opcode === WebSocketFrameCodec::OPCODE_PONG) {
            return;
        }

        if ($opcode === WebSocketFrameCodec::OPCODE_CLOSE) {
            $this->sendCloseBestEffort($frame['payload']);
            $this->resetWebSocketState();
            parent::close();

            throw new DataTransferException(
                code: DataTransferException::EXCEPTION_RX_DATA,
                error: 'The WebSocket connection was closed by the broker.'
            );
        }

        if ($opcode === WebSocketFrameCodec::OPCODE_TEXT) {
            if ($this->fragmentedOpcode !== null) {
                $this->failProtocol('A new data frame was received during a fragmented WebSocket message.', 1002);
            }

            $this->failProtocol('Text WebSocket frames are not supported for MQTT.', 1003);
        }

        if ($opcode === WebSocketFrameCodec::OPCODE_BINARY) {
            if ($this->fragmentedOpcode !== null) {
                $this->failProtocol('A new data frame was received during a fragmented WebSocket message.', 1002);
            }

            if ($frame['fin']) {
                $this->appendPayload($frame['payload']);

                return;
            }

            $this->fragmentedOpcode  = WebSocketFrameCodec::OPCODE_BINARY;
            $this->fragmentedPayload = $frame['payload'];

            return;
        }

        if ($opcode === WebSocketFrameCodec::OPCODE_CONTINUATION) {
            if ($this->fragmentedOpcode === null) {
                $this->failProtocol('An unexpected WebSocket continuation frame was received.', 1002);
            }

            $this->fragmentedPayload .= $frame['payload'];

            if (strlen($this->fragmentedPayload) > WebSocketFrameCodec::MAX_PAYLOAD_BYTES) {
                $this->failProtocol('The fragmented WebSocket message exceeds the maximum supported size.', 1009);
            }

            if ($frame['fin']) {
                $payload                 = $this->fragmentedPayload;
                $this->fragmentedOpcode  = null;
                $this->fragmentedPayload = '';
                $this->appendPayload($payload);
            }
        }
    }

    /**
     * Appends decoded payload bytes to the payload buffer.
     */
    private function appendPayload(string $payload): void
    {
        if (strlen($this->payloadBuffer) + strlen($payload) > WebSocketFrameCodec::MAX_PAYLOAD_BYTES) {
            $this->failProtocol('The buffered WebSocket payload exceeds the maximum supported size.', 1009);
        }

        $this->payloadBuffer .= $payload;
    }

    /**
     * Takes up to the given number of decoded payload bytes from the buffer.
     */
    private function takePayload(int $limit): string
    {
        if ($this->payloadBuffer === '' || $limit <= 0) {
            return '';
        }

        $chunk               = substr($this->payloadBuffer, 0, $limit);
        $this->payloadBuffer = substr($this->payloadBuffer, strlen($chunk));

        return $chunk;
    }

    /**
     * Closes the WebSocket, sends a protocol error close frame and throws.
     */
    private function failProtocol(string $message, int $closeCode): never
    {
        $this->sendCloseBestEffort(pack('n', $closeCode));
        $this->resetWebSocketState();
        parent::close();

        throw new DataTransferException(
            code: DataTransferException::EXCEPTION_RX_DATA,
            error: $message
        );
    }

    /**
     * Handles a codec failure by sending the appropriate close frame and closing.
     */
    private function handleCodecFailure(DataTransferException $exception): never
    {
        $closeCode = $exception instanceof WebSocketProtocolException
            ? $exception->getWebSocketCloseCode()
            : 1002;

        $this->sendCloseBestEffort(pack('n', $closeCode));
        $this->resetWebSocketState();
        parent::close();

        throw $exception;
    }

    /**
     * Sends a masked close frame at most once, ignoring transport failures.
     */
    private function sendCloseBestEffort(string $payload = ''): void
    {
        if ($this->closeSent || $this->socket === null || !is_resource($this->socket)) {
            return;
        }

        $this->closeSent = true;

        try {
            parent::write($this->codec->encodeControlFrame(WebSocketFrameCodec::OPCODE_CLOSE, $payload));
        } catch (DataTransferException) {
            // Closing is best effort; the connection is already being torn down.
        }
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
        $this->pendingFailure    = null;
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
