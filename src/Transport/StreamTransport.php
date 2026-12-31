<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Transport;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Contracts\Clock;
use PhpMqtt\Client\Contracts\Transport;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\ProxySettings;
use Psr\Log\LoggerInterface;

/**
 * A TCP/TLS stream transport based on PHP stream sockets.
 *
 * This transport handles connection establishment, TLS negotiation, socket
 * timeouts and the low-level read/write calls including completion of partial
 * writes within the configured socket timeout.
 *
 * @package PhpMqtt\Client\Transport
 */
class StreamTransport implements Transport
{
    private const READ_FAILURE_MESSAGE     = 'Reading data from the socket failed. Has it been closed?';
    private const PROXY_RESPONSE_MAX_BYTES = 16_384;

    /** @var resource|null */
    protected $socket;

    protected ?ConnectionSettings $settings = null;

    /**
     * StreamTransport constructor.
     */
    public function __construct(
        private string $host,
        private int $port,
        private LoggerInterface $logger,
        private Clock $clock,
    )
    {
    }

    /**
     * {@inheritDoc}
     */
    public function connect(ConnectionSettings $settings): void
    {
        $this->close();
        $this->settings = $settings;

        try {
            $this->establishConnection($settings);
        } catch (\Throwable $exception) {
            $this->close();

            throw $exception;
        }
    }

    /**
     * Establishes a new socket connection using the already configured settings.
     *
     * @throws ConnectingToBrokerFailedException
     */
    private function establishConnection(ConnectionSettings $settings): void
    {
        $proxy = $settings->getProxy();

        $contextOptions = [];

        // Only if TLS is enabled, we add all TLS options to the context options.
        if ($settings->shouldUseTls()) {
            $this->logger->debug('Using TLS for the connection to the broker.');

            $shouldVerifyPeer = $settings->shouldTlsVerifyPeer()
                                || $settings->getTlsCertificateAuthorityFile() !== null
                                || $settings->getTlsCertificateAuthorityPath() !== null;

            if (!$shouldVerifyPeer) {
                $this->logger->warning('Using TLS without peer verification is discouraged. Are you aware of the security risk?');
            }

            if ($settings->isTlsSelfSignedAllowed()) {
                $this->logger->warning('Using TLS with self-signed certificates is discouraged. Please use a CA file to verify it.');
            }

            $tlsOptions = [
                'verify_peer' => $shouldVerifyPeer,
                'verify_peer_name' => $settings->shouldTlsVerifyPeerName(),
                'allow_self_signed' => $settings->isTlsSelfSignedAllowed(),
            ];

            if ($settings->getTlsCertificateAuthorityFile() !== null) {
                $tlsOptions['cafile'] = $settings->getTlsCertificateAuthorityFile();
            }

            if ($settings->getTlsCertificateAuthorityPath() !== null) {
                $tlsOptions['capath'] = $settings->getTlsCertificateAuthorityPath();
            }

            if ($settings->getTlsClientCertificateFile() !== null) {
                $tlsOptions['local_cert'] = $settings->getTlsClientCertificateFile();
            }

            if ($settings->getTlsClientCertificateKeyFile() !== null) {
                $tlsOptions['local_pk'] = $settings->getTlsClientCertificateKeyFile();
            }

            if ($settings->getTlsClientCertificateKeyPassphrase() !== null) {
                $tlsOptions['passphrase'] = $settings->getTlsClientCertificateKeyPassphrase();
            }

            if ($settings->getTlsAlpn() !== null) {
                $tlsOptions['alpn_protocols'] = $settings->getTlsAlpn();
            }

            $tlsOptions['peer_name'] = $this->getTlsPeerName();

            $contextOptions['ssl'] = $tlsOptions;
        }

        $connectionString = $proxy !== null
            ? $this->buildConnectionStringFor(host: $proxy->host, port: $proxy->port)
            : $this->buildConnectionString();
        $socketContext    = stream_context_create($contextOptions);

        $socket = @stream_socket_client(
            address: $connectionString,
            error_code: $errorCode,
            error_message: $errorMessage,
            timeout: $settings->getConnectTimeout(),
            flags: STREAM_CLIENT_CONNECT,
            context: $socketContext
        );

        // The socket will be set to false if stream_socket_client() returned an error.
        if ($socket === false) {
            $this->logger->error(
                message: ($proxy !== null
                    ? 'Establishing a connection with the proxy using the connection string [{connectionString}] failed: {error}'
                    : 'Establishing a connection with the broker using the connection string [{connectionString}] failed: {error}'),
                context: [
                    'connectionString' => $connectionString,
                    'error' => $errorMessage,
                    'code' => $errorCode,
                ]
            );
            throw new ConnectingToBrokerFailedException(
                code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_SOCKET_ERROR,
                error: sprintf(($proxy !== null ? 'Proxy socket error [%d]: %s' : 'Socket error [%d]: %s'), $errorCode, $errorMessage),
                connectionErrorCode: (string) $errorCode,
                connectionErrorMessage: $errorMessage
            );
        }

        $this->socket = $socket;

        // Apply a bounded timeout before the proxy tunnel and TLS handshake as well, so a peer that
        // accepts TCP but stalls during TLS negotiation cannot block indefinitely.
        stream_set_timeout($socket, min($settings->getSocketTimeout(), $settings->getConnectTimeout()));

        if ($proxy !== null) {
            stream_set_blocking($socket, false);

            $this->performProxyTunnel($socket, $settings, $proxy);

            stream_set_blocking($socket, true);
        }

        // If TLS is enabled, we need to enable it on the already created stream.
        // Until now, we only created a normal TCP stream.
        if ($settings->shouldUseTls()) {
            // Since stream_socket_enable_crypto() communicates errors using error_get_last(),
            // we need to clear a potentially set error at this point to be sure the error we
            // retrieve in the error handling part is actually of this function call and not
            // from some unrelated code of the users application.
            error_clear_last();

            $this->logger->debug('Enabling TLS on the existing socket connection.');

            $enableEncryptionResult = @stream_socket_enable_crypto($socket, true, $settings->getTlsCryptoMethod());

            if ($enableEncryptionResult === false) {
                // At this point, PHP should have given us something like this:
                //    SSL operation failed with code 1. OpenSSL Error messages:
                //    error:1416F086:SSL routines:tls_process_server_certificate:certificate verify failed
                // We need to get our hands dirty and extract the OpenSSL error
                // from the PHP message, which luckily gives us a handy newline.
                $this->parseTlsErrorMessage(error_get_last(), $tlsErrorCode, $tlsErrorMessage);

                // Before returning an exception, we need to close the already opened socket.
                @fclose($socket);

                $this->logger->error(
                    message: 'Enabling TLS on the connection with the MQTT broker failed '
                        . '(code {errorCode}): {errorMessage}',
                    context: [
                        'errorMessage' => $tlsErrorMessage,
                        'errorCode' => $tlsErrorCode,
                    ]
                );

                throw new ConnectingToBrokerFailedException(
                    code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_TLS_ERROR,
                    error: sprintf('TLS error [%s]: %s', $tlsErrorCode, $tlsErrorMessage),
                    connectionErrorCode: $tlsErrorCode,
                    connectionErrorMessage: $tlsErrorMessage
                );
            }

            $this->logger->debug('TLS enabled successfully.');
        }

        stream_set_timeout($socket, $settings->getSocketTimeout());
        stream_set_blocking($socket, false);

        $this->logger->debug('Socket opened and ready to use.');
    }

    /**
     * Builds the stream URI used to connect to the broker.
     */
    private function buildConnectionString(): string
    {
        return $this->buildConnectionStringFor(host: $this->host, port: $this->port);
    }

    /**
     * Builds the stream URI used to connect to the given host and port.
     */
    private function buildConnectionStringFor(string $host, int $port): string
    {
        if ($this->isIpv6Host($host)) {
            $host = '[' . $host . ']';
        }

        return 'tcp://' . $host . ':' . $port;
    }

    /**
     * Builds the authority-form host:port value used in HTTP CONNECT requests.
     */
    private function buildAuthority(string $host, int $port): string
    {
        return $this->encodeAuthorityHost($host) . ':' . $port;
    }

    /**
     * Formats a host for an HTTP authority-form value or Host header.
     *
     * Unbracketed IPv6 literals are bracketed and scoped IPv6 zone identifiers are
     * percent-encoded according to RFC 6874. Hosts use raw socket-host syntax, so zone
     * identifiers are encoded exactly once here.
     */
    protected function encodeAuthorityHost(string $host): string
    {
        $unbracketed = $this->stripIpv6Brackets($host);
        if (!$this->isIpv6Host($unbracketed)) {
            return $host;
        }

        if (!str_contains($unbracketed, '%')) {
            return '[' . $unbracketed . ']';
        }

        [$address, $zone] = explode('%', $unbracketed, 2);

        return '[' . $address . '%25' . rawurlencode($zone) . ']';
    }

    /**
     * Returns the hostname used for TLS peer verification and SNI.
     */
    private function getTlsPeerName(): string
    {
        $host = $this->stripIpv6Brackets($this->host);

        if ($this->isIpv6Host($host) && str_contains($host, '%')) {
            [$host] = explode('%', $host, 2);
        }

        return $host;
    }

    /**
     * Removes surrounding brackets from a bracketed IPv6 literal.
     */
    private function stripIpv6Brackets(string $host): string
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return substr($host, 1, -1);
        }

        return $host;
    }

    /**
     * Determines whether a broker host is valid in a CONNECT or Host authority.
     */
    private function isValidAuthorityHost(string $host): bool
    {
        if ($host === '' || preg_match('/[\x00-\x20\x7f\/\\\\?#@]/', $host) === 1) {
            return false;
        }

        if ((str_contains($host, '[') || str_contains($host, ']'))
            && (!str_starts_with($host, '[') || !str_ends_with($host, ']'))
        ) {
            return false;
        }

        $unbracketed  = $this->stripIpv6Brackets($host);
        $wasBracketed = $unbracketed !== $host;
        $zone         = null;

        if (str_contains($unbracketed, '%')) {
            [$unbracketed, $zone] = explode('%', $unbracketed, 2);
            if ($zone === '' || preg_match('/^[A-Za-z0-9._~-]+$/', $zone) !== 1) {
                return false;
            }
        }

        if (str_contains($unbracketed, ':')) {
            $packedAddress = @inet_pton($unbracketed);
            if ($packedAddress === false || strlen($packedAddress) !== 16) {
                return false;
            }
        } elseif ($wasBracketed) {
            return false;
        }

        return $zone === null || str_contains($unbracketed, ':');
    }

    /**
     * Establishes an HTTP CONNECT tunnel through the configured proxy.
     *
     * @param resource $socket
     */
    private function performProxyTunnel($socket, ConnectionSettings $settings, ProxySettings $proxy): void
    {
        if (!$this->isValidAuthorityHost($this->host)) {
            $this->failProxyTunnel(
                $socket,
                'the broker host must not be empty or contain invalid IPv6/port syntax, whitespace, controls or URI delimiters.'
            );
        }

        if ($this->port < 1 || $this->port > 65_535) {
            $this->failProxyTunnel($socket, 'the broker port must be between 1 and 65535.');
        }

        $deadline  = $this->clock->monotonicNanoseconds() + max(1, $settings->getConnectTimeout()) * 1_000_000_000;
        $authority = $this->buildAuthority(host: $this->host, port: $this->port);

        $request = "CONNECT {$authority} HTTP/1.1\r\nHost: {$authority}\r\n";
        if ($proxy->username !== null) {
            $credentials = base64_encode($proxy->username . ':' . ($proxy->password ?? ''));
            $request    .= "Proxy-Authorization: Basic {$credentials}\r\n";
        }
        $request .= "\r\n";

        $this->writeProxyRequest($socket, $request, $deadline);
        $response = $this->readProxyResponse($socket, $deadline);
        $this->validateProxyResponse($socket, $response);
    }

    /**
     * Writes the full CONNECT request within the connection deadline.
     *
     * @param resource $socket
     */
    private function writeProxyRequest($socket, string $request, int $deadline): void
    {
        $length = strlen($request);
        $offset = 0;

        while ($offset < $length) {
            $remaining = $deadline - $this->clock->monotonicNanoseconds();
            if ($remaining <= 0) {
                $this->failProxyTunnel($socket, 'timed out while sending the CONNECT request.');
            }

            $read     = null;
            $write    = [$socket];
            $selected = $this->selectWithDeadline($read, $write, $deadline);

            if ($selected === false) {
                $this->failProxyTunnel($socket, 'waiting to send the CONNECT request failed.');
            }

            if ($selected === 0) {
                continue;
            }

            $written = @fwrite($socket, substr($request, $offset));
            if ($written === false) {
                $this->failProxyTunnel($socket, 'sending the CONNECT request failed.');
            }

            if ($written === 0) {
                continue;
            }

            $offset += $written;
        }
    }

    /**
     * Reads the CONNECT response headers without consuming tunneled broker bytes.
     *
     * @param resource $socket
     */
    private function readProxyResponse($socket, int $deadline): string
    {
        $response = '';

        while (!str_contains($response, "\r\n\r\n")) {
            $remaining = $deadline - $this->clock->monotonicNanoseconds();
            if ($remaining <= 0) {
                $this->failProxyTunnel($socket, 'timed out while waiting for the CONNECT response.');
            }

            $read     = [$socket];
            $write    = null;
            $selected = $this->selectWithDeadline($read, $write, $deadline);

            if ($selected === false) {
                $this->failProxyTunnel($socket, 'waiting for the CONNECT response failed.');
            }

            if ($selected === 0) {
                continue;
            }

            $byte = @fread($socket, 1);
            if ($byte === false) {
                $this->failProxyTunnel($socket, 'reading the CONNECT response failed.');
            }

            if ($byte === '') {
                if (feof($socket)) {
                    $this->failProxyTunnel($socket, 'proxy closed the connection before completing the CONNECT response.');
                }

                continue;
            }

            $response .= $byte;
            if (strlen($response) > self::PROXY_RESPONSE_MAX_BYTES) {
                $this->failProxyTunnel($socket, 'proxy response headers exceed the maximum size.');
            }
        }

        return $response;
    }

    /**
     * Waits for socket readiness until the absolute deadline, retrying interrupted selects.
     *
     * @param array<int, resource>|null $read
     * @param array<int, resource>|null $write
     */
    private function selectWithDeadline(?array &$read, ?array &$write, int $deadline): int|false
    {
        while (true) {
            $remaining = $deadline - $this->clock->monotonicNanoseconds();
            if ($remaining <= 0) {
                return 0;
            }

            $except = null;
            error_clear_last();
            $selected = @stream_select(
                $read,
                $write,
                $except,
                intdiv($remaining, 1_000_000_000),
                intdiv($remaining % 1_000_000_000, 1_000)
            );

            if ($selected !== false) {
                return $selected;
            }

            $error = error_get_last();
            if ($error !== null && str_contains($error['message'], 'Interrupted system call')) {
                continue;
            }

            return false;
        }
    }

    /**
     * Validates the proxy CONNECT response status line and headers.
     *
     * @param resource $socket
     */
    private function validateProxyResponse($socket, string $response): void
    {
        $headerEnd  = strpos($response, "\r\n\r\n");
        $headerText = substr($response, 0, $headerEnd);
        $lines      = explode("\r\n", $headerText);
        $statusLine = array_shift($lines);

        if (!is_string($statusLine)
            || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $statusLine) === 1
            || preg_match('/^HTTP\/1\.[01] (\d{3})(?:[ \t]+[^\x00-\x1F\x7F]*)?$/', $statusLine, $matches) !== 1
        ) {
            $this->failProxyTunnel($socket, 'malformed HTTP status line in the CONNECT response.');
        }

        $statusCode = (int) $matches[1];

        if ($statusCode === 407) {
            $this->failProxyTunnel($socket, 'proxy authentication failed (HTTP 407).');
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            $this->failProxyTunnel($socket, sprintf('proxy responded with HTTP status [%d].', $statusCode));
        }

        foreach ($lines as $line) {
            $separator = strpos($line, ':');
            if ($separator === false) {
                $this->failProxyTunnel($socket, 'malformed HTTP header in the CONNECT response.');
            }

            $name  = substr($line, 0, $separator);
            $value = substr($line, $separator + 1);
            if ($name === ''
                || preg_match('/^[!#$%&\'*+\-.^_`|~0-9A-Za-z]+$/', $name) !== 1
                || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) === 1
            ) {
                $this->failProxyTunnel($socket, 'malformed HTTP header in the CONNECT response.');
            }
        }
    }

    /**
     * Logs a proxy tunnel failure, closes the socket and throws a connection exception.
     *
     * @param resource $socket
     */
    private function failProxyTunnel($socket, string $message): never
    {
        if (is_resource($socket)) {
            @fclose($socket);
        }

        $this->logger->error(
            message: 'Establishing a connection to the MQTT broker through the proxy failed: {error}',
            context: ['error' => $message]
        );

        throw new ConnectingToBrokerFailedException(
            code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_PROXY_ERROR,
            error: 'Proxy error: ' . $message
        );
    }

    /**
     * Returns whether the given host is an unbracketed IPv6 literal, optionally with a zone identifier.
     */
    private function isIpv6Host(string $host): bool
    {
        if (str_contains($host, "\0")) {
            return false;
        }

        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return false;
        }

        if (str_contains($host, '%')) {
            [$host, $scope] = explode('%', $host, 2);

            if ($scope === '') {
                return false;
            }
        }

        $packedAddress = @inet_pton($host);

        return $packedAddress !== false && strlen($packedAddress) === 16;
    }

    /**
     * Internal parser for SSL-related PHP error messages.
     */
    private function parseTlsErrorMessage(?array $phpError, ?string &$tlsErrorCode = null, ?string &$tlsErrorMessage = null): void
    {
        if (!$phpError || !isset($phpError['message'])) {
            $tlsErrorCode    = "UNKNOWN:1";
            $tlsErrorMessage = "Unknown error";
            return;
        }

        if (!preg_match(pattern: '/:\n(?:error:([0-9A-Z]+):)?(.+)$/', subject: $phpError['message'], matches: $matches)) {
            $tlsErrorCode    = "UNKNOWN:2";
            $tlsErrorMessage = $phpError['message'];
            return;
        }

        if ($matches[1] == "") {
            $tlsErrorCode    = "UNKNOWN:3";
            $tlsErrorMessage = $matches[2];
            return;
        }

        $tlsErrorCode    = $matches[1];
        $tlsErrorMessage = $matches[2];
    }

    /**
     * {@inheritDoc}
     */
    public function write(string $data, ?int $length = null): int
    {
        if ($this->socket === null || !is_resource($this->socket)) {
            $this->logger->error('Sending data over the socket to the broker failed.');
            throw new DataTransferException(
                code: DataTransferException::EXCEPTION_TX_DATA,
                error: 'Sending data over the socket failed. Has it been closed?'
            );
        }

        $calculatedLength = strlen($data);
        $length           = min($length ?? $calculatedLength, $calculatedLength);

        $socketTimeout = $this->settings !== null ? $this->settings->getSocketTimeout() : 5;
        $deadline      = $this->clock->monotonicNanoseconds() + $socketTimeout * 1_000_000_000;

        $blocking = $this->settings !== null && $this->settings->shouldUseBlockingSocket();
        if ($blocking) {
            socket_set_blocking($this->socket, true);
        }

        try {
            $result = @fwrite($this->socket, $data, $length);
        } finally {
            if ($blocking) {
                socket_set_blocking($this->socket, false);
            }
        }

        // Finish short writes on the same connection, including QoS 0 publishes without a loop.
        $offset = (int) $result;
        while ($result !== false && $offset < $length) {
            $remaining = $deadline - $this->clock->monotonicNanoseconds();
            if ($remaining <= 0) {
                break;
            }

            $read  = $except = null;
            $write = [$this->socket];
            if (@stream_select($read, $write, $except, (int) ($remaining / 1_000_000_000), (int) ($remaining / 1_000) % 1_000_000) !== 1) {
                break;
            }

            $chunkSize = min(65536, $length - $offset);
            $result    = @fwrite($this->socket, substr($data, $offset, $chunkSize), $chunkSize);
            $offset   += (int) $result;
        }

        if ($result === false || $offset !== $length) {
            if ($offset > 0) {
                // Appending another packet to a truncated frame would corrupt the stream.
                $this->close();
            }

            $this->logger->error('Sending data over the socket to the broker failed.');
            throw new DataTransferException(
                code: DataTransferException::EXCEPTION_TX_DATA,
                error: 'Sending data over the socket failed. Has it been closed?'
            );
        }

        return $length;
    }

    /**
     * {@inheritDoc}
     */
    public function read(int $limit = 8192, bool $withoutBlocking = false, ?float $timeout = null): string
    {
        if ($this->socket === null || feof($this->socket)) {
            $this->close();
            $this->logger->error('The socket has been closed (by the broker) and reached EOF.');
            throw new DataTransferException(
                code: DataTransferException::EXCEPTION_RX_DATA,
                error: 'The socket has reached EOF which indicates it has been closed by the broker.'
            );
        }

        if ($withoutBlocking) {
            $result = fread($this->socket, $limit);

            if ($result === false) {
                $this->logger->error('Reading data from the socket of the broker failed.');
                throw new DataTransferException(
                    code: DataTransferException::EXCEPTION_RX_DATA,
                    error: self::READ_FAILURE_MESSAGE
                );
            }

            return $result;
        }

        $result        = '';
        $socketTimeout = $timeout ?? ($this->settings !== null ? $this->settings->getSocketTimeout() : 5);
        $deadline      = $this->clock->monotonicNanoseconds() + (int) max(0.0, $socketTimeout * 1_000_000_000);

        while (feof($this->socket) === false && strlen($result) < $limit) {
            $remainingBytes = $limit - strlen($result);
            $remainingNanos = $deadline - $this->clock->monotonicNanoseconds();

            if ($remainingNanos <= 0) {
                $this->logger->error('Reading data from the socket of the broker timed out.');
                throw new DataTransferException(
                    code: DataTransferException::EXCEPTION_RX_DATA,
                    error: 'Reading data from the socket timed out.'
                );
            }

            $read         = [$this->socket];
            $write        = $except = null;
            $seconds      = intdiv(num1: $remainingNanos, num2: 1_000_000_000);
            $microseconds = intdiv(num1: $remainingNanos % 1_000_000_000, num2: 1_000);

            $selected = @stream_select($read, $write, $except, $seconds, $microseconds);
            if ($selected === false) {
                $this->logger->error('Waiting for data from the socket of the broker failed.');
                throw new DataTransferException(
                    code: DataTransferException::EXCEPTION_RX_DATA,
                    error: self::READ_FAILURE_MESSAGE
                );
            }

            if ($selected === 0) {
                continue;
            }

            $receivedData = @fread($this->socket, $remainingBytes);
            if ($receivedData === false) {
                $this->logger->error('Reading data from the socket of the broker failed.');
                throw new DataTransferException(
                    code: DataTransferException::EXCEPTION_RX_DATA,
                    error: self::READ_FAILURE_MESSAGE
                );
            }

            if ($receivedData === '' && feof($this->socket)) {
                break;
            }

            $result .= $receivedData;
        }

        return $result;
    }

    /**
     * {@inheritDoc}
     */
    public function waitForReadable(int $microseconds): ?bool
    {
        if ($this->socket === null || !is_resource($this->socket)) {
            return null;
        }

        $read   = [$this->socket];
        $write  = null;
        $except = null;
        $result = @stream_select($read, $write, $except, intdiv($microseconds, 1000000), $microseconds % 1000000);

        if ($result === false) {
            return null;
        }

        return $result === 1;
    }

    /**
     * {@inheritDoc}
     */
    public function shutdownWrite(): void
    {
        if ($this->socket !== null && is_resource($this->socket)) {
            stream_socket_shutdown($this->socket, STREAM_SHUT_WR);
        }

        $this->socket = null;
    }

    /**
     * {@inheritDoc}
     */
    public function close(): void
    {
        if ($this->socket === null) {
            return;
        }

        if (is_resource($this->socket)) {
            if (@fclose($this->socket)) {
                $this->logger->debug('Successfully closed socket connection to the broker.');
            } else {
                $phpError = error_get_last();
                $this->logger->notice(message: 'Closing socket connection failed: {error}', context: [
                    'error' => $phpError ? $phpError['message'] : 'undefined',
                ]);
            }
        }

        $this->socket = null;
    }

    /**
     * {@inheritDoc}
     */
    public function isConnected(): bool
    {
        return $this->socket !== null && is_resource($this->socket);
    }
}
