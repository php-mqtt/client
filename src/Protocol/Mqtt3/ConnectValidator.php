<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt3;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\ConfigurationInvalidException;
use PhpMqtt\Client\Mqtt3ProtocolVersion;

/**
 * Validates MQTT 3 CONNECT payload strings and credentials before any packet is built.
 *
 * The MQTT 3.1 specification keeps two legacy constraints that no longer exist in
 * MQTT 3.1.1: the client identifier is limited to 1..23 characters and the Will
 * Message must only contain 7-bit ASCII characters. MQTT 3.1.1 instead allows a
 * zero-length client identifier when Clean Session is set and treats the Will
 * Message as binary data.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt3
 */
final class ConnectValidator
{
    /**
     * Validates the CONNECT client identifier and connection settings for the given protocol version.
     *
     * @throws ConfigurationInvalidException If a CONNECT payload field violates the protocol rules.
     */
    public static function validate(
        string $clientId,
        ConnectionSettings $settings,
        Mqtt3ProtocolVersion $protocol,
        bool $useCleanSession
    ): void
    {
        try {
            self::assertClientId($clientId, $protocol, $useCleanSession);
            self::assertCredentials($settings);
            self::assertWill($settings, $protocol);
        } catch (\InvalidArgumentException $e) {
            throw new ConfigurationInvalidException($e->getMessage());
        }
    }

    /**
     * Validates the client identifier for the selected MQTT 3 protocol version.
     *
     * @throws \InvalidArgumentException If the client identifier is invalid.
     */
    private static function assertClientId(string $clientId, Mqtt3ProtocolVersion $protocol, bool $useCleanSession): void
    {
        if ($protocol === Mqtt3ProtocolVersion::MQTT_3_1) {
            Wire::assertUtf8String($clientId, 'client identifier', false);

            $characters = preg_match_all('/./us', $clientId);
            if ($characters === false || $characters > Wire::MQTT_3_1_MAX_CLIENT_ID_CHARACTERS) {
                throw new \InvalidArgumentException(sprintf(
                    'The MQTT 3.1 client identifier must be between 1 and %d characters long.',
                    Wire::MQTT_3_1_MAX_CLIENT_ID_CHARACTERS
                ));
            }

            return;
        }

        if ($clientId === '' && !$useCleanSession) {
            throw new \InvalidArgumentException(
                'A zero-length client identifier requires a clean session (MQTT-3.1.3-7).'
            );
        }

        Wire::assertUtf8String($clientId, 'client identifier', true);
    }

    /**
     * Validates the user name and password fields.
     *
     * @throws \InvalidArgumentException If the credentials are invalid.
     */
    private static function assertCredentials(ConnectionSettings $settings): void
    {
        $username = $settings->getUsername();
        $password = $settings->getPassword();

        if ($password !== null && $username === null) {
            throw new \InvalidArgumentException(
                'A password cannot be used without a user name (MQTT-3.1.2-22).'
            );
        }

        if ($username !== null) {
            Wire::assertUtf8String($username, 'user name', true);
        }

        if ($password !== null) {
            Wire::assertLengthPrefixedLength(strlen($password), 'password');
        }
    }

    /**
     * Validates the last will topic and message fields.
     *
     * @throws \InvalidArgumentException If the will fields are invalid.
     */
    private static function assertWill(ConnectionSettings $settings, Mqtt3ProtocolVersion $protocol): void
    {
        $willTopic = $settings->getLastWillTopic();

        if ($willTopic !== null) {
            Wire::assertTopicName($willTopic, 'last will topic');
        }

        $willMessage = $settings->getLastWillMessage();

        if ($willMessage === null) {
            return;
        }

        Wire::assertLengthPrefixedLength(strlen($willMessage), 'last will message');

        // MQTT 3.1 section 3.1.3: the Will Message is UTF-8 encoded in CONNECT but
        // published as raw bytes, so it must only consist of 7-bit ASCII characters.
        if ($protocol === Mqtt3ProtocolVersion::MQTT_3_1) {
            Wire::assertSevenBitAscii($willMessage, 'MQTT 3.1 last will message');
        }
    }
}
