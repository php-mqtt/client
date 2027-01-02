<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Transport;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Contracts\Clock;
use PhpMqtt\Client\Contracts\Transport;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\DataTransferException;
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
    private const READ_FAILURE_MESSAGE = 'Reading data from the socket failed. Has it been closed?';
    private const READ_CHUNK_SIZE      = 8192;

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
        $this->settings = $settings;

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

            $contextOptions['ssl'] = $tlsOptions;
        }

        $connectionString = $this->buildConnectionString();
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
                message: 'Establishing a connection with the broker using the connection string '
                    . '[{connectionString}] failed: {error}',
                context: [
                    'connectionString' => $connectionString,
                    'error' => $errorMessage,
                    'code' => $errorCode,
                ]
            );
            throw new ConnectingToBrokerFailedException(
                code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_SOCKET_ERROR,
                error: sprintf('Socket error [%d]: %s', $errorCode, $errorMessage),
                connectionErrorCode: (string) $errorCode,
                connectionErrorMessage: $errorMessage
            );
        }

        // Apply a bounded timeout before the TLS handshake as well, so a peer that
        // accepts TCP but stalls during TLS negotiation cannot block indefinitely.
        stream_set_timeout($socket, min($settings->getSocketTimeout(), $settings->getConnectTimeout()));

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

        $this->socket = $socket;
    }

    /**
     * Builds the stream URI used to connect to the broker.
     */
    private function buildConnectionString(): string
    {
        $host = $this->host;

        if ($this->isIpv6Host($host)) {
            $host = '[' . $host . ']';
        }

        return 'tcp://' . $host . ':' . $this->port;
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
            $readLength = $limit > self::READ_CHUNK_SIZE ? self::READ_CHUNK_SIZE : $limit;
            $result     = fread($this->socket, $readLength);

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
        $chunks        = null;
        $receivedBytes = 0;
        $socketTimeout = $timeout ?? ($this->settings !== null ? $this->settings->getSocketTimeout() : 5);
        $deadline      = $this->clock->monotonicNanoseconds() + (int) max(0.0, $socketTimeout * 1_000_000_000);

        while (feof($this->socket) === false && $receivedBytes < $limit) {
            $remainingBytes = $limit - $receivedBytes;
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

            if ($remainingBytes > self::READ_CHUNK_SIZE) {
                $remainingBytes = self::READ_CHUNK_SIZE;
            }

            $receivedData = @fread($this->socket, $remainingBytes);
            if ($receivedData === false) {
                $this->logger->error('Reading data from the socket of the broker failed.');
                throw new DataTransferException(
                    code: DataTransferException::EXCEPTION_RX_DATA,
                    error: self::READ_FAILURE_MESSAGE
                );
            }

            $receivedLength = strlen($receivedData);
            if ($receivedLength === 0) {
                if (feof($this->socket)) {
                    break;
                }

                continue;
            }

            if ($receivedBytes === 0) {
                $result = $receivedData;
            } else {
                if ($chunks === null) {
                    $chunks = [$result];
                }

                $chunks[] = $receivedData;
            }

            $receivedBytes += $receivedLength;
        }

        if ($chunks !== null) {
            return implode('', $chunks);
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
        if ($this->socket === null || !is_resource($this->socket)) {
            return;
        }

        if (@fclose($this->socket)) {
            $this->logger->debug('Successfully closed socket connection to the broker.');
        } else {
            $phpError = error_get_last();
            $this->logger->notice(message: 'Closing socket connection failed: {error}', context: [
                'error' => $phpError ? $phpError['message'] : 'undefined',
            ]);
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
