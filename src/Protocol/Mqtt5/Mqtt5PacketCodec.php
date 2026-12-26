<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\PayloadFormatIndicator;
use PhpMqtt\Client\Protocol\Packet;
use PhpMqtt\Client\Protocol\PacketCodec;
use PhpMqtt\Client\PublishProperties;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\RetainHandling;
use PhpMqtt\Client\UserProperty;

/**
 * Stateless MQTT 5.0 wire codec for all control packets needed by the client.
 *
 * The codec encodes typed packet objects into complete wire packets and decodes
 * wire packets back into typed objects. It validates fixed header flags,
 * remaining lengths, packet-specific properties, reason codes and malformed
 * wire fields without keeping any connection or session state.
 *
 * Property and reason-code validation is keyed by packet type through
 * {@see PropertyContext} and {@see ReasonCodeValidator}. Direction-only policy
 * that depends on connection state (for example which DISCONNECT reason codes
 * the local side may originate, or omitting a Reason String when the peer set
 * Request Problem Information to 0) remains the responsibility of the
 * {@see \PhpMqtt\Client\Protocol\ProtocolDriver}.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class Mqtt5PacketCodec implements PacketCodec
{
    private const FIELD_CLIENT_IDENTIFIER = 'client identifier';
    private const FIELD_USER_NAME         = 'user name';
    private const FIELD_WILL_TOPIC        = 'will topic';
    private const FIELD_WILL_PAYLOAD      = 'will payload';
    private const FIELD_PUBLISH_TOPIC     = 'PUBLISH topic name';

    /**
     * @inheritDoc
     */
    public function encode(Packet $packet): string
    {
        if ($packet instanceof ConnectPacket) {
            return $this->frame(
                MessageType::CONNECT,
                0,
                $this->encodeConnectBody($packet)
            );
        }

        if ($packet instanceof ConnAckPacket) {
            return $this->frame(
                MessageType::CONNECT_ACKNOWLEDGEMENT,
                0,
                $this->encodeConnAckBody($packet)
            );
        }

        if ($packet instanceof PublishPacket) {
            $flags = ($packet->duplicate ? 0x08 : 0)
                | (($packet->qualityOfService & 0x03) << 1)
                | ($packet->retain ? 0x01 : 0);

            return $this->frame(MessageType::PUBLISH, $flags, $this->encodePublishBody($packet));
        }

        if ($packet instanceof AcknowledgementPacket) {
            return $this->frame(
                $packet->getType(),
                $packet instanceof PubRelPacket ? 0x02 : 0,
                $this->encodeAcknowledgementBody($packet)
            );
        }

        if ($packet instanceof SubscribePacket) {
            return $this->frame(MessageType::SUBSCRIBE, 0x02, $this->encodeSubscribeBody($packet));
        }

        if ($packet instanceof SubAckPacket) {
            return $this->frame(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT, 0, $this->encodeSubAckBody($packet));
        }

        if ($packet instanceof UnsubscribePacket) {
            return $this->frame(MessageType::UNSUBSCRIBE, 0x02, $this->encodeUnsubscribeBody($packet));
        }

        if ($packet instanceof UnsubAckPacket) {
            return $this->frame(MessageType::UNSUBSCRIBE_ACKNOWLEDGEMENT, 0, $this->encodeUnsubAckBody($packet));
        }

        if ($packet instanceof PingReqPacket) {
            return $this->frame(MessageType::PING_REQUEST, 0, '');
        }

        if ($packet instanceof PingRespPacket) {
            return $this->frame(MessageType::PING_RESPONSE, 0, '');
        }

        if ($packet instanceof DisconnectPacket) {
            return $this->frame(MessageType::DISCONNECT, 0, $this->encodeDisconnectBody($packet));
        }

        if ($packet instanceof AuthPacket) {
            return $this->frame(MessageType::AUTH, 0, $this->encodeAuthBody($packet));
        }

        throw new ProtocolViolationException(sprintf(
            'The packet type [%s] is not supported by the MQTT 5 codec',
            get_class($packet)
        ));
    }

    /**
     * @inheritDoc
     */
    public function tryDecode(string $buffer, ?Packet &$packet = null, int &$requiredBytes = -1): bool
    {
        $packet        = null;
        $requiredBytes = -1;
        $length        = strlen($buffer);

        if ($length < 1) {
            return false;
        }

        $first = ord($buffer[0]);
        $type  = $this->messageTypeFromNibble($first >> 4);
        $flags = $first & 0x0F;

        $this->assertHeaderFlags($type, $flags);

        $value      = 0;
        $multiplier = 1;
        $bytesRead  = 0;
        $offset     = 1;
        $lastByte   = 0;

        while (true) {
            if ($offset >= $length) {
                return false;
            }

            $lastByte = ord($buffer[$offset]);
            $offset++;
            $bytesRead++;

            $value += ($lastByte & 0x7F) * $multiplier;

            if (($lastByte & 0x80) === 0) {
                break;
            }

            if ($bytesRead >= 4) {
                throw new InvalidMessageException('The remaining length exceeds the maximum length of four bytes.');
            }

            $multiplier *= 128;
        }

        if ($bytesRead > 1 && $lastByte === 0) {
            throw new InvalidMessageException('The remaining length is not encoded using the minimum number of bytes.');
        }

        $total = $offset + $value;

        if ($length < $total) {
            $requiredBytes = $total;

            return false;
        }

        $packet        = $this->decode(substr($buffer, 0, $total));
        $requiredBytes = $total;

        return true;
    }

    /**
     * @inheritDoc
     */
    public function decode(string $packet): Packet
    {
        $length       = strlen($packet);
        $headerLength = 0;
        $remaining    = 0;

        if ($length < 1) {
            throw new InvalidMessageException('The MQTT 5 packet is empty.');
        }

        $first = ord($packet[0]);
        $type  = $this->messageTypeFromNibble($first >> 4);
        $flags = $first & 0x0F;

        $this->assertHeaderFlags($type, $flags);

        $value      = 0;
        $multiplier = 1;
        $bytesRead  = 0;
        $offset     = 1;
        $lastByte   = 0;

        while (true) {
            if ($offset >= $length) {
                throw new InvalidMessageException('The remaining length is truncated.');
            }

            $lastByte = ord($packet[$offset]);
            $offset++;
            $bytesRead++;

            $value += ($lastByte & 0x7F) * $multiplier;

            if (($lastByte & 0x80) === 0) {
                break;
            }

            if ($bytesRead >= 4) {
                throw new InvalidMessageException('The remaining length exceeds the maximum length of four bytes.');
            }

            $multiplier *= 128;
        }

        if ($bytesRead > 1 && $lastByte === 0) {
            throw new InvalidMessageException('The remaining length is not encoded using the minimum number of bytes.');
        }

        $headerLength = $offset;
        $remaining    = $value;
        $total        = $headerLength + $remaining;

        if ($length < $total) {
            throw new InvalidMessageException('The MQTT 5 packet is truncated.');
        }

        if ($length > $total) {
            throw new InvalidMessageException('The MQTT 5 packet contains unexpected trailing bytes.');
        }

        return $this->decodeBody($type, $flags, substr($packet, $headerLength, $remaining));
    }

    /**
     * Dispatches decoded packet bodies to the matching packet decoder.
     */
    private function decodeBody(MessageType $type, int $flags, string $body): Packet
    {
        return match ($type) {
            MessageType::CONNECT                     => $this->decodeConnectBody($body),
            MessageType::CONNECT_ACKNOWLEDGEMENT     => $this->decodeConnAckBody($body),
            MessageType::PUBLISH                     => $this->decodePublishBody($body, $flags),
            MessageType::PUBLISH_ACKNOWLEDGEMENT     => $this->decodeAcknowledgementBody($body, $type),
            MessageType::PUBLISH_RECEIPT             => $this->decodeAcknowledgementBody($body, $type),
            MessageType::PUBLISH_RELEASE             => $this->decodeAcknowledgementBody($body, $type),
            MessageType::PUBLISH_COMPLETE            => $this->decodeAcknowledgementBody($body, $type),
            MessageType::SUBSCRIBE                   => $this->decodeSubscribeBody($body),
            MessageType::SUBSCRIBE_ACKNOWLEDGEMENT   => $this->decodeSubAckBody($body),
            MessageType::UNSUBSCRIBE                 => $this->decodeUnsubscribeBody($body),
            MessageType::UNSUBSCRIBE_ACKNOWLEDGEMENT => $this->decodeUnsubAckBody($body),
            MessageType::PING_REQUEST                => $this->decodePingBody($body, MessageType::PING_REQUEST),
            MessageType::PING_RESPONSE               => $this->decodePingBody($body, MessageType::PING_RESPONSE),
            MessageType::DISCONNECT                  => $this->decodeDisconnectBody($body),
            MessageType::AUTH                        => $this->decodeAuthBody($body),
        };
    }

    /**
     * Encodes the variable header and payload of a CONNECT packet.
     */
    private function encodeConnectBody(ConnectPacket $packet): string
    {
        Wire::validateUtf8String($packet->clientId, self::FIELD_CLIENT_IDENTIFIER);
        $this->assertRange($packet->keepAlive, 0, 65_535, 'CONNECT keep alive');

        if ($packet->username !== null) {
            Wire::validateUtf8String($packet->username, self::FIELD_USER_NAME);
        }

        $flags = 0;

        if ($packet->username !== null) {
            $flags |= 0x80;
        }

        if ($packet->password !== null) {
            $flags |= 0x40;
        }

        if ($packet->will !== null) {
            $will = $packet->will;
            $this->assertRange($will->qualityOfService, 0, 2, 'will quality of service');
            Wire::validateTopicName($will->topic, self::FIELD_WILL_TOPIC);

            if ($will->properties->payloadFormatIndicator === PayloadFormatIndicator::UTF8) {
                Wire::validateUtf8Payload($will->payload, self::FIELD_WILL_PAYLOAD);
            }

            if ($will->retain) {
                $flags |= 0x20;
            }

            $flags |= ($will->qualityOfService << 3) | 0x04;
        }

        if ($packet->cleanStart) {
            $flags |= 0x02;
        }

        $body = Wire::encodeUtf8String('MQTT', 'protocol name')
            . chr(0x05)
            . chr($flags)
            . Wire::encodeTwoByteInteger($packet->keepAlive)
            . $this->encodeConnectProperties($packet->properties)
            . Wire::encodeUtf8String($packet->clientId, self::FIELD_CLIENT_IDENTIFIER);

        if ($packet->will !== null) {
            $body .= $this->encodeWillProperties($packet->will->properties)
                . Wire::encodeUtf8String($packet->will->topic, self::FIELD_WILL_TOPIC)
                . Wire::encodeBinaryData($packet->will->payload, self::FIELD_WILL_PAYLOAD);
        }

        if ($packet->username !== null) {
            $body .= Wire::encodeUtf8String($packet->username, self::FIELD_USER_NAME);
        }

        if ($packet->password !== null) {
            $body .= Wire::encodeBinaryData($packet->password, 'password');
        }

        return $body;
    }

    /**
     * Encodes the CONNECT property section.
     */
    private function encodeConnectProperties(ConnectProperties $properties): string
    {
        $this->assertAuthenticationConsistency(
            $properties->authenticationMethod,
            $properties->authenticationData,
            'CONNECT'
        );

        $encoder = new PropertyEncoder(PropertyContext::CONNECT);

        if ($properties->sessionExpiryInterval !== null) {
            $encoder->add(PropertyIdentifier::SESSION_EXPIRY_INTERVAL, $properties->sessionExpiryInterval);
        }

        if ($properties->receiveMaximum !== null) {
            $encoder->add(PropertyIdentifier::RECEIVE_MAXIMUM, $properties->receiveMaximum);
        }

        if ($properties->maximumPacketSize !== null) {
            $encoder->add(PropertyIdentifier::MAXIMUM_PACKET_SIZE, $properties->maximumPacketSize);
        }

        if ($properties->topicAliasMaximum !== null) {
            $encoder->add(PropertyIdentifier::TOPIC_ALIAS_MAXIMUM, $properties->topicAliasMaximum);
        }

        if ($properties->requestResponseInformation !== null) {
            $encoder->add(
                PropertyIdentifier::REQUEST_RESPONSE_INFORMATION,
                $properties->requestResponseInformation ? 1 : 0
            );
        }

        if ($properties->requestProblemInformation !== null) {
            $encoder->add(
                PropertyIdentifier::REQUEST_PROBLEM_INFORMATION,
                $properties->requestProblemInformation ? 1 : 0
            );
        }

        $this->addUserProperties($encoder, $properties->userProperties);

        if ($properties->authenticationMethod !== null) {
            $encoder->add(PropertyIdentifier::AUTHENTICATION_METHOD, $properties->authenticationMethod);
        }

        if ($properties->authenticationData !== null) {
            $encoder->add(PropertyIdentifier::AUTHENTICATION_DATA, $properties->authenticationData);
        }

        return $encoder->finish();
    }

    /**
     * Encodes the will property section of a CONNECT packet.
     */
    private function encodeWillProperties(WillProperties $properties): string
    {
        $encoder = new PropertyEncoder(PropertyContext::WILL);

        if ($properties->willDelayInterval !== null) {
            $encoder->add(PropertyIdentifier::WILL_DELAY_INTERVAL, $properties->willDelayInterval);
        }

        if ($properties->payloadFormatIndicator !== null) {
            $encoder->add(PropertyIdentifier::PAYLOAD_FORMAT_INDICATOR, $properties->payloadFormatIndicator->value);
        }

        if ($properties->messageExpiryInterval !== null) {
            $encoder->add(PropertyIdentifier::MESSAGE_EXPIRY_INTERVAL, $properties->messageExpiryInterval);
        }

        if ($properties->contentType !== null) {
            $encoder->add(PropertyIdentifier::CONTENT_TYPE, $properties->contentType);
        }

        if ($properties->responseTopic !== null) {
            $encoder->add(PropertyIdentifier::RESPONSE_TOPIC, $properties->responseTopic);
        }

        if ($properties->correlationData !== null) {
            $encoder->add(PropertyIdentifier::CORRELATION_DATA, $properties->correlationData);
        }

        $this->addUserProperties($encoder, $properties->userProperties);

        return $encoder->finish();
    }

    /**
     * Decodes the variable header and payload of a CONNECT packet.
     */
    private function decodeConnectBody(string $body): ConnectPacket
    {
        $reader = new WireReader($body);

        $protocolName = $reader->readUtf8String('CONNECT protocol name');

        if ($protocolName !== 'MQTT') {
            throw new ProtocolViolationException('The CONNECT protocol name must be MQTT');
        }

        $protocolVersion = $reader->readByte('CONNECT protocol version');

        if ($protocolVersion !== 5) {
            throw new ProtocolViolationException(sprintf(
                'The CONNECT protocol version [%d] is not MQTT 5.0',
                $protocolVersion
            ));
        }

        $flags = $reader->readByte('CONNECT flags');

        if (($flags & 0x01) !== 0) {
            throw new InvalidMessageException('The reserved CONNECT flag bit must be zero.');
        }

        $usernameFlag = ($flags & 0x80) !== 0;
        $passwordFlag = ($flags & 0x40) !== 0;
        $willRetain   = ($flags & 0x20) !== 0;
        $willQos      = ($flags >> 3) & 0x03;
        $willFlag     = ($flags & 0x04) !== 0;
        $cleanStart   = ($flags & 0x02) !== 0;

        if (!$willFlag && ($willQos !== 0 || $willRetain)) {
            throw new ProtocolViolationException('Will QoS and will retain must be zero when the will flag is zero');
        }

        if ($willQos === 3) {
            throw new ProtocolViolationException('The CONNECT will quality of service must not be 3');
        }

        $keepAlive  = $reader->readTwoByteInteger('CONNECT keep alive');
        $bag        = PropertyDecoder::readSection($reader, PropertyContext::CONNECT, 'CONNECT');
        $properties = $this->decodeConnectProperties($bag);

        $clientId = $reader->readUtf8String(self::FIELD_CLIENT_IDENTIFIER);

        $will = null;

        if ($willFlag) {
            $willBag   = PropertyDecoder::readSection($reader, PropertyContext::WILL, 'CONNECT will');
            $willTopic = $reader->readUtf8String(self::FIELD_WILL_TOPIC);
            Wire::validateTopicName($willTopic, self::FIELD_WILL_TOPIC);
            $willPayload = $reader->readBinaryData(self::FIELD_WILL_PAYLOAD);
            $willProps   = $this->decodeWillProperties($willBag);

            if ($willProps->payloadFormatIndicator === PayloadFormatIndicator::UTF8) {
                Wire::validateUtf8Payload($willPayload, self::FIELD_WILL_PAYLOAD);
            }

            $will = new WillMessage(
                $willTopic,
                $willPayload,
                $willQos,
                $willRetain,
                $willProps
            );
        }

        $username = null;
        $password = null;

        if ($usernameFlag) {
            $username = $reader->readUtf8String(self::FIELD_USER_NAME);
        }

        if ($passwordFlag) {
            $password = $reader->readBinaryData('password');
        }

        $reader->assertConsumed('CONNECT packet');

        return new ConnectPacket(
            $clientId,
            $cleanStart,
            $keepAlive,
            $properties,
            $will,
            $username,
            $password
        );
    }

    /**
     * Maps a decoded CONNECT property bag into typed properties.
     */
    private function decodeConnectProperties(PropertyBag $bag): ConnectProperties
    {
        $authenticationMethod = $bag->getString(PropertyIdentifier::AUTHENTICATION_METHOD);
        $authenticationData   = $bag->getString(PropertyIdentifier::AUTHENTICATION_DATA);

        $this->assertAuthenticationConsistency($authenticationMethod, $authenticationData, 'CONNECT');

        return new ConnectProperties(
            $bag->getInt(PropertyIdentifier::SESSION_EXPIRY_INTERVAL),
            $bag->getInt(PropertyIdentifier::RECEIVE_MAXIMUM),
            $bag->getInt(PropertyIdentifier::MAXIMUM_PACKET_SIZE),
            $bag->getInt(PropertyIdentifier::TOPIC_ALIAS_MAXIMUM),
            $this->bagBool($bag, PropertyIdentifier::REQUEST_RESPONSE_INFORMATION),
            $this->bagBool($bag, PropertyIdentifier::REQUEST_PROBLEM_INFORMATION),
            $bag->getUserProperties(),
            $authenticationMethod,
            $authenticationData
        );
    }

    /**
     * Maps a decoded will property bag into typed properties.
     */
    private function decodeWillProperties(PropertyBag $bag): WillProperties
    {
        $payloadFormatValue = $bag->getInt(PropertyIdentifier::PAYLOAD_FORMAT_INDICATOR);

        return new WillProperties(
            $bag->getInt(PropertyIdentifier::WILL_DELAY_INTERVAL),
            $payloadFormatValue === null ? null : PayloadFormatIndicator::from($payloadFormatValue),
            $bag->getInt(PropertyIdentifier::MESSAGE_EXPIRY_INTERVAL),
            $bag->getString(PropertyIdentifier::CONTENT_TYPE),
            $bag->getString(PropertyIdentifier::RESPONSE_TOPIC),
            $bag->getString(PropertyIdentifier::CORRELATION_DATA),
            $bag->getUserProperties()
        );
    }

    /**
     * Encodes the variable header of a CONNACK packet.
     */
    private function encodeConnAckBody(ConnAckPacket $packet): string
    {
        ReasonCodeValidator::assertValid(MessageType::CONNECT_ACKNOWLEDGEMENT, $packet->reasonCode);

        if ($packet->reasonCode !== ReasonCode::SUCCESS && $packet->sessionPresent) {
            throw new ProtocolViolationException('A failed CONNACK must not set the session present flag');
        }

        $this->assertAuthenticationConsistency(
            $packet->properties->authenticationMethod,
            $packet->properties->authenticationData,
            'CONNACK'
        );

        $encoder = new PropertyEncoder(PropertyContext::CONNACK);

        if ($packet->properties->sessionExpiryInterval !== null) {
            $encoder->add(PropertyIdentifier::SESSION_EXPIRY_INTERVAL, $packet->properties->sessionExpiryInterval);
        }

        if ($packet->properties->receiveMaximum !== null) {
            $encoder->add(PropertyIdentifier::RECEIVE_MAXIMUM, $packet->properties->receiveMaximum);
        }

        if ($packet->properties->maximumQos !== null) {
            $encoder->add(PropertyIdentifier::MAXIMUM_QOS, $packet->properties->maximumQos);
        }

        if ($packet->properties->retainAvailable !== null) {
            $encoder->add(PropertyIdentifier::RETAIN_AVAILABLE, $packet->properties->retainAvailable ? 1 : 0);
        }

        if ($packet->properties->maximumPacketSize !== null) {
            $encoder->add(PropertyIdentifier::MAXIMUM_PACKET_SIZE, $packet->properties->maximumPacketSize);
        }

        if ($packet->properties->assignedClientIdentifier !== null) {
            $encoder->add(PropertyIdentifier::ASSIGNED_CLIENT_IDENTIFIER, $packet->properties->assignedClientIdentifier);
        }

        if ($packet->properties->topicAliasMaximum !== null) {
            $encoder->add(PropertyIdentifier::TOPIC_ALIAS_MAXIMUM, $packet->properties->topicAliasMaximum);
        }

        if ($packet->properties->reasonString !== null) {
            $encoder->add(PropertyIdentifier::REASON_STRING, $packet->properties->reasonString);
        }

        $this->addUserProperties($encoder, $packet->properties->userProperties);

        if ($packet->properties->wildcardSubscriptionAvailable !== null) {
            $encoder->add(
                PropertyIdentifier::WILDCARD_SUBSCRIPTION_AVAILABLE,
                $packet->properties->wildcardSubscriptionAvailable ? 1 : 0
            );
        }

        if ($packet->properties->subscriptionIdentifiersAvailable !== null) {
            $encoder->add(
                PropertyIdentifier::SUBSCRIPTION_IDENTIFIER_AVAILABLE,
                $packet->properties->subscriptionIdentifiersAvailable ? 1 : 0
            );
        }

        if ($packet->properties->sharedSubscriptionAvailable !== null) {
            $encoder->add(
                PropertyIdentifier::SHARED_SUBSCRIPTION_AVAILABLE,
                $packet->properties->sharedSubscriptionAvailable ? 1 : 0
            );
        }

        if ($packet->properties->serverKeepAlive !== null) {
            $encoder->add(PropertyIdentifier::SERVER_KEEP_ALIVE, $packet->properties->serverKeepAlive);
        }

        if ($packet->properties->responseInformation !== null) {
            $encoder->add(PropertyIdentifier::RESPONSE_INFORMATION, $packet->properties->responseInformation);
        }

        if ($packet->properties->serverReference !== null) {
            $encoder->add(PropertyIdentifier::SERVER_REFERENCE, $packet->properties->serverReference);
        }

        if ($packet->properties->authenticationMethod !== null) {
            $encoder->add(PropertyIdentifier::AUTHENTICATION_METHOD, $packet->properties->authenticationMethod);
        }

        if ($packet->properties->authenticationData !== null) {
            $encoder->add(PropertyIdentifier::AUTHENTICATION_DATA, $packet->properties->authenticationData);
        }

        return chr($packet->sessionPresent ? 0x01 : 0x00)
            . chr($packet->reasonCode->value)
            . $encoder->finish();
    }

    /**
     * Decodes the variable header of a CONNACK packet.
     */
    private function decodeConnAckBody(string $body): ConnAckPacket
    {
        $reader = new WireReader($body);

        $flags = $reader->readByte('CONNACK acknowledge flags');

        if (($flags & 0xFE) !== 0) {
            throw new InvalidMessageException('The reserved CONNACK acknowledge flags must be zero.');
        }

        $sessionPresent = ($flags & 0x01) === 1;
        $reasonCode     = $this->readReasonCode($reader, MessageType::CONNECT_ACKNOWLEDGEMENT);

        if ($reasonCode !== ReasonCode::SUCCESS && $sessionPresent) {
            throw new ProtocolViolationException('A failed CONNACK must not set the session present flag');
        }

        $bag = PropertyDecoder::readSection($reader, PropertyContext::CONNACK, 'CONNACK');

        $authenticationMethod = $bag->getString(PropertyIdentifier::AUTHENTICATION_METHOD);
        $authenticationData   = $bag->getString(PropertyIdentifier::AUTHENTICATION_DATA);

        $this->assertAuthenticationConsistency($authenticationMethod, $authenticationData, 'CONNACK');

        $properties = new ConnAckProperties(
            $bag->getInt(PropertyIdentifier::SESSION_EXPIRY_INTERVAL),
            $bag->getInt(PropertyIdentifier::RECEIVE_MAXIMUM),
            $bag->getInt(PropertyIdentifier::MAXIMUM_QOS),
            $this->bagBool($bag, PropertyIdentifier::RETAIN_AVAILABLE),
            $bag->getInt(PropertyIdentifier::MAXIMUM_PACKET_SIZE),
            $bag->getString(PropertyIdentifier::ASSIGNED_CLIENT_IDENTIFIER),
            $bag->getInt(PropertyIdentifier::TOPIC_ALIAS_MAXIMUM),
            $bag->getString(PropertyIdentifier::REASON_STRING),
            $bag->getUserProperties(),
            $this->bagBool($bag, PropertyIdentifier::WILDCARD_SUBSCRIPTION_AVAILABLE),
            $this->bagBool($bag, PropertyIdentifier::SUBSCRIPTION_IDENTIFIER_AVAILABLE),
            $this->bagBool($bag, PropertyIdentifier::SHARED_SUBSCRIPTION_AVAILABLE),
            $bag->getInt(PropertyIdentifier::SERVER_KEEP_ALIVE),
            $bag->getString(PropertyIdentifier::RESPONSE_INFORMATION),
            $bag->getString(PropertyIdentifier::SERVER_REFERENCE),
            $authenticationMethod,
            $authenticationData
        );

        $reader->assertConsumed('CONNACK packet');

        return new ConnAckPacket($sessionPresent, $reasonCode, $properties);
    }

    /**
     * Encodes the variable header and payload of a PUBLISH packet.
     */
    private function encodePublishBody(PublishPacket $packet): string
    {
        $this->assertRange($packet->qualityOfService, 0, 2, 'PUBLISH quality of service');

        if ($packet->qualityOfService === 0 && $packet->duplicate) {
            throw new ProtocolViolationException('The DUP flag must be zero for a QoS 0 PUBLISH');
        }

        Wire::validateTopicName($packet->topic, self::FIELD_PUBLISH_TOPIC, true);

        if ($packet->topic === '' && $packet->properties->topicAlias === null) {
            throw new ProtocolViolationException('An empty PUBLISH topic name requires a topic alias');
        }

        if ($packet->qualityOfService === 0) {
            if ($packet->packetId !== null) {
                throw new ProtocolViolationException('A QoS 0 PUBLISH must not contain a packet identifier');
            }
        } else {
            if ($packet->packetId === null) {
                throw new ProtocolViolationException('A QoS 1 or QoS 2 PUBLISH requires a packet identifier');
            }

            $this->assertRange($packet->packetId, 1, 65_535, 'PUBLISH packet identifier');
        }

        if ($packet->properties->payloadFormatIndicator === PayloadFormatIndicator::UTF8) {
            Wire::validateUtf8Payload($packet->payload, 'PUBLISH payload');
        }

        $encoder = new PropertyEncoder(PropertyContext::PUBLISH);

        if ($packet->properties->payloadFormatIndicator !== null) {
            $encoder->add(
                PropertyIdentifier::PAYLOAD_FORMAT_INDICATOR,
                $packet->properties->payloadFormatIndicator->value
            );
        }

        if ($packet->properties->messageExpiryInterval !== null) {
            $encoder->add(PropertyIdentifier::MESSAGE_EXPIRY_INTERVAL, $packet->properties->messageExpiryInterval);
        }

        if ($packet->properties->topicAlias !== null) {
            $encoder->add(PropertyIdentifier::TOPIC_ALIAS, $packet->properties->topicAlias);
        }

        if ($packet->properties->responseTopic !== null) {
            $encoder->add(PropertyIdentifier::RESPONSE_TOPIC, $packet->properties->responseTopic);
        }

        if ($packet->properties->correlationData !== null) {
            $encoder->add(PropertyIdentifier::CORRELATION_DATA, $packet->properties->correlationData);
        }

        $this->addUserProperties($encoder, $packet->properties->userProperties);

        foreach ($packet->properties->subscriptionIdentifiers as $subscriptionIdentifier) {
            if (!is_int($subscriptionIdentifier)) {
                throw new ProtocolViolationException('A PUBLISH subscription identifier must be an integer');
            }

            $encoder->add(PropertyIdentifier::SUBSCRIPTION_IDENTIFIER, $subscriptionIdentifier);
        }

        if ($packet->properties->contentType !== null) {
            $encoder->add(PropertyIdentifier::CONTENT_TYPE, $packet->properties->contentType);
        }

        $body = Wire::encodeUtf8String($packet->topic, self::FIELD_PUBLISH_TOPIC);

        if ($packet->qualityOfService > 0) {
            $body .= Wire::encodeTwoByteInteger($packet->packetId);
        }

        return $body . $encoder->finish() . $packet->payload;
    }

    /**
     * Decodes the variable header and payload of a PUBLISH packet.
     */
    private function decodePublishBody(string $body, int $flags): PublishPacket
    {
        $qualityOfService = ($flags >> 1) & 0x03;
        $duplicate        = ($flags & 0x08) !== 0;
        $retain           = ($flags & 0x01) !== 0;

        $reader = new WireReader($body);
        $topic  = $reader->readUtf8String(self::FIELD_PUBLISH_TOPIC);

        $packetId = null;

        if ($qualityOfService > 0) {
            $packetId = $reader->readTwoByteInteger('PUBLISH packet identifier');

            if ($packetId === 0) {
                throw new ProtocolViolationException('A PUBLISH packet identifier must not be zero');
            }
        }

        $bag = PropertyDecoder::readSection($reader, PropertyContext::PUBLISH, 'PUBLISH');

        Wire::validateTopicName($topic, self::FIELD_PUBLISH_TOPIC, true);

        $topicAlias = $bag->getInt(PropertyIdentifier::TOPIC_ALIAS);

        if ($topic === '' && $topicAlias === null) {
            throw new ProtocolViolationException('An empty PUBLISH topic name requires a topic alias');
        }

        $payloadFormatValue = $bag->getInt(PropertyIdentifier::PAYLOAD_FORMAT_INDICATOR);
        $properties         = new PublishProperties(
            $payloadFormatValue === null ? null : PayloadFormatIndicator::from($payloadFormatValue),
            $bag->getInt(PropertyIdentifier::MESSAGE_EXPIRY_INTERVAL),
            $bag->getString(PropertyIdentifier::CONTENT_TYPE),
            $bag->getString(PropertyIdentifier::RESPONSE_TOPIC),
            $bag->getString(PropertyIdentifier::CORRELATION_DATA),
            $bag->getUserProperties(),
            $topicAlias,
            $bag->getSubscriptionIdentifiers()
        );

        $payload = $reader->readRemaining();

        if ($properties->payloadFormatIndicator === PayloadFormatIndicator::UTF8) {
            Wire::validateUtf8Payload($payload, 'PUBLISH payload');
        }

        return new PublishPacket(
            $topic,
            $payload,
            $qualityOfService,
            $duplicate,
            $retain,
            $packetId,
            $properties
        );
    }

    /**
     * Encodes the variable header of PUBACK, PUBREC, PUBREL or PUBCOMP.
     */
    private function encodeAcknowledgementBody(AcknowledgementPacket $packet): string
    {
        ReasonCodeValidator::assertValid($packet->getType(), $packet->reasonCode);
        $this->assertRange($packet->packetId, 1, 65_535, 'acknowledgement packet identifier');

        $hasProperties = $packet->reasonString !== null || $packet->userProperties !== [];

        if (!$hasProperties) {
            if ($packet->reasonCode === ReasonCode::SUCCESS) {
                return Wire::encodeTwoByteInteger($packet->packetId);
            }

            return Wire::encodeTwoByteInteger($packet->packetId) . chr($packet->reasonCode->value);
        }

        $encoder = new PropertyEncoder(PropertyContext::forMessageType($packet->getType()));

        if ($packet->reasonString !== null) {
            $encoder->add(PropertyIdentifier::REASON_STRING, $packet->reasonString);
        }

        $this->addUserProperties($encoder, $packet->userProperties);

        return Wire::encodeTwoByteInteger($packet->packetId)
            . chr($packet->reasonCode->value)
            . $encoder->finish();
    }

    /**
     * Decodes the variable header of PUBACK, PUBREC, PUBREL or PUBCOMP.
     */
    private function decodeAcknowledgementBody(string $body, MessageType $type): AcknowledgementPacket
    {
        $reader   = new WireReader($body);
        $packetId = $reader->readTwoByteInteger('acknowledgement packet identifier');

        if ($packetId === 0) {
            throw new ProtocolViolationException('An acknowledgement packet identifier must not be zero');
        }

        $reasonCode   = ReasonCode::SUCCESS;
        $reasonString = null;
        $userProps    = [];

        if ($reader->remaining() > 0) {
            $reasonCode = $this->readReasonCode($reader, $type);

            if ($reader->remaining() > 0) {
                $bag          = PropertyDecoder::readSection($reader, PropertyContext::forMessageType($type), $type->value);
                $reasonString = $bag->getString(PropertyIdentifier::REASON_STRING);
                $userProps    = $bag->getUserProperties();
            }
        }

        $reader->assertConsumed($type->value . ' packet');

        return match ($type) {
            MessageType::PUBLISH_ACKNOWLEDGEMENT => new PubAckPacket($packetId, $reasonCode, $reasonString, $userProps),
            MessageType::PUBLISH_RECEIPT         => new PubRecPacket($packetId, $reasonCode, $reasonString, $userProps),
            MessageType::PUBLISH_RELEASE         => new PubRelPacket($packetId, $reasonCode, $reasonString, $userProps),
            MessageType::PUBLISH_COMPLETE        => new PubCompPacket($packetId, $reasonCode, $reasonString, $userProps),
            default                              => throw new ProtocolViolationException('Unexpected acknowledgement packet type'),
        };
    }

    /**
     * Encodes the variable header and payload of a SUBSCRIBE packet.
     */
    private function encodeSubscribeBody(SubscribePacket $packet): string
    {
        $this->assertRange($packet->packetId, 1, 65_535, 'SUBSCRIBE packet identifier');

        if ($packet->subscriptions === []) {
            throw new ProtocolViolationException('A SUBSCRIBE packet requires at least one topic filter');
        }

        $encoder = new PropertyEncoder(PropertyContext::SUBSCRIBE);

        if ($packet->subscriptionIdentifier !== null) {
            $encoder->add(PropertyIdentifier::SUBSCRIPTION_IDENTIFIER, $packet->subscriptionIdentifier);
        }

        $this->addUserProperties($encoder, $packet->userProperties);

        $payload = '';

        foreach ($packet->subscriptions as $subscription) {
            if (!$subscription instanceof SubscriptionTopic) {
                throw new ProtocolViolationException('A SUBSCRIBE entry must be a SubscriptionTopic');
            }

            Wire::validateTopicFilter($subscription->topicFilter);
            $this->assertRange($subscription->qualityOfService, 0, 2, 'subscription quality of service');

            if ($subscription->noLocal && str_starts_with($subscription->topicFilter, '$share/')) {
                throw new ProtocolViolationException('The no local option must not be set for a shared subscription');
            }

            $options = $subscription->qualityOfService
                | ($subscription->noLocal ? 0x04 : 0)
                | ($subscription->retainAsPublished ? 0x08 : 0)
                | ($subscription->retainHandling->value << 4);

            $payload .= Wire::encodeUtf8String($subscription->topicFilter, 'subscription topic filter')
                . chr($options);
        }

        return Wire::encodeTwoByteInteger($packet->packetId) . $encoder->finish() . $payload;
    }

    /**
     * Decodes the variable header and payload of a SUBSCRIBE packet.
     */
    private function decodeSubscribeBody(string $body): SubscribePacket
    {
        $reader   = new WireReader($body);
        $packetId = $reader->readTwoByteInteger('SUBSCRIBE packet identifier');

        if ($packetId === 0) {
            throw new ProtocolViolationException('A SUBSCRIBE packet identifier must not be zero');
        }

        $bag                    = PropertyDecoder::readSection($reader, PropertyContext::SUBSCRIBE, 'SUBSCRIBE');
        $subscriptionIdentifier = $bag->getInt(PropertyIdentifier::SUBSCRIPTION_IDENTIFIER);
        $subscriptions          = [];

        while ($reader->remaining() > 0) {
            $topicFilter = $reader->readUtf8String('subscription topic filter');
            Wire::validateTopicFilter($topicFilter);

            $options = $reader->readByte('subscription options');

            if (($options & 0xC0) !== 0) {
                throw new InvalidMessageException('The reserved subscription option bits must be zero.');
            }

            $qualityOfService = $options & 0x03;

            if ($qualityOfService === 3) {
                throw new ProtocolViolationException('The subscription quality of service must not be 3');
            }

            $retainHandlingValue = ($options >> 4) & 0x03;

            if ($retainHandlingValue === 3) {
                throw new ProtocolViolationException('The subscription retain handling must not be 3');
            }

            $noLocal = ($options & 0x04) !== 0;

            if ($noLocal && str_starts_with($topicFilter, '$share/')) {
                throw new ProtocolViolationException('The no local option must not be set for a shared subscription');
            }

            $subscriptions[] = new SubscriptionTopic(
                $topicFilter,
                $qualityOfService,
                $noLocal,
                ($options & 0x08) !== 0,
                RetainHandling::from($retainHandlingValue)
            );
        }

        if ($subscriptions === []) {
            throw new ProtocolViolationException('A SUBSCRIBE packet requires at least one topic filter');
        }

        return new SubscribePacket($packetId, $subscriptions, $subscriptionIdentifier, $bag->getUserProperties());
    }

    /**
     * Encodes the variable header and payload of a SUBACK packet.
     */
    private function encodeSubAckBody(SubAckPacket $packet): string
    {
        $this->assertRange($packet->packetId, 1, 65_535, 'SUBACK packet identifier');

        if ($packet->reasonCodes === []) {
            throw new ProtocolViolationException('A SUBACK packet requires at least one reason code');
        }

        $payload = '';

        foreach ($packet->reasonCodes as $reasonCode) {
            if (!$reasonCode instanceof ReasonCode) {
                throw new ProtocolViolationException('A SUBACK reason code must be a ReasonCode');
            }

            ReasonCodeValidator::assertValid(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT, $reasonCode);
            $payload .= chr($reasonCode->value);
        }

        return Wire::encodeTwoByteInteger($packet->packetId)
            . $this->encodeReasonCodeProperties(PropertyContext::SUBACK, $packet->reasonString, $packet->userProperties)
            . $payload;
    }

    /**
     * Decodes the variable header and payload of a SUBACK packet.
     */
    private function decodeSubAckBody(string $body): SubAckPacket
    {
        $reader   = new WireReader($body);
        $packetId = $reader->readTwoByteInteger('SUBACK packet identifier');

        if ($packetId === 0) {
            throw new ProtocolViolationException('A SUBACK packet identifier must not be zero');
        }

        $bag         = PropertyDecoder::readSection($reader, PropertyContext::SUBACK, 'SUBACK');
        $reasonCodes = $this->readReasonCodeList($reader, MessageType::SUBSCRIBE_ACKNOWLEDGEMENT, 'SUBACK');

        $reader->assertConsumed('SUBACK packet');

        return new SubAckPacket(
            $packetId,
            $reasonCodes,
            $bag->getString(PropertyIdentifier::REASON_STRING),
            $bag->getUserProperties()
        );
    }

    /**
     * Encodes the variable header and payload of an UNSUBSCRIBE packet.
     */
    private function encodeUnsubscribeBody(UnsubscribePacket $packet): string
    {
        $this->assertRange($packet->packetId, 1, 65_535, 'UNSUBSCRIBE packet identifier');

        if ($packet->topicFilters === []) {
            throw new ProtocolViolationException('An UNSUBSCRIBE packet requires at least one topic filter');
        }

        $encoder = new PropertyEncoder(PropertyContext::UNSUBSCRIBE);
        $this->addUserProperties($encoder, $packet->userProperties);

        $payload = '';

        foreach ($packet->topicFilters as $topicFilter) {
            if (!is_string($topicFilter)) {
                throw new ProtocolViolationException('An UNSUBSCRIBE topic filter must be a string');
            }

            Wire::validateTopicFilter($topicFilter);
            $payload .= Wire::encodeUtf8String($topicFilter, 'unsubscribe topic filter');
        }

        return Wire::encodeTwoByteInteger($packet->packetId) . $encoder->finish() . $payload;
    }

    /**
     * Decodes the variable header and payload of an UNSUBSCRIBE packet.
     */
    private function decodeUnsubscribeBody(string $body): UnsubscribePacket
    {
        $reader   = new WireReader($body);
        $packetId = $reader->readTwoByteInteger('UNSUBSCRIBE packet identifier');

        if ($packetId === 0) {
            throw new ProtocolViolationException('An UNSUBSCRIBE packet identifier must not be zero');
        }

        $bag          = PropertyDecoder::readSection($reader, PropertyContext::UNSUBSCRIBE, 'UNSUBSCRIBE');
        $topicFilters = [];

        while ($reader->remaining() > 0) {
            $topicFilter = $reader->readUtf8String('unsubscribe topic filter');
            Wire::validateTopicFilter($topicFilter);
            $topicFilters[] = $topicFilter;
        }

        if ($topicFilters === []) {
            throw new ProtocolViolationException('An UNSUBSCRIBE packet requires at least one topic filter');
        }

        $reader->assertConsumed('UNSUBSCRIBE packet');

        return new UnsubscribePacket($packetId, $topicFilters, $bag->getUserProperties());
    }

    /**
     * Encodes the variable header and payload of an UNSUBACK packet.
     */
    private function encodeUnsubAckBody(UnsubAckPacket $packet): string
    {
        $this->assertRange($packet->packetId, 1, 65_535, 'UNSUBACK packet identifier');

        if ($packet->reasonCodes === []) {
            throw new ProtocolViolationException('An UNSUBACK packet requires at least one reason code');
        }

        $payload = '';

        foreach ($packet->reasonCodes as $reasonCode) {
            if (!$reasonCode instanceof ReasonCode) {
                throw new ProtocolViolationException('An UNSUBACK reason code must be a ReasonCode');
            }

            ReasonCodeValidator::assertValid(MessageType::UNSUBSCRIBE_ACKNOWLEDGEMENT, $reasonCode);
            $payload .= chr($reasonCode->value);
        }

        return Wire::encodeTwoByteInteger($packet->packetId)
            . $this->encodeReasonCodeProperties(PropertyContext::UNSUBACK, $packet->reasonString, $packet->userProperties)
            . $payload;
    }

    /**
     * Decodes the variable header and payload of an UNSUBACK packet.
     */
    private function decodeUnsubAckBody(string $body): UnsubAckPacket
    {
        $reader   = new WireReader($body);
        $packetId = $reader->readTwoByteInteger('UNSUBACK packet identifier');

        if ($packetId === 0) {
            throw new ProtocolViolationException('An UNSUBACK packet identifier must not be zero');
        }

        $bag         = PropertyDecoder::readSection($reader, PropertyContext::UNSUBACK, 'UNSUBACK');
        $reasonCodes = $this->readReasonCodeList($reader, MessageType::UNSUBSCRIBE_ACKNOWLEDGEMENT, 'UNSUBACK');

        $reader->assertConsumed('UNSUBACK packet');

        return new UnsubAckPacket(
            $packetId,
            $reasonCodes,
            $bag->getString(PropertyIdentifier::REASON_STRING),
            $bag->getUserProperties()
        );
    }

    /**
     * Decodes a PINGREQ or PINGRESP packet body.
     */
    private function decodePingBody(string $body, MessageType $type): Packet
    {
        if ($body !== '') {
            throw new InvalidMessageException(sprintf(
                'A %s packet must have a remaining length of zero.',
                $type->value
            ));
        }

        if ($type === MessageType::PING_REQUEST) {
            return new PingReqPacket();
        }

        return new PingRespPacket();
    }

    /**
     * Encodes the variable header of a DISCONNECT packet.
     */
    private function encodeDisconnectBody(DisconnectPacket $packet): string
    {
        ReasonCodeValidator::assertValid(MessageType::DISCONNECT, $packet->reasonCode);

        $hasProperties = $packet->sessionExpiryInterval !== null
            || $packet->reasonString !== null
            || $packet->userProperties !== []
            || $packet->serverReference !== null;

        if (!$hasProperties) {
            if ($packet->reasonCode === ReasonCode::SUCCESS) {
                return '';
            }

            return chr($packet->reasonCode->value);
        }

        $encoder = new PropertyEncoder(PropertyContext::DISCONNECT);

        if ($packet->sessionExpiryInterval !== null) {
            $encoder->add(PropertyIdentifier::SESSION_EXPIRY_INTERVAL, $packet->sessionExpiryInterval);
        }

        if ($packet->reasonString !== null) {
            $encoder->add(PropertyIdentifier::REASON_STRING, $packet->reasonString);
        }

        $this->addUserProperties($encoder, $packet->userProperties);

        if ($packet->serverReference !== null) {
            $encoder->add(PropertyIdentifier::SERVER_REFERENCE, $packet->serverReference);
        }

        return chr($packet->reasonCode->value) . $encoder->finish();
    }

    /**
     * Decodes the variable header of a DISCONNECT packet.
     */
    private function decodeDisconnectBody(string $body): DisconnectPacket
    {
        if ($body === '') {
            return new DisconnectPacket();
        }

        $reader     = new WireReader($body);
        $reasonCode = $this->readReasonCode($reader, MessageType::DISCONNECT);

        if ($reader->remaining() === 0) {
            $reader->assertConsumed('DISCONNECT packet');

            return new DisconnectPacket($reasonCode);
        }

        $bag = PropertyDecoder::readSection($reader, PropertyContext::DISCONNECT, 'DISCONNECT');

        $reader->assertConsumed('DISCONNECT packet');

        return new DisconnectPacket(
            $reasonCode,
            $bag->getInt(PropertyIdentifier::SESSION_EXPIRY_INTERVAL),
            $bag->getString(PropertyIdentifier::REASON_STRING),
            $bag->getUserProperties(),
            $bag->getString(PropertyIdentifier::SERVER_REFERENCE)
        );
    }

    /**
     * Encodes the variable header of an AUTH packet.
     */
    private function encodeAuthBody(AuthPacket $packet): string
    {
        ReasonCodeValidator::assertValid(MessageType::AUTH, $packet->reasonCode);
        $this->assertAuthenticationConsistency(
            $packet->authenticationMethod,
            $packet->authenticationData,
            'AUTH'
        );

        if (($packet->reasonCode === ReasonCode::CONTINUE_AUTHENTICATION
                || $packet->reasonCode === ReasonCode::REAUTHENTICATE)
            && $packet->authenticationMethod === null
        ) {
            throw new ProtocolViolationException('An AUTH continuation or re-authentication requires an authentication method');
        }

        $hasProperties = $packet->authenticationMethod !== null
            || $packet->authenticationData !== null
            || $packet->reasonString !== null
            || $packet->userProperties !== [];

        if (!$hasProperties) {
            if ($packet->reasonCode === ReasonCode::SUCCESS) {
                return '';
            }

            return chr($packet->reasonCode->value);
        }

        $encoder = new PropertyEncoder(PropertyContext::AUTH);

        if ($packet->authenticationMethod !== null) {
            $encoder->add(PropertyIdentifier::AUTHENTICATION_METHOD, $packet->authenticationMethod);
        }

        if ($packet->authenticationData !== null) {
            $encoder->add(PropertyIdentifier::AUTHENTICATION_DATA, $packet->authenticationData);
        }

        if ($packet->reasonString !== null) {
            $encoder->add(PropertyIdentifier::REASON_STRING, $packet->reasonString);
        }

        $this->addUserProperties($encoder, $packet->userProperties);

        return chr($packet->reasonCode->value) . $encoder->finish();
    }

    /**
     * Decodes the variable header of an AUTH packet.
     */
    private function decodeAuthBody(string $body): AuthPacket
    {
        if ($body === '') {
            return new AuthPacket();
        }

        $reader     = new WireReader($body);
        $reasonCode = $this->readReasonCode($reader, MessageType::AUTH);

        $authenticationMethod = null;
        $authenticationData   = null;
        $reasonString         = null;
        $userProperties       = [];

        if ($reader->remaining() > 0) {
            $bag = PropertyDecoder::readSection($reader, PropertyContext::AUTH, 'AUTH');

            $authenticationMethod = $bag->getString(PropertyIdentifier::AUTHENTICATION_METHOD);
            $authenticationData   = $bag->getString(PropertyIdentifier::AUTHENTICATION_DATA);
            $reasonString         = $bag->getString(PropertyIdentifier::REASON_STRING);
            $userProperties       = $bag->getUserProperties();
        }

        $reader->assertConsumed('AUTH packet');

        $this->assertAuthenticationConsistency($authenticationMethod, $authenticationData, 'AUTH');

        if (($reasonCode === ReasonCode::CONTINUE_AUTHENTICATION
                || $reasonCode === ReasonCode::REAUTHENTICATE)
            && $authenticationMethod === null
        ) {
            throw new ProtocolViolationException('An AUTH continuation or re-authentication requires an authentication method');
        }

        return new AuthPacket(
            $reasonCode,
            $authenticationMethod,
            $authenticationData,
            $reasonString,
            $userProperties
        );
    }

    /**
     * Encodes the reason string and user properties shared by SUBACK and UNSUBACK.
     *
     * @param UserProperty[] $userProperties
     */
    private function encodeReasonCodeProperties(
        PropertyContext $context,
        ?string $reasonString,
        array $userProperties,
    ): string
    {
        $encoder = new PropertyEncoder($context);

        if ($reasonString !== null) {
            $encoder->add(PropertyIdentifier::REASON_STRING, $reasonString);
        }

        $this->addUserProperties($encoder, $userProperties);

        return $encoder->finish();
    }

    /**
     * Reads and validates a list of reason codes from the remainder of the reader.
     *
     * @return ReasonCode[]
     */
    private function readReasonCodeList(WireReader $reader, MessageType $type, string $packetName): array
    {
        if ($reader->remaining() === 0) {
            throw new InvalidMessageException(sprintf('The %s packet must contain at least one reason code.', $packetName));
        }

        $reasonCodes = [];

        while ($reader->remaining() > 0) {
            $value      = $reader->readByte($packetName . ' reason code');
            $reasonCode = ReasonCode::tryFrom($value);

            if ($reasonCode === null) {
                throw new ProtocolViolationException(sprintf(
                    'The %s packet contains the unknown reason code 0x%02X',
                    $packetName,
                    $value
                ));
            }

            ReasonCodeValidator::assertValid($type, $reasonCode);
            $reasonCodes[] = $reasonCode;
        }

        return $reasonCodes;
    }

    /**
     * Reads and validates one reason code byte.
     */
    private function readReasonCode(WireReader $reader, MessageType $type): ReasonCode
    {
        $value      = $reader->readByte($type->value . ' reason code');
        $reasonCode = ReasonCode::tryFrom($value);

        if ($reasonCode === null) {
            throw new ProtocolViolationException(sprintf(
                'The %s packet contains the unknown reason code 0x%02X',
                $type->value,
                $value
            ));
        }

        ReasonCodeValidator::assertValid($type, $reasonCode);

        return $reasonCode;
    }

    /**
     * Adds all user properties to the given property encoder.
     *
     * @param mixed[] $userProperties
     */
    private function addUserProperties(PropertyEncoder $encoder, array $userProperties): void
    {
        foreach ($userProperties as $userProperty) {
            if (!$userProperty instanceof UserProperty) {
                throw new ProtocolViolationException('A user property must be a UserProperty instance');
            }

            $encoder->add(PropertyIdentifier::USER_PROPERTY, $userProperty);
        }
    }

    /**
     * Ensures authentication data is only present together with an authentication method.
     */
    private function assertAuthenticationConsistency(
        ?string $authenticationMethod,
        ?string $authenticationData,
        string $packetName,
    ): void
    {
        if ($authenticationData !== null && $authenticationMethod === null) {
            throw new ProtocolViolationException(sprintf(
                'Authentication data in a %s packet requires an authentication method',
                $packetName
            ));
        }
    }

    /**
     * Reads a boolean property value from the bag, if present.
     */
    private function bagBool(PropertyBag $bag, PropertyIdentifier $identifier): ?bool
    {
        if (!$bag->has($identifier)) {
            return null;
        }

        return $bag->getInt($identifier) === 1;
    }

    /**
     * Ensures an integer field is within the given inclusive range.
     */
    private function assertRange(int $value, int $minimum, int $maximum, string $field): void
    {
        if ($value < $minimum || $value > $maximum) {
            throw new ProtocolViolationException(sprintf(
                'The %s must be in the range of %d to %d, got %d',
                $field,
                $minimum,
                $maximum,
                $value
            ));
        }
    }

    /**
     * Frames a packet body with the fixed header.
     */
    private function frame(MessageType $type, int $flags, string $body): string
    {
        return chr(($this->nibbleFor($type) << 4) | ($flags & 0x0F))
            . Wire::encodeVariableByteInteger(strlen($body))
            . $body;
    }

    /**
     * Validates the fixed header flags for the given packet type.
     */
    private function assertHeaderFlags(MessageType $type, int $flags): void
    {
        if ($type === MessageType::PUBLISH) {
            $qualityOfService = ($flags >> 1) & 0x03;

            if ($qualityOfService === 3) {
                throw new InvalidMessageException('The PUBLISH fixed header contains an invalid QoS of 3.');
            }

            if ($qualityOfService === 0 && ($flags & 0x08) !== 0) {
                throw new InvalidMessageException('The DUP fixed header flag must be zero for QoS 0 PUBLISH packets.');
            }

            return;
        }

        $expected = match ($type) {
            MessageType::PUBLISH_RELEASE,
            MessageType::SUBSCRIBE,
            MessageType::UNSUBSCRIBE => 0x02,
            default                  => 0x00,
        };

        if ($flags !== $expected) {
            throw new InvalidMessageException(sprintf(
                'The %s fixed header flags must be 0x%X, got 0x%X.',
                $type->value,
                $expected,
                $flags
            ));
        }
    }

    /**
     * Maps a fixed header packet type nibble to the message type.
     */
    private function messageTypeFromNibble(int $nibble): MessageType
    {
        return match ($nibble) {
            1  => MessageType::CONNECT,
            2  => MessageType::CONNECT_ACKNOWLEDGEMENT,
            3  => MessageType::PUBLISH,
            4  => MessageType::PUBLISH_ACKNOWLEDGEMENT,
            5  => MessageType::PUBLISH_RECEIPT,
            6  => MessageType::PUBLISH_RELEASE,
            7  => MessageType::PUBLISH_COMPLETE,
            8  => MessageType::SUBSCRIBE,
            9  => MessageType::SUBSCRIBE_ACKNOWLEDGEMENT,
            10 => MessageType::UNSUBSCRIBE,
            11 => MessageType::UNSUBSCRIBE_ACKNOWLEDGEMENT,
            12 => MessageType::PING_REQUEST,
            13 => MessageType::PING_RESPONSE,
            14 => MessageType::DISCONNECT,
            15 => MessageType::AUTH,
            default => throw new InvalidMessageException(sprintf(
                'The MQTT control packet type [%d] is reserved or invalid.',
                $nibble
            )),
        };
    }

    /**
     * Returns the fixed header packet type nibble for the given message type.
     */
    private function nibbleFor(MessageType $type): int
    {
        return match ($type) {
            MessageType::CONNECT                     => 1,
            MessageType::CONNECT_ACKNOWLEDGEMENT     => 2,
            MessageType::PUBLISH                     => 3,
            MessageType::PUBLISH_ACKNOWLEDGEMENT     => 4,
            MessageType::PUBLISH_RECEIPT             => 5,
            MessageType::PUBLISH_RELEASE             => 6,
            MessageType::PUBLISH_COMPLETE            => 7,
            MessageType::SUBSCRIBE                   => 8,
            MessageType::SUBSCRIBE_ACKNOWLEDGEMENT   => 9,
            MessageType::UNSUBSCRIBE                 => 10,
            MessageType::UNSUBSCRIBE_ACKNOWLEDGEMENT => 11,
            MessageType::PING_REQUEST                => 12,
            MessageType::PING_RESPONSE               => 13,
            MessageType::DISCONNECT                  => 14,
            MessageType::AUTH                        => 15,
        };
    }
}
