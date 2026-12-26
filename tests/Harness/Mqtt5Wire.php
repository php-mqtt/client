<?php

declare(strict_types=1);

namespace Tests\Harness;

use InvalidArgumentException;

/**
 * Independent MQTT 5 wire helpers for tests.
 *
 * This class deliberately does not use the production packet codec. It provides
 * minimal, spec-shaped encoders and decoders so that golden vectors, scripted peer
 * responses and broker smoke tests stay independent of the implementation under test.
 *
 * @package Tests\Harness
 */
final class Mqtt5Wire // NOSONAR
{
    public const CONNECT     = 1;
    public const CONNACK     = 2;
    public const PUBLISH     = 3;
    public const PUBACK      = 4;
    public const PUBREC      = 5;
    public const PUBREL      = 6;
    public const PUBCOMP     = 7;
    public const SUBSCRIBE   = 8;
    public const SUBACK      = 9;
    public const UNSUBSCRIBE = 10;
    public const UNSUBACK    = 11;
    public const PINGREQ     = 12;
    public const PINGRESP    = 13;
    public const DISCONNECT  = 14;
    public const AUTH        = 15;

    /**
     * Property name to [identifier, wire type] mapping.
     *
     * @var array<string, array{0: int, 1: string}>
     */
    private const PROPERTIES = [
        'payloadFormatIndicator'          => [0x01, 'byte'],
        'messageExpiryInterval'           => [0x02, 'fourByte'],
        'contentType'                     => [0x03, 'string'],
        'responseTopic'                   => [0x08, 'string'],
        'correlationData'                 => [0x09, 'binary'],
        'subscriptionIdentifier'          => [0x0B, 'varint'],
        'sessionExpiryInterval'           => [0x11, 'fourByte'],
        'assignedClientIdentifier'        => [0x12, 'string'],
        'serverKeepAlive'                 => [0x13, 'twoByte'],
        'authenticationMethod'            => [0x15, 'string'],
        'authenticationData'              => [0x16, 'binary'],
        'requestProblemInformation'       => [0x17, 'byte'],
        'willDelayInterval'               => [0x18, 'fourByte'],
        'requestResponseInformation'      => [0x19, 'byte'],
        'responseInformation'             => [0x1A, 'string'],
        'serverReference'                 => [0x1C, 'string'],
        'reasonString'                    => [0x1F, 'string'],
        'receiveMaximum'                  => [0x21, 'twoByte'],
        'topicAliasMaximum'               => [0x22, 'twoByte'],
        'topicAlias'                      => [0x23, 'twoByte'],
        'maximumQos'                      => [0x24, 'byte'],
        'retainAvailable'                 => [0x25, 'byte'],
        'userProperty'                    => [0x26, 'stringPair'],
        'maximumPacketSize'               => [0x27, 'fourByte'],
        'wildcardSubscriptionAvailable'   => [0x28, 'byte'],
        'subscriptionIdentifierAvailable' => [0x29, 'byte'],
        'sharedSubscriptionAvailable'     => [0x2A, 'byte'],
    ];

    /**
     * Property identifier to [name, wire type] mapping.
     *
     * @var array<int, array{0: string, 1: string}>
     */
    private const PROPERTIES_BY_ID = [
        0x01 => ['payloadFormatIndicator', 'byte'],
        0x02 => ['messageExpiryInterval', 'fourByte'],
        0x03 => ['contentType', 'string'],
        0x08 => ['responseTopic', 'string'],
        0x09 => ['correlationData', 'binary'],
        0x0B => ['subscriptionIdentifier', 'varint'],
        0x11 => ['sessionExpiryInterval', 'fourByte'],
        0x12 => ['assignedClientIdentifier', 'string'],
        0x13 => ['serverKeepAlive', 'twoByte'],
        0x15 => ['authenticationMethod', 'string'],
        0x16 => ['authenticationData', 'binary'],
        0x17 => ['requestProblemInformation', 'byte'],
        0x18 => ['willDelayInterval', 'fourByte'],
        0x19 => ['requestResponseInformation', 'byte'],
        0x1A => ['responseInformation', 'string'],
        0x1C => ['serverReference', 'string'],
        0x1F => ['reasonString', 'string'],
        0x21 => ['receiveMaximum', 'twoByte'],
        0x22 => ['topicAliasMaximum', 'twoByte'],
        0x23 => ['topicAlias', 'twoByte'],
        0x24 => ['maximumQos', 'byte'],
        0x25 => ['retainAvailable', 'byte'],
        0x26 => ['userProperty', 'stringPair'],
        0x27 => ['maximumPacketSize', 'fourByte'],
        0x28 => ['wildcardSubscriptionAvailable', 'byte'],
        0x29 => ['subscriptionIdentifierAvailable', 'byte'],
        0x2A => ['sharedSubscriptionAvailable', 'byte'],
    ];

    /**
     * Encodes an MQTT 5 variable byte integer.
     */
    public static function encodeVariableByteInteger(int $value): string
    {
        if ($value < 0 || $value > 268435455) {
            throw new InvalidArgumentException(sprintf('Variable byte integer out of range: %d.', $value));
        }

        $encoded = '';

        do {
            $byte  = $value % 128;
            $value = intdiv($value, 128);

            if ($value > 0) {
                $byte |= 0x80;
            }

            $encoded .= chr($byte);
        } while ($value > 0);

        return $encoded;
    }

    /**
     * Decodes an MQTT 5 variable byte integer at the given offset.
     */
    public static function decodeVariableByteInteger(string $data, int &$offset = 0): int
    {
        $value      = 0;
        $multiplier = 1;
        $bytes      = 0;

        do {
            if ($offset >= strlen($data)) {
                throw new InvalidArgumentException('Truncated variable byte integer.');
            }

            $byte        = ord($data[$offset++]);
            $value      += ($byte & 0x7F) * $multiplier;
            $multiplier *= 128;
            $bytes++;

            if ($bytes > 4) {
                throw new InvalidArgumentException('Malformed variable byte integer: more than four bytes.');
            }
        } while (($byte & 0x80) !== 0);

        return $value;
    }

    /**
     * Encodes a two-byte integer.
     */
    public static function encodeTwoByteInteger(int $value): string
    {
        return pack('n', $value & 0xFFFF);
    }

    /**
     * Encodes a four-byte integer.
     */
    public static function encodeFourByteInteger(int $value): string
    {
        return pack('N', $value & 0xFFFFFFFF);
    }

    /**
     * Encodes a UTF-8 string with its two-byte length prefix.
     */
    public static function encodeString(string $value): string
    {
        return pack('n', strlen($value)) . $value;
    }

    /**
     * Encodes binary data with its two-byte length prefix.
     */
    public static function encodeBinary(string $value): string
    {
        return pack('n', strlen($value)) . $value;
    }

    /**
     * Encodes an MQTT 5 property section including its variable byte length prefix.
     *
     * @param array<string, mixed> $properties
     */
    public static function encodeProperties(array $properties): string
    {
        $encoded = '';

        foreach ($properties as $name => $value) {
            if (!isset(self::PROPERTIES[$name])) {
                throw new InvalidArgumentException(sprintf('Unknown MQTT 5 property [%s].', $name));
            }

            [$identifier, $type] = self::PROPERTIES[$name];

            if ($name === 'userProperty') {
                foreach (self::normalizeUserProperties($value) as [$key, $val]) {
                    $encoded .= chr($identifier) . self::encodeString($key) . self::encodeString($val);
                }

                continue;
            }

            if ($name === 'subscriptionIdentifier') {
                foreach (is_array($value) ? $value : [$value] as $identifierValue) {
                    $encoded .= chr($identifier) . self::encodeVariableByteInteger((int) $identifierValue);
                }

                continue;
            }

            $encoded .= chr($identifier) . self::encodePropertyValue($type, $value);
        }

        return self::encodeVariableByteInteger(strlen($encoded)) . $encoded;
    }

    /**
     * Decodes an MQTT 5 property section at the given offset.
     *
     * Scalar properties are returned by name, user properties as a list of
     * [key, value] pairs and subscription identifiers as a list of integers.
     *
     * @return array<string, mixed>
     */
    public static function decodeProperties(string $data, int &$offset = 0): array
    {
        $length = self::decodeVariableByteInteger($data, $offset);
        $end    = $offset + $length;

        if ($end > strlen($data)) {
            throw new InvalidArgumentException('Property section exceeds available data.');
        }

        $properties = [];

        while ($offset < $end) {
            $identifier = ord($data[$offset++]);

            if (!isset(self::PROPERTIES_BY_ID[$identifier])) {
                throw new InvalidArgumentException(sprintf('Unknown MQTT 5 property identifier: 0x%02X.', $identifier));
            }

            [$name, $type] = self::PROPERTIES_BY_ID[$identifier];

            if ($type === 'stringPair') {
                $key                          = self::readString($data, $offset);
                $value                        = self::readString($data, $offset);
                $properties['userProperty'][] = [$key, $value];

                continue;
            }

            $value = self::decodePropertyValue($type, $data, $offset);

            if ($name === 'subscriptionIdentifier') {
                $properties[$name][] = $value;
            } else {
                $properties[$name] = $value;
            }
        }

        if ($offset !== $end) {
            throw new InvalidArgumentException('Property section length mismatch.');
        }

        return $properties;
    }

    /**
     * Builds the subscription options byte for a SUBSCRIBE packet.
     */
    public static function subscriptionOptions(
        int $qos = 0,
        bool $noLocal = false,
        bool $retainAsPublished = false,
        int $retainHandling = 0,
    ): int {
        return ($qos & 0x03)
            | ($noLocal ? 0x04 : 0)
            | ($retainAsPublished ? 0x08 : 0)
            | (($retainHandling & 0x03) << 4);
    }

    /**
     * Builds a CONNECT packet.
     *
     * @param array<string, mixed> $properties
     * @param array{topic: string, payload: string, qos?: int, retain?: bool, properties?: array<string, mixed>}|null $will
     */
    public static function connect(
        string $clientId,
        bool $cleanStart = true,
        int $keepAlive = 60,
        array $properties = [],
        ?array $will = null,
        ?string $username = null,
        ?string $password = null,
    ): string {
        $flags = $cleanStart ? 0x02 : 0x00;

        if ($will !== null) {
            $flags |= 0x04;
            $flags |= (($will['qos'] ?? 0) & 0x03) << 3;

            if ($will['retain'] ?? false) {
                $flags |= 0x20;
            }
        }

        if ($username !== null) {
            $flags |= 0x80;
        }

        if ($password !== null) {
            $flags |= 0x40;
        }

        $body = self::encodeString('MQTT')
            . chr(5)
            . chr($flags)
            . self::encodeTwoByteInteger($keepAlive)
            . self::encodeProperties($properties)
            . self::encodeString($clientId);

        if ($will !== null) {
            $body .= self::encodeProperties($will['properties'] ?? [])
                . self::encodeString($will['topic'])
                . self::encodeBinary($will['payload']);
        }

        if ($username !== null) {
            $body .= self::encodeString($username);
        }

        if ($password !== null) {
            $body .= self::encodeBinary($password);
        }

        return self::packet(self::CONNECT, 0x00, $body);
    }

    /**
     * Builds a CONNACK packet.
     *
     * @param array<string, mixed> $properties
     */
    public static function connack(bool $sessionPresent = false, int $reasonCode = 0, array $properties = []): string
    {
        $body = chr($sessionPresent ? 0x01 : 0x00)
            . chr($reasonCode & 0xFF)
            . self::encodeProperties($properties);

        return self::packet(self::CONNACK, 0x00, $body);
    }

    /**
     * Builds a PUBLISH packet.
     *
     * @param array<string, mixed> $properties
     */
    public static function publish(
        string $topic,
        string $payload,
        int $qos = 0,
        bool $retain = false,
        bool $dup = false,
        ?int $packetId = null,
        array $properties = [],
    ): string {
        if ($qos < 0 || $qos > 2) {
            throw new InvalidArgumentException(sprintf('Invalid QoS level: %d.', $qos));
        }

        if ($qos > 0 && $packetId === null) {
            throw new InvalidArgumentException('A packet identifier is required for QoS 1 and QoS 2 PUBLISH packets.');
        }

        $flags = ($dup ? 0x08 : 0x00) | ($qos << 1) | ($retain ? 0x01 : 0x00);

        $body = self::encodeString($topic);

        if ($qos > 0) {
            $body .= self::encodeTwoByteInteger((int) $packetId);
        }

        $body .= self::encodeProperties($properties) . $payload;

        return self::packet(self::PUBLISH, $flags, $body);
    }

    /**
     * Builds a PUBACK packet.
     *
     * @param array<string, mixed> $properties
     */
    public static function puback(int $packetId, int $reasonCode = 0, array $properties = [], bool $forceFull = false): string
    {
        return self::acknowledgement(self::PUBACK, 0x00, $packetId, $reasonCode, $properties, $forceFull);
    }

    /**
     * Builds a PUBREC packet.
     *
     * @param array<string, mixed> $properties
     */
    public static function pubrec(int $packetId, int $reasonCode = 0, array $properties = [], bool $forceFull = false): string
    {
        return self::acknowledgement(self::PUBREC, 0x00, $packetId, $reasonCode, $properties, $forceFull);
    }

    /**
     * Builds a PUBREL packet.
     *
     * @param array<string, mixed> $properties
     */
    public static function pubrel(int $packetId, int $reasonCode = 0, array $properties = [], bool $forceFull = false): string
    {
        return self::acknowledgement(self::PUBREL, 0x02, $packetId, $reasonCode, $properties, $forceFull);
    }

    /**
     * Builds a PUBCOMP packet.
     *
     * @param array<string, mixed> $properties
     */
    public static function pubcomp(int $packetId, int $reasonCode = 0, array $properties = [], bool $forceFull = false): string
    {
        return self::acknowledgement(self::PUBCOMP, 0x00, $packetId, $reasonCode, $properties, $forceFull);
    }

    /**
     * Builds a SUBSCRIBE packet.
     *
     * @param array<int, array{0: string, 1: int}> $subscriptions List of [topic filter, options byte] pairs.
     * @param array<string, mixed>                 $properties
     */
    public static function subscribe(int $packetId, array $subscriptions, array $properties = []): string
    {
        $body = self::encodeTwoByteInteger($packetId) . self::encodeProperties($properties);

        foreach ($subscriptions as [$filter, $options]) {
            $body .= self::encodeString($filter) . chr($options & 0xFF);
        }

        return self::packet(self::SUBSCRIBE, 0x02, $body);
    }

    /**
     * Builds a SUBACK packet.
     *
     * @param int[]                $reasonCodes
     * @param array<string, mixed> $properties
     */
    public static function suback(int $packetId, array $reasonCodes, array $properties = []): string
    {
        $body = self::encodeTwoByteInteger($packetId) . self::encodeProperties($properties);

        foreach ($reasonCodes as $reasonCode) {
            $body .= chr($reasonCode & 0xFF);
        }

        return self::packet(self::SUBACK, 0x00, $body);
    }

    /**
     * Builds an UNSUBSCRIBE packet.
     *
     * @param string[]             $filters
     * @param array<string, mixed> $properties
     */
    public static function unsubscribe(int $packetId, array $filters, array $properties = []): string
    {
        $body = self::encodeTwoByteInteger($packetId) . self::encodeProperties($properties);

        foreach ($filters as $filter) {
            $body .= self::encodeString($filter);
        }

        return self::packet(self::UNSUBSCRIBE, 0x02, $body);
    }

    /**
     * Builds an UNSUBACK packet.
     *
     * @param int[]                $reasonCodes
     * @param array<string, mixed> $properties
     */
    public static function unsuback(int $packetId, array $reasonCodes, array $properties = []): string
    {
        $body = self::encodeTwoByteInteger($packetId) . self::encodeProperties($properties);

        foreach ($reasonCodes as $reasonCode) {
            $body .= chr($reasonCode & 0xFF);
        }

        return self::packet(self::UNSUBACK, 0x00, $body);
    }

    /**
     * Builds a PINGREQ packet.
     */
    public static function pingreq(): string
    {
        return self::packet(self::PINGREQ, 0x00, '');
    }

    /**
     * Builds a PINGRESP packet.
     */
    public static function pingresp(): string
    {
        return self::packet(self::PINGRESP, 0x00, '');
    }

    /**
     * Builds a DISCONNECT packet.
     *
     * @param array<string, mixed> $properties
     */
    public static function disconnect(int $reasonCode = 0, array $properties = [], bool $forceFull = false): string
    {
        if (!$forceFull && $reasonCode === 0 && $properties === []) {
            return self::packet(self::DISCONNECT, 0x00, '');
        }

        $body = chr($reasonCode & 0xFF);

        if ($properties !== [] || $forceFull) {
            $body .= self::encodeProperties($properties);
        }

        return self::packet(self::DISCONNECT, 0x00, $body);
    }

    /**
     * Builds an AUTH packet.
     *
     * @param array<string, mixed> $properties
     */
    public static function auth(int $reasonCode = 0, array $properties = [], bool $forceFull = false): string
    {
        if (!$forceFull && $reasonCode === 0 && $properties === []) {
            return self::packet(self::AUTH, 0x00, '');
        }

        $body = chr($reasonCode & 0xFF);

        if ($properties !== [] || $forceFull) {
            $body .= self::encodeProperties($properties);
        }

        return self::packet(self::AUTH, 0x00, $body);
    }

    /**
     * Splits a byte stream into as many complete packets as possible.
     *
     * @return array{packets: array<int, array{type: int, flags: int, body: string, raw: string, remainingLength: int}>, remainder: string}
     */
    public static function parsePackets(string $buffer): array
    {
        $packets = [];
        $offset  = 0;
        $length  = strlen($buffer);

        while ($offset < $length) {
            $start = $offset;
            $first = ord($buffer[$offset++]);
            $type  = $first >> 4;
            $flags = $first & 0x0F;

            $remaining  = 0;
            $multiplier = 1;
            $bytes      = 0;
            $complete   = false;

            while ($offset < $length) {
                $byte        = ord($buffer[$offset++]);
                $remaining  += ($byte & 0x7F) * $multiplier;
                $multiplier *= 128;
                $bytes++;

                if ($bytes > 4) {
                    throw new InvalidArgumentException('Malformed remaining length: more than four bytes.');
                }

                if (($byte & 0x80) === 0) {
                    $complete = true;

                    break;
                }
            }

            if (!$complete || $offset + $remaining > $length) {
                $offset = $start;

                break;
            }

            $body = substr($buffer, $offset, $remaining);
            $raw  = substr($buffer, $start, ($offset - $start) + $remaining);

            $offset += $remaining;

            $packets[] = [
                'type'            => $type,
                'flags'           => $flags,
                'body'            => $body,
                'raw'             => $raw,
                'remainingLength' => $remaining,
            ];
        }

        return [
            'packets'   => $packets,
            'remainder' => substr($buffer, $offset),
        ];
    }

    /**
     * Parses exactly one complete packet.
     *
     * @return array{type: int, flags: int, body: string, raw: string, remainingLength: int}
     */
    public static function parsePacket(string $raw): array
    {
        $result = self::parsePackets($raw);

        if (count($result['packets']) !== 1 || $result['remainder'] !== '') {
            throw new InvalidArgumentException('Expected exactly one complete MQTT 5 packet.');
        }

        return $result['packets'][0];
    }

    /**
     * Decodes any supported MQTT 5 packet into a structured array.
     *
     * @return array<string, mixed>
     */
    public static function decodePacket(string $raw): array
    {
        $packet = self::parsePacket($raw);

        switch ($packet['type']) {
            case self::CONNECT:
                return self::decodeConnect($raw);
            case self::CONNACK:
                return self::decodeConnack($raw);
            case self::PUBLISH:
                return self::decodePublish($raw);
            case self::PUBACK:
            case self::PUBREC:
            case self::PUBREL:
            case self::PUBCOMP:
                return self::decodeAck($raw);
            case self::SUBSCRIBE:
                return self::decodeSubscribe($raw);
            case self::SUBACK:
                return self::decodeSuback($raw);
            case self::UNSUBSCRIBE:
                return self::decodeUnsubscribe($raw);
            case self::UNSUBACK:
                return self::decodeUnsuback($raw);
            case self::DISCONNECT:
                return self::decodeDisconnect($raw);
            case self::AUTH:
                return self::decodeAuth($raw);
            default:
                return ['type' => $packet['type'], 'flags' => $packet['flags']];
        }
    }

    /**
     * Decodes a CONNECT packet.
     *
     * @return array<string, mixed>
     */
    public static function decodeConnect(string $raw): array
    {
        $packet = self::expectType($raw, self::CONNECT);
        $body   = $packet['body'];
        $offset = 0;

        $protocolName  = self::readString($body, $offset);
        $protocolLevel = self::readByte($body, $offset);
        $flags         = self::readByte($body, $offset);
        $keepAlive     = self::readTwoByteInteger($body, $offset);
        $properties    = self::decodeProperties($body, $offset);
        $clientId      = self::readString($body, $offset);

        $will = null;

        if (($flags & 0x04) !== 0) {
            $will = [
                'properties' => self::decodeProperties($body, $offset),
                'topic'      => self::readString($body, $offset),
                'payload'    => self::readBinary($body, $offset),
                'qos'        => ($flags >> 3) & 0x03,
                'retain'     => ($flags & 0x20) !== 0,
            ];
        }

        $username = ($flags & 0x80) !== 0 ? self::readString($body, $offset) : null;
        $password = ($flags & 0x40) !== 0 ? self::readBinary($body, $offset) : null;

        return [
            'type'          => self::CONNECT,
            'flags'         => $packet['flags'],
            'protocolName'  => $protocolName,
            'protocolLevel' => $protocolLevel,
            'cleanStart'    => ($flags & 0x02) !== 0,
            'willFlag'      => ($flags & 0x04) !== 0,
            'willQos'       => ($flags >> 3) & 0x03,
            'willRetain'    => ($flags & 0x20) !== 0,
            'passwordFlag'  => ($flags & 0x40) !== 0,
            'usernameFlag'  => ($flags & 0x80) !== 0,
            'keepAlive'     => $keepAlive,
            'properties'    => $properties,
            'clientId'      => $clientId,
            'will'          => $will,
            'username'      => $username,
            'password'      => $password,
        ];
    }

    /**
     * Decodes a CONNACK packet.
     *
     * @return array<string, mixed>
     */
    public static function decodeConnack(string $raw): array
    {
        $packet = self::expectType($raw, self::CONNACK);
        $body   = $packet['body'];
        $offset = 0;

        $acknowledgeFlags = self::readByte($body, $offset);
        $reasonCode       = self::readByte($body, $offset);
        $properties       = self::decodeProperties($body, $offset);

        return [
            'type'           => self::CONNACK,
            'flags'          => $packet['flags'],
            'sessionPresent' => ($acknowledgeFlags & 0x01) !== 0,
            'reasonCode'     => $reasonCode,
            'properties'     => $properties,
        ];
    }

    /**
     * Decodes a PUBLISH packet.
     *
     * @return array<string, mixed>
     */
    public static function decodePublish(string $raw): array
    {
        $packet = self::expectType($raw, self::PUBLISH);
        $body   = $packet['body'];
        $offset = 0;

        $dup   = ($packet['flags'] & 0x08) !== 0;
        $qos   = ($packet['flags'] >> 1) & 0x03;
        $retain = ($packet['flags'] & 0x01) !== 0;

        $topic    = self::readString($body, $offset);
        $packetId = $qos > 0 ? self::readTwoByteInteger($body, $offset) : null;
        $properties = self::decodeProperties($body, $offset);
        $payload    = substr($body, $offset);

        return [
            'type'       => self::PUBLISH,
            'flags'      => $packet['flags'],
            'dup'        => $dup,
            'qos'        => $qos,
            'retain'     => $retain,
            'topic'      => $topic,
            'packetId'   => $packetId,
            'properties' => $properties,
            'payload'    => $payload,
        ];
    }

    /**
     * Decodes a PUBACK, PUBREC, PUBREL or PUBCOMP packet.
     *
     * @return array<string, mixed>
     */
    public static function decodeAck(string $raw): array
    {
        $packet = self::parsePacket($raw);

        if (!in_array($packet['type'], [self::PUBACK, self::PUBREC, self::PUBREL, self::PUBCOMP], true)) {
            throw new InvalidArgumentException(sprintf('Expected an acknowledgement packet, got type %d.', $packet['type']));
        }

        $body   = $packet['body'];
        $offset = 0;

        $packetId   = self::readTwoByteInteger($body, $offset);
        $reasonCode = 0;
        $properties = [];

        if ($offset < strlen($body)) {
            $reasonCode = self::readByte($body, $offset);

            if ($offset < strlen($body)) {
                $properties = self::decodeProperties($body, $offset);
            }
        }

        return [
            'type'       => $packet['type'],
            'flags'      => $packet['flags'],
            'packetId'   => $packetId,
            'reasonCode' => $reasonCode,
            'properties' => $properties,
        ];
    }

    /**
     * Decodes a SUBSCRIBE packet.
     *
     * @return array<string, mixed>
     */
    public static function decodeSubscribe(string $raw): array
    {
        $packet = self::expectType($raw, self::SUBSCRIBE);
        $body   = $packet['body'];
        $offset = 0;

        $packetId      = self::readTwoByteInteger($body, $offset);
        $properties    = self::decodeProperties($body, $offset);
        $subscriptions = [];

        while ($offset < strlen($body)) {
            $filter  = self::readString($body, $offset);
            $options = self::readByte($body, $offset);

            $subscriptions[] = [
                'filter'         => $filter,
                'options'        => $options,
                'qos'            => $options & 0x03,
                'noLocal'        => ($options & 0x04) !== 0,
                'retainAsPublished' => ($options & 0x08) !== 0,
                'retainHandling' => ($options >> 4) & 0x03,
            ];
        }

        return [
            'type'          => self::SUBSCRIBE,
            'flags'         => $packet['flags'],
            'packetId'      => $packetId,
            'properties'    => $properties,
            'subscriptions' => $subscriptions,
        ];
    }

    /**
     * Decodes a SUBACK packet.
     *
     * @return array<string, mixed>
     */
    public static function decodeSuback(string $raw): array
    {
        $packet = self::expectType($raw, self::SUBACK);
        $body   = $packet['body'];
        $offset = 0;

        $packetId    = self::readTwoByteInteger($body, $offset);
        $properties  = self::decodeProperties($body, $offset);
        $reasonCodes = [];

        while ($offset < strlen($body)) {
            $reasonCodes[] = self::readByte($body, $offset);
        }

        return [
            'type'        => self::SUBACK,
            'flags'       => $packet['flags'],
            'packetId'    => $packetId,
            'properties'  => $properties,
            'reasonCodes' => $reasonCodes,
        ];
    }

    /**
     * Decodes an UNSUBSCRIBE packet.
     *
     * @return array<string, mixed>
     */
    public static function decodeUnsubscribe(string $raw): array
    {
        $packet = self::expectType($raw, self::UNSUBSCRIBE);
        $body   = $packet['body'];
        $offset = 0;

        $packetId   = self::readTwoByteInteger($body, $offset);
        $properties = self::decodeProperties($body, $offset);
        $filters    = [];

        while ($offset < strlen($body)) {
            $filters[] = self::readString($body, $offset);
        }

        return [
            'type'       => self::UNSUBSCRIBE,
            'flags'      => $packet['flags'],
            'packetId'   => $packetId,
            'properties' => $properties,
            'filters'    => $filters,
        ];
    }

    /**
     * Decodes an UNSUBACK packet.
     *
     * @return array<string, mixed>
     */
    public static function decodeUnsuback(string $raw): array
    {
        $packet = self::expectType($raw, self::UNSUBACK);
        $body   = $packet['body'];
        $offset = 0;

        $packetId    = self::readTwoByteInteger($body, $offset);
        $properties  = self::decodeProperties($body, $offset);
        $reasonCodes = [];

        while ($offset < strlen($body)) {
            $reasonCodes[] = self::readByte($body, $offset);
        }

        return [
            'type'        => self::UNSUBACK,
            'flags'       => $packet['flags'],
            'packetId'    => $packetId,
            'properties'  => $properties,
            'reasonCodes' => $reasonCodes,
        ];
    }

    /**
     * Decodes a DISCONNECT packet.
     *
     * @return array<string, mixed>
     */
    public static function decodeDisconnect(string $raw): array
    {
        $packet = self::expectType($raw, self::DISCONNECT);
        $body   = $packet['body'];
        $offset = 0;

        $reasonCode = 0;
        $properties = [];

        if ($offset < strlen($body)) {
            $reasonCode = self::readByte($body, $offset);

            if ($offset < strlen($body)) {
                $properties = self::decodeProperties($body, $offset);
            }
        }

        return [
            'type'       => self::DISCONNECT,
            'flags'      => $packet['flags'],
            'reasonCode' => $reasonCode,
            'properties' => $properties,
        ];
    }

    /**
     * Decodes an AUTH packet.
     *
     * @return array<string, mixed>
     */
    public static function decodeAuth(string $raw): array
    {
        $packet = self::expectType($raw, self::AUTH);
        $body   = $packet['body'];
        $offset = 0;

        $reasonCode = 0;
        $properties = [];

        if ($offset < strlen($body)) {
            $reasonCode = self::readByte($body, $offset);

            if ($offset < strlen($body)) {
                $properties = self::decodeProperties($body, $offset);
            }
        }

        return [
            'type'       => self::AUTH,
            'flags'      => $packet['flags'],
            'reasonCode' => $reasonCode,
            'properties' => $properties,
        ];
    }

    /**
     * Builds a complete packet from its type, fixed-header flags and body.
     */
    private static function packet(int $type, int $flags, string $body): string
    {
        return chr(($type << 4) | ($flags & 0x0F)) . self::encodeVariableByteInteger(strlen($body)) . $body;
    }

    /**
     * Builds an acknowledgement packet using the shortened or full encoding.
     *
     * @param array<string, mixed> $properties
     */
    private static function acknowledgement(
        int $type,
        int $flags,
        int $packetId,
        int $reasonCode,
        array $properties,
        bool $forceFull,
    ): string {
        $body = self::encodeTwoByteInteger($packetId);

        if ($forceFull || $reasonCode !== 0 || $properties !== []) {
            $body .= chr($reasonCode & 0xFF);

            if ($forceFull || $properties !== []) {
                $body .= self::encodeProperties($properties);
            }
        }

        return self::packet($type, $flags, $body);
    }

    /**
     * Encodes a single property value for the given wire type.
     */
    private static function encodePropertyValue(string $type, mixed $value): string
    {
        switch ($type) {
            case 'byte':
                return chr(((int) $value) & 0xFF);
            case 'twoByte':
                return self::encodeTwoByteInteger((int) $value);
            case 'fourByte':
                return self::encodeFourByteInteger((int) $value);
            case 'varint':
                return self::encodeVariableByteInteger((int) $value);
            case 'string':
                return self::encodeString((string) $value);
            case 'binary':
                return self::encodeBinary((string) $value);
            default:
                throw new InvalidArgumentException(sprintf('Unsupported property wire type [%s].', $type));
        }
    }

    /**
     * Decodes a single property value of the given wire type.
     */
    private static function decodePropertyValue(string $type, string $data, int &$offset): mixed
    {
        switch ($type) {
            case 'byte':
                return self::readByte($data, $offset);
            case 'twoByte':
                return self::readTwoByteInteger($data, $offset);
            case 'fourByte':
                return self::readFourByteInteger($data, $offset);
            case 'varint':
                return self::decodeVariableByteInteger($data, $offset);
            case 'string':
                return self::readString($data, $offset);
            case 'binary':
                return self::readBinary($data, $offset);
            default:
                throw new InvalidArgumentException(sprintf('Unsupported property wire type [%s].', $type));
        }
    }

    /**
     * Normalizes a user property value into a list of [key, value] pairs.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private static function normalizeUserProperties(mixed $value): array
    {
        if (!is_array($value)) {
            throw new InvalidArgumentException('User properties must be an array.');
        }

        if (count($value) === 2 && isset($value[0], $value[1]) && is_string($value[0]) && is_string($value[1])) {
            return [[$value[0], $value[1]]];
        }

        $pairs = [];

        foreach ($value as $pair) {
            if (!is_array($pair) || count($pair) !== 2 || !is_string($pair[0] ?? null) || !is_string($pair[1] ?? null)) {
                throw new InvalidArgumentException('Each user property must be a [key, value] string pair.');
            }

            $pairs[] = [$pair[0], $pair[1]];
        }

        return $pairs;
    }

    /**
     * Parses a packet and verifies its control packet type.
     *
     * @return array{type: int, flags: int, body: string, raw: string, remainingLength: int}
     */
    private static function expectType(string $raw, int $expectedType): array
    {
        $packet = self::parsePacket($raw);

        if ($packet['type'] !== $expectedType) {
            throw new InvalidArgumentException(sprintf('Expected packet type %d, got %d.', $expectedType, $packet['type']));
        }

        return $packet;
    }

    /**
     * Reads one byte from the data at the given offset.
     */
    private static function readByte(string $data, int &$offset): int
    {
        if ($offset >= strlen($data)) {
            throw new InvalidArgumentException('Unexpected end of MQTT 5 packet data.');
        }

        return ord($data[$offset++]);
    }

    /**
     * Reads a two-byte integer from the data at the given offset.
     */
    private static function readTwoByteInteger(string $data, int &$offset): int
    {
        if ($offset + 2 > strlen($data)) {
            throw new InvalidArgumentException('Unexpected end of MQTT 5 packet data while reading a two-byte integer.');
        }

        $value   = unpack('n', substr($data, $offset, 2))[1];
        $offset += 2;

        return $value;
    }

    /**
     * Reads a four-byte integer from the data at the given offset.
     */
    private static function readFourByteInteger(string $data, int &$offset): int
    {
        if ($offset + 4 > strlen($data)) {
            throw new InvalidArgumentException('Unexpected end of MQTT 5 packet data while reading a four-byte integer.');
        }

        $value   = unpack('N', substr($data, $offset, 4))[1];
        $offset += 4;

        return $value;
    }

    /**
     * Reads a length-prefixed string from the data at the given offset.
     */
    private static function readString(string $data, int &$offset): string
    {
        $length = self::readTwoByteInteger($data, $offset);

        if ($offset + $length > strlen($data)) {
            throw new InvalidArgumentException('Unexpected end of MQTT 5 packet data while reading a string.');
        }

        $value   = substr($data, $offset, $length);
        $offset += $length;

        return $value;
    }

    /**
     * Reads length-prefixed binary data from the data at the given offset.
     */
    private static function readBinary(string $data, int &$offset): string
    {
        return self::readString($data, $offset);
    }
}
