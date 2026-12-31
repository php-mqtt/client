<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

/**
 * Immutable settings for an HTTP CONNECT proxy used to tunnel the broker connection.
 *
 * The proxy is contacted over plain TCP. TLS to the broker is negotiated through the
 * resulting tunnel when the endpoint uses TLS ({@see Endpoint::isTls()}).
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
        $hostError = HostAddress::validationError($this->host);
        if ($hostError !== null) {
            throw new \InvalidArgumentException(message: 'The proxy host ' . $hostError);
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
