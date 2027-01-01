<?php

declare(strict_types=1);

namespace PhpMqtt\Client\MessageProcessors;

use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Message;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Mqtt3ProtocolVersion;

/**
 * This message processor implements the MQTT protocol version 3.1.1.
 *
 * @package PhpMqtt\Client\MessageProcessors
 */
class Mqtt311MessageProcessor extends Mqtt31MessageProcessor
{
    /**
     * MQTT 3.1.1 reserves all four UNSUBSCRIBE flags, including on retransmission.
     */
    public function buildUnsubscribeMessage(int $messageId, array $topics, bool $isDuplicate = false): string
    {
        return parent::buildUnsubscribeMessage($messageId, $topics, false);
    }

    /**
     * MQTT 3.1.1 reserves the SUBSCRIBE DUP flag and requires zero in the fixed header.
     */
    public function buildSubscribeMessage(int $messageId, array $subscriptions, bool $isDuplicate = false): string
    {
        return parent::buildSubscribeMessage($messageId, $subscriptions, false);
    }

    /**
     * MQTT 3.1.1 fixes PUBREL flags to 0010; the DUP flag is not used for retransmission.
     */
    public function buildPublishReleaseMessage(int $messageId, bool $isDuplicate = false): string
    {
        return parent::buildPublishReleaseMessage($messageId, false);
    }

    /**
     * {@inheritDoc}
     */
    protected function enforcesReservedFixedHeaderFlags(): bool
    {
        return true;
    }

    /**
     * {@inheritDoc}
     */
    protected function validateConnectAcknowledgementFlags(int $acknowledgeFlags, int $errorCode): void
    {
        if (($acknowledgeFlags & 0xFE) !== 0) {
            throw new ProtocolViolationException('The CONNACK reserved acknowledge flags must be zero.');
        }

        if ($errorCode !== 0x00 && ($acknowledgeFlags & 0x01) !== 0) {
            throw new ProtocolViolationException('A failed CONNACK must not set the session present flag.');
        }
    }

    /**
     * {@inheritDoc}
     */
    protected function getEncodedProtocolNameAndVersion(): string
    {
        return $this->buildLengthPrefixedString('MQTT') . chr(0x04); // protocol version (4)
    }

    /**
     * {@inheritDoc}
     */
    protected function getConnectProtocolVersion(): Mqtt3ProtocolVersion
    {
        return Mqtt3ProtocolVersion::MQTT_3_1_1;
    }

    /**
     * {@inheritDoc}
     */
    protected function parseAndValidateSubscribeAcknowledgementMessage(string $data): Message
    {
        if (strlen($data) < 3) {
            $this->logger->notice('Received invalid subscribe acknowledgement from the broker.');
            throw new InvalidMessageException('Received invalid subscribe acknowledgement from the broker.');
        }

        $messageId = $this->decodePacketIdentifier($this->pop(buffer: $data, limit: 2), 'SUBACK');

        // Parse and validate the QoS acknowledgements.
        $acknowledgements = array_map(callback: 'ord', array: str_split($data));
        foreach ($acknowledgements as $acknowledgement) {
            if (!in_array($acknowledgement, [0, 1, 2, 128])) {
                throw new InvalidMessageException('Received subscribe acknowledgement with invalid QoS values from the broker.');
            }
        }

        return (new Message(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT))
            ->setMessageId($messageId)
            ->setAcknowledgedQualityOfServices($acknowledgements);
    }

    /**
     * Returns the Session Present flag from a validated CONNACK, if supported.
     */
    public function getSessionPresentFlag(string $message): ?bool
    {
        return (bool) (ord($message[2]) & 1);
    }
}
