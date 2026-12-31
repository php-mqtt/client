<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

/**
 * Internal helper for validating and formatting broker, proxy and TLS host values.
 *
 * Hosts use raw socket-host syntax: IPv6 literals may be bracketed and may contain a
 * raw zone identifier (for example `fe80::1%eth0`). Formatting for stream URIs, HTTP
 * authorities and TLS peer names is derived from this single representation.
 *
 * @internal This class is not part of the public API of the library and used internally only.
 * @package PhpMqtt\Client
 */
final class HostAddress
{
    /**
     * Determines whether the given host is valid in an endpoint, proxy or HTTP authority.
     */
    public static function isValid(string $host): bool
    {
        return self::validationError($host) === null;
    }

    /**
     * Returns a human-readable validation error for the given host, or null when it is valid.
     */
    public static function validationError(string $host): ?string
    {
        if ($host === '' || preg_match('/[\x00-\x20\x7f\/\\\\?#@]/', $host) === 1) {
            return 'must not be empty or contain whitespace, controls or URI delimiters.';
        }

        $hostForValidation = $host;
        $wasBracketed      = false;
        $hadZone           = false;

        if (str_contains($hostForValidation, '[') || str_contains($hostForValidation, ']')) {
            if (!str_starts_with($hostForValidation, '[')
                || !str_ends_with($hostForValidation, ']')
                || strlen($hostForValidation) <= 2
            ) {
                return 'contains malformed IPv6 brackets.';
            }

            $hostForValidation = substr($hostForValidation, 1, -1);
            $wasBracketed      = true;
        }

        if (str_contains($hostForValidation, '%')) {
            [$hostForValidation, $zone] = explode('%', $hostForValidation, 2);
            if ($zone === '' || preg_match('/^[A-Za-z0-9._~-]+$/', $zone) !== 1) {
                return 'contains an invalid IPv6 zone identifier.';
            }

            $hadZone = true;
        }

        if (str_contains($hostForValidation, ':')) {
            if (str_contains($hostForValidation, "\0")) {
                return 'contains invalid IPv6 or port syntax.';
            }

            $packedAddress = @inet_pton($hostForValidation);
            if ($packedAddress === false || strlen($packedAddress) !== 16) {
                return 'contains invalid IPv6 or port syntax.';
            }
        } elseif ($wasBracketed) {
            return 'contains malformed IPv6 brackets.';
        }

        if ($hadZone && !str_contains($hostForValidation, ':')) {
            return 'contains an IPv6 zone identifier without an IPv6 address.';
        }

        return null;
    }

    /**
     * Removes surrounding brackets from a bracketed IPv6 literal.
     */
    public static function stripIpv6Brackets(string $host): string
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return substr($host, 1, -1);
        }

        return $host;
    }

    /**
     * Returns whether the given host is an unbracketed IPv6 literal, optionally with a zone identifier.
     */
    public static function isIpv6Host(string $host): bool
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
     * Formats a host for an HTTP authority-form value or Host header.
     *
     * Unbracketed IPv6 literals are bracketed and scoped IPv6 zone identifiers are
     * percent-encoded according to RFC 6874. Hosts use raw socket-host syntax, so zone
     * identifiers are encoded exactly once here.
     */
    public static function encodeAuthorityHost(string $host): string
    {
        $unbracketed = self::stripIpv6Brackets($host);

        if (!self::isIpv6Host($unbracketed)) {
            return $host;
        }

        if (!str_contains($unbracketed, '%')) {
            return '[' . $unbracketed . ']';
        }

        [$address, $zone] = explode('%', $unbracketed, 2);

        return '[' . $address . '%25' . rawurlencode($zone) . ']';
    }
}
