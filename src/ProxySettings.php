<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

/**
 * Immutable settings for an HTTP CONNECT proxy used to tunnel the broker connection.
 *
 * The proxy is contacted over plain TCP. TLS to the broker is negotiated through the
 * resulting tunnel when {@see ConnectionSettings::shouldUseTls()} is enabled.
 * TLS-to-proxy connections (HTTPS proxies) are intentionally unsupported, because combining them
 * with end-to-end broker TLS would require nested TLS, which PHP's stream layer does not support.
 *
 * @package PhpMqtt\Client
 */
final class ProxySettings
{
    /**
     * Creates new proxy settings.
     */
    public function __construct(
        public readonly string $host,
        public readonly int $port,
        public readonly ?string $username = null,
        public readonly ?string $password = null,
    )
    {
        if ($this->host === '' || preg_match('/[\x00-\x20\x7f\/\\\\?#@]/', $this->host) === 1) {
            throw new \InvalidArgumentException(
                message: 'The proxy host must not be empty or contain whitespace, controls or URI delimiters.'
            );
        }

        $hostForValidation = $this->host;
        $wasBracketed      = false;
        $hadZone           = false;
        if (str_contains($hostForValidation, '[') || str_contains($hostForValidation, ']')) {
            if (!str_starts_with($hostForValidation, '[') || !str_ends_with($hostForValidation, ']') || strlen($hostForValidation) <= 2) {
                throw new \InvalidArgumentException(message: 'The proxy host contains malformed IPv6 brackets.');
            }

            $hostForValidation = substr($hostForValidation, 1, -1);
            $wasBracketed      = true;
        }

        if (str_contains($hostForValidation, '%')) {
            [$hostForValidation, $zone] = explode('%', $hostForValidation, 2);
            if ($zone === '' || preg_match('/^[A-Za-z0-9._~-]+$/', $zone) !== 1) {
                throw new \InvalidArgumentException(message: 'The proxy host contains an invalid IPv6 zone identifier.');
            }

            $hadZone = true;
        }

        if (str_contains($hostForValidation, ':')) {
            $packedAddress = @inet_pton($hostForValidation);
            if ($packedAddress === false || strlen($packedAddress) !== 16) {
                throw new \InvalidArgumentException(message: 'The proxy host contains invalid IPv6 or port syntax.');
            }
        } elseif ($wasBracketed) {
            throw new \InvalidArgumentException(message: 'The proxy host contains malformed IPv6 brackets.');
        }

        if ($hadZone && !str_contains($hostForValidation, ':')) {
            throw new \InvalidArgumentException(message: 'The proxy host contains an IPv6 zone identifier without an IPv6 address.');
        }

        if ($this->port < 1 || $this->port > 65_535) {
            throw new \InvalidArgumentException(message: 'The proxy port must be between 1 and 65535.');
        }

        if ($this->username !== null && self::isInvalidUsername($this->username)) {
            throw new \InvalidArgumentException(
                message: 'The proxy username must not be empty, contain a colon or contain control characters.'
            );
        }

        if ($this->password !== null && preg_match('/[\x00-\x1F\x7F]/', $this->password) === 1) {
            throw new \InvalidArgumentException(message: 'The proxy password must not contain control characters.');
        }

        if ($this->password !== null && $this->username === null) {
            throw new \InvalidArgumentException(message: 'A proxy password requires a proxy username.');
        }
    }

    /**
     * Determines whether a proxy username contains invalid characters.
     */
    private static function isInvalidUsername(string $username): bool
    {
        return $username === ''
            || str_contains($username, ':')
            || preg_match('/[\x00-\x1F\x7F]/', $username) === 1;
    }
}
