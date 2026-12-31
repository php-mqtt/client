<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

use InvalidArgumentException;
use PhpMqtt\Client\Exceptions\ConfigurationInvalidException;

/**
 * Immutable TLS settings attached to a TLS or secure WebSocket {@see Endpoint}.
 *
 * TLS is enabled only by the endpoint scheme, so these settings cannot be combined
 * with a plaintext scheme.
 *
 * @package PhpMqtt\Client
 */
final class TlsSettings
{
    public const DEFAULT_CRYPTO_METHOD = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;

    /**
     * Creates new TLS settings.
     *
     * Structural contradictions are rejected immediately. Filesystem checks for certificate
     * and key files run in {@see validateForConnection()} when the client connects.
     */
    public function __construct(
        public readonly bool $verifyPeer = true,
        public readonly bool $verifyPeerName = true,
        public readonly bool $allowSelfSigned = false,
        public readonly ?string $certificateAuthorityFile = null,
        public readonly ?string $certificateAuthorityPath = null,
        public readonly ?string $clientCertificateFile = null,
        public readonly ?string $clientCertificateKeyFile = null,
        public readonly ?string $clientCertificateKeyPassphrase = null,
        public readonly ?string $alpn = null,
        public readonly int $cryptoMethod = self::DEFAULT_CRYPTO_METHOD,
        public readonly ?string $peerName = null,
    )
    {
        if ($this->clientCertificateKeyFile !== null && $this->clientCertificateFile === null) {
            throw new InvalidArgumentException('Using a client certificate key file without a client certificate file does not work.');
        }

        if ($this->clientCertificateKeyPassphrase !== null && $this->clientCertificateKeyFile === null) {
            throw new InvalidArgumentException('Using a client certificate key passphrase without key file does not work.');
        }

        if ($this->alpn !== null && trim($this->alpn) === '') {
            throw new InvalidArgumentException('The TLS ALPN must not be empty or consist of whitespace only.');
        }

        if ($this->cryptoMethod <= 0) {
            throw new InvalidArgumentException('The TLS crypto method must be a positive integer.');
        }

        if ($this->peerName !== null && !self::isValidPeerName($this->peerName)) {
            throw new InvalidArgumentException(
                'The TLS peer name must be a non-empty hostname or bare IPv4/IPv6 literal '
                . 'without whitespace, controls, brackets, zones or URI delimiters.'
            );
        }
    }

    /**
     * Determines whether the peer certificate is verified.
     *
     * A configured certificate authority file or path implies peer verification,
     * matching the transport behavior since v3.
     */
    public function shouldVerifyPeer(): bool
    {
        return $this->verifyPeer
            || $this->certificateAuthorityFile !== null
            || $this->certificateAuthorityPath !== null;
    }

    /**
     * Validates certificate and key files before a connection is established.
     *
     * @throws ConfigurationInvalidException
     */
    public function validateForConnection(): void
    {
        if ($this->certificateAuthorityFile !== null && !is_file($this->certificateAuthorityFile)) {
            throw new ConfigurationInvalidException('The Certificate Authority file setting must contain the path to a regular file.');
        }

        if ($this->certificateAuthorityPath !== null && !is_dir($this->certificateAuthorityPath)) {
            throw new ConfigurationInvalidException('The Certificate Authority path setting must contain the path to a directory.');
        }

        if ($this->clientCertificateFile !== null && !is_file($this->clientCertificateFile)) {
            throw new ConfigurationInvalidException('The client certificate file setting must contain the path to a regular file.');
        }

        if ($this->clientCertificateKeyFile !== null && !is_file($this->clientCertificateKeyFile)) {
            throw new ConfigurationInvalidException('The client certificate key file setting must contain the path to a regular file.');
        }
    }

    /**
     * Determines whether the given peer name is a non-empty hostname or bare IPv4/IPv6 literal.
     */
    private static function isValidPeerName(string $peerName): bool
    {
        if ($peerName === '' || strlen($peerName) > 253) {
            return false;
        }

        if (preg_match('/[\x00-\x20\x7f\/\\\\?#@\[\]%]/', $peerName) === 1) {
            return false;
        }

        if (str_contains($peerName, ':')) {
            $packedAddress = @inet_pton($peerName);

            return $packedAddress !== false && strlen($packedAddress) === 16;
        }

        if (preg_match('/^[0-9.]+$/', $peerName) === 1) {
            $packedAddress = @inet_pton($peerName);

            return $packedAddress !== false && strlen($packedAddress) === 4;
        }

        foreach (explode('.', $peerName) as $label) {
            if ($label === ''
                || strlen($label) > 63
                || preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?$/', $label) !== 1
            ) {
                return false;
            }
        }

        return true;
    }
}
