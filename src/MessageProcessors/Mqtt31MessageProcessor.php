<?php

declare(strict_types=1);

namespace PhpMqtt\Client\MessageProcessors;

use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Contracts\MessageProcessor;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Message;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\Protocol\Mqtt3\ConnectValidator;
use PhpMqtt\Client\Protocol\Mqtt3\Wire;
use Psr\Log\LoggerInterface;

/**
 * This message processor implements the MQTT protocol version 3.1.
 *
 * @package PhpMqtt\Client\MessageProcessors
 */
class Mqtt31MessageProcessor extends BaseMessageProcessor implements MessageProcessor
{
    /**
     * Creates a new message processor instance which supports version 3.1 of the MQTT protocol.
     */
    public function __construct(private string $clientId, LoggerInterface $logger)
    {
        parent::__construct($logger);
    }

    /**
     * {@inheritDoc}
     */
    public function tryFindMessageInBuffer(string $buffer, int $bufferLength, ?string &$message = null, int &$requiredBytes = -1): bool
    {
        return $this->tryFindMessageInBufferAtOffset($buffer, $bufferLength, $message, $requiredBytes);
    }

    /**
     * Offset-aware variant of {@see tryFindMessageInBuffer()}.
     *
     * The optional offset allows reading from a consumed prefix of the buffer without copying
     * the remaining bytes first. In that case {@see $bufferLength} is the number of unread bytes
     * starting at {@see $offset}. Invalid bounds are treated as "no message found" rather than
     * reading outside the supplied buffer.
     */
    public function tryFindMessageInBufferAtOffset(
        string $buffer,
        int $bufferLength,
        ?string &$message = null,
        int &$requiredBytes = -1,
        int $offset = 0,
    ): bool
    {
        $bufferSize = strlen($buffer);

        if ($bufferLength < 0 || $offset < 0 || $offset > $bufferSize || $bufferLength > $bufferSize - $offset) {
            return false;
        }

        // If we received no input, we can return immediately without doing work.
        if ($bufferLength === 0) {
            return false;
        }

        // If we received not at least the fixed header with one length indicating byte,
        // we know that there can't be a valid message in the buffer. So we return early.
        if ($bufferLength < 2) {
            return false;
        }

        // Read the remaining length starting at the second byte of the message.
        $byteIndex       = $offset + 1;
        $remainingLength = 0;
        if (!$this->decodeRemainingLength($buffer, $offset + $bufferLength, $byteIndex, $remainingLength)) {
            return false;
        }

        // At this point, we can now tell whether the remaining length amount of bytes are available
        // or not. If not, we return the amount of bytes required for the message to be complete.
        $requiredBufferLength = ($byteIndex - $offset) + $remainingLength;
        if ($requiredBufferLength > $bufferLength) {
            $requiredBytes = $requiredBufferLength;
            return false;
        }

        // Now that we have a full message in the buffer, we can set the output and return.
        $message = substr(string: $buffer, offset: $offset, length: $requiredBufferLength);
        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function buildConnectMessage(ConnectionSettings $connectionSettings, bool $useCleanSession = false): string
    {
        ConnectValidator::validate(
            $this->clientId,
            $connectionSettings,
            $this->getConnectProtocolVersion(),
            $useCleanSession
        );

        // The protocol name and version.
        $buffer = $this->getEncodedProtocolNameAndVersion();

        // Build connection flags based on the connection settings.
        $buffer .= chr($this->buildConnectionFlags($connectionSettings, $useCleanSession));

        // Encode and add the keep alive interval.
        $buffer .= chr($connectionSettings->getKeepAliveInterval() >> 8);
        $buffer .= chr($connectionSettings->getKeepAliveInterval() & 0xff);

        // Encode and add the client identifier.
        $buffer .= $this->buildLengthPrefixedString($this->clientId);

        // Encode and add the last will topic and message, if configured.
        if ($connectionSettings->hasLastWill()) {
            $buffer .= $this->buildLengthPrefixedString($connectionSettings->getLastWillTopic());
            $buffer .= $this->buildLengthPrefixedString($connectionSettings->getLastWillMessage());
        }

        // Encode and add the credentials, if configured.
        if ($connectionSettings->getUsername() !== null) {
            $buffer .= $this->buildLengthPrefixedString($connectionSettings->getUsername());
        }
        if ($connectionSettings->getPassword() !== null) {
            $buffer .= $this->buildLengthPrefixedString($connectionSettings->getPassword());
        }

        // The header consists of the message type 0x10 and the length.
        $header = chr(0x10) . $this->encodeMessageLength(strlen($buffer));

        return $header . $buffer;
    }

    /**
     * Returns the encoded protocol name and version, ready to be sent as part of the CONNECT message.
     */
    protected function getEncodedProtocolNameAndVersion(): string
    {
        return $this->buildLengthPrefixedString('MQIsdp') . chr(0x03); // protocol version (3)
    }

    /**
     * Returns the MQTT 3 protocol version used by this processor.
     */
    protected function getConnectProtocolVersion(): Mqtt3ProtocolVersion
    {
        return Mqtt3ProtocolVersion::MQTT_3_1;
    }

    /**
     * Builds the connection flags from the inputs and settings.
     *
     * The bit structure of the connection flags is as follows:
     *   0 - reserved
     *   1 - clean session flag
     *   2 - last will flag
     *   3 - QoS flag (1)
     *   4 - QoS flag (2)
     *   5 - retain last will flag
     *   6 - password flag
     *   7 - username flag
     *
     * @link http://public.dhe.ibm.com/software/dw/webservices/ws-mqtt/mqtt-v3r1.html#connect MQTT 3.1 Spec
     */
    protected function buildConnectionFlags(ConnectionSettings $connectionSettings, bool $useCleanSession = false): int
    {
        $flags = 0;

        if ($useCleanSession) {
            $this->logger->debug('Using the [clean session] flag for the connection.');
            $flags += 1 << 1;
        }

        if ($connectionSettings->hasLastWill()) {
            $this->logger->debug('Using the [will] flag for the connection.');
            $flags += 1 << 2;

            if ($connectionSettings->getLastWillQualityOfService() > QualityOfService::AT_MOST_ONCE) {
                $this->logger->debug(message: 'Using last will QoS level [{qos}] for the connection.', context: [
                    'qos' => $connectionSettings->getLastWillQualityOfService(),
                ]);
                $flags += $connectionSettings->getLastWillQualityOfService() << 3;
            }

            if ($connectionSettings->shouldRetainLastWill()) {
                $this->logger->debug('Using the [retain last will] flag for the connection.');
                $flags += 1 << 5;
            }
        }

        if ($connectionSettings->getPassword() !== null) {
            $this->logger->debug('Using the [password] flag for the connection.');
            $flags += 1 << 6;
        }

        if ($connectionSettings->getUsername() !== null) {
            $this->logger->debug('Using the [username] flag for the connection.');
            $flags += 1 << 7;
        }

        return $flags;
    }

    /**
     * {@inheritDoc}
     */
    public function handleConnectAcknowledgement(string $message): void
    {
        if (strlen($message) < 1 || ($messageType = ord($message[0]) >> 4) !== 2) {
            $this->logger->error(
                message: 'Expected connect acknowledgement; received a different response.',
                context: ['messageType' => $messageType ?? null]
            );

            throw new ConnectingToBrokerFailedException(
                code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED,
                error: 'A connection could not be established. Expected connect acknowledgement; received a different response else.'
            );
        }

        if ($this->enforcesReservedFixedHeaderFlags() && $message[0] !== "\x20") {
            throw new ProtocolViolationException('The CONNACK fixed header flags must be zero.');
        }

        if (strlen($message) !== 4 || $message[1] !== "\x02") {
            throw new InvalidMessageException('Received malformed connect acknowledgement from the broker.');
        }

        $acknowledgeFlags = ord($message[2]);
        $errorCode        = ord($message[3]);

        $this->validateConnectAcknowledgementFlags($acknowledgeFlags, $errorCode);

        if ($errorCode > 0x05) {
            throw new InvalidMessageException(sprintf(
                'Received connect acknowledgement with reserved return code [0x%02X].',
                $errorCode
            ));
        }

        $logContext = ['errorCode' => sprintf('0x%02X', $errorCode)];

        switch ($errorCode) {
            case 0x00:
                $this->logger->info(message: 'Connection with broker established successfully.', context: $logContext);
                break;

            case 0x01:
                $this->logger->error(message: 'The broker does not support MQTT v3.1.', context: $logContext);
                throw new ConnectingToBrokerFailedException(
                    code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_PROTOCOL_VERSION,
                    error: 'The configured broker does not support MQTT v3.1.'
                );

            case 0x02:
                $this->logger->error(message: 'The broker rejected the sent identifier.', context: $logContext);
                throw new ConnectingToBrokerFailedException(
                    code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_IDENTIFIER_REJECTED,
                    error: 'The configured broker rejected the sent identifier.'
                );

            case 0x03:
                $this->logger->error(message: 'The broker is currently unavailable.', context: $logContext);
                throw new ConnectingToBrokerFailedException(
                    code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_BROKER_UNAVAILABLE,
                    error: 'The configured broker is currently unavailable.'
                );

            case 0x04:
                $this->logger->error(message: 'The broker reported the credentials as invalid.', context: $logContext);
                throw new ConnectingToBrokerFailedException(
                    code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_INVALID_CREDENTIALS,
                    error: 'The configured broker reported the credentials as invalid.'
                );

            case 0x05:
                $this->logger->error(message: 'The broker responded with unauthorized.', context: $logContext);
                throw new ConnectingToBrokerFailedException(
                    code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_UNAUTHORIZED,
                    error: 'The configured broker responded with unauthorized.'
                );

            default:
                $this->logger->error(message: 'The broker responded with an invalid error code [{errorCode}].', context: $logContext);
                throw new ConnectingToBrokerFailedException(
                    code: ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED,
                    error: 'The configured broker responded with an invalid error code. A connection could not be established.'
                );
        }
    }

    /**
     * Builds a ping request message.
     */
    public function buildPingRequestMessage(): string
    {
        // The message consists of the command 0xc0 and the length 0.
        return chr(0xc0) . chr(0x00);
    }

    /**
     * Builds a ping response message.
     */
    public function buildPingResponseMessage(): string
    {
        // The message consists of the command 0xd0 and the length 0.
        return chr(0xd0) . chr(0x00);
    }

    /**
     * Builds a disconnect message.
     */
    public function buildDisconnectMessage(): string
    {
        // The message consists of the command 0xe0 and the length 0.
        return chr(0xe0) . chr(0x00);
    }

    /**
     * {@inheritDoc}
     */
    public function buildSubscribeMessage(int $messageId, array $subscriptions, bool $isDuplicate = false): string
    {
        if ($subscriptions === []) {
            throw new \InvalidArgumentException('The SUBSCRIBE message must contain at least one topic filter.');
        }

        // Encode the message id, it always consists of two bytes.
        $buffer = $this->encodeMessageId($messageId);

        foreach ($subscriptions as $subscription) {
            Wire::assertTopicFilter($subscription->topicFilter, 'topic filter');

            // Encode the topic as length prefixed string.
            $buffer .= $this->buildLengthPrefixedString($subscription->topicFilter);

            // Encode the quality of service level.
            $buffer .= chr($subscription->qualityOfService);
        }

        // The header consists of the message type 0x82, optional DUP flag and the length.
        $command = 0x82 | ($isDuplicate ? 1 << 3 : 0);
        $header  = chr($command) . $this->encodeMessageLength(strlen($buffer));

        return $header . $buffer;
    }

    /**
     * {@inheritDoc}
     */
    public function buildUnsubscribeMessage(int $messageId, array $topics, bool $isDuplicate = false): string
    {
        if ($topics === []) {
            throw new \InvalidArgumentException('The UNSUBSCRIBE message must contain at least one topic filter.');
        }

        // Encode the message id, it always consists of two bytes.
        $buffer = $this->encodeMessageId($messageId);

        foreach ($topics as $topic) {
            Wire::assertTopicFilter($topic, 'topic filter');

            // Encode the topic as length prefixed string.
            $buffer .= $this->buildLengthPrefixedString($topic);
        }

        // The header consists of the message type 0xa2 and the length.
        // Additionally, the first byte may contain the duplicate flag.
        $command = 0xa2 | ($isDuplicate ? 1 << 3 : 0);
        $header  = chr($command) . $this->encodeMessageLength(strlen($buffer));

        return $header . $buffer;
    }

    /**
     * {@inheritDoc}
     */
    public function buildPublishMessage(
        string $topic,
        string $message,
        int $qualityOfService,
        bool $retain,
        ?int $messageId = null,
        bool $isDuplicate = false,
    ): string
    {
        Wire::assertTopicName($topic);

        // Encode the topic as length prefixed string.
        $buffer = $this->buildLengthPrefixedString($topic);

        // Encode the message id for QoS levels above zero only. It always consists of two bytes.
        // A QoS 0 PUBLISH packet must not contain a Packet Identifier (MQTT-2.3.1-5).
        if ($qualityOfService > QualityOfService::AT_MOST_ONCE && $messageId !== null) {
            $buffer .= $this->encodeMessageId($messageId);
        }

        // Add the message without encoding.
        $buffer .= $message;

        // Encode the command with supported flags.
        $command = 0x30;
        if ($retain) {
            $command += 1 << 0;
        }
        if ($qualityOfService > QualityOfService::AT_MOST_ONCE) {
            $command += $qualityOfService << 1;
        }
        if ($qualityOfService > QualityOfService::AT_MOST_ONCE && $isDuplicate) {
            $command += 1 << 3;
        }

        // Build the header from the command and the encoded message length.
        $header = chr($command) . $this->encodeMessageLength(strlen($buffer));

        return $header . $buffer;
    }

    /**
     * {@inheritDoc}
     */
    public function buildPublishAcknowledgementMessage(int $messageId): string
    {
        return chr(0x40) . chr(0x02) . $this->encodeMessageId($messageId);
    }

    /**
     * {@inheritDoc}
     */
    public function buildPublishReceivedMessage(int $messageId): string
    {
        return chr(0x50) . chr(0x02) . $this->encodeMessageId($messageId);
    }

    /**
     * {@inheritDoc}
     */
    public function buildPublishReleaseMessage(int $messageId, bool $isDuplicate = false): string
    {
        $command = 0x62 | ($isDuplicate ? 1 << 3 : 0);

        return chr($command) . chr(0x02) . $this->encodeMessageId($messageId);
    }

    /**
     * {@inheritDoc}
     */
    public function buildPublishCompleteMessage(int $messageId): string
    {
        return chr(0x70) . chr(0x02) . $this->encodeMessageId($messageId);
    }

    /**
     * {@inheritDoc}
     */
    public function parseAndValidateMessage(string $message): ?Message
    {
        $qualityOfService = QualityOfService::AT_MOST_ONCE;
        $retained         = false;
        $data             = '';
        $result           = $this->tryDecodeMessage($message, $command, $qualityOfService, $retained, $data);

        if ($result === false) {
            throw new InvalidMessageException('The passed message could not be decoded.');
        }

        // Ensure the command is supported by this version of the protocol.
        if ($command <= 0 || $command >= 15) {
            $this->logger->error(message: 'Reserved command received from the broker. Supported are commands (including) 1-14.', context: [
                'command' => $command,
            ]);
            throw new InvalidMessageException('A reserved command has been used in the message.');
        }

        // Then handle the command accordingly.
        switch ($command) {
            case 0x02:
                throw new ProtocolViolationException('Unexpected connection acknowledgement.');

            case 0x03:
                return $this->parseAndValidatePublishMessage($data, $qualityOfService, $retained);

            case 0x04:
                return $this->parseAndValidatePublishAcknowledgementMessage($data);

            case 0x05:
                return $this->parseAndValidatePublishReceiptMessage($data);

            case 0x06:
                return $this->parseAndValidatePublishReleaseMessage($data);

            case 0x07:
                return $this->parseAndValidatePublishCompleteMessage($data);

            case 0x09:
                return $this->parseAndValidateSubscribeAcknowledgementMessage($data);

            case 0x0b:
                return $this->parseAndValidateUnsubscribeAcknowledgementMessage($data);

            case 0x0d:
                return $this->parseAndValidatePingAcknowledgementMessage($data);

            default:
                $this->logger->error(message: 'Received message with unsupported command [{command}].', context: ['command' => $command]);

                throw new ProtocolViolationException(sprintf(
                    'Received unexpected control packet of type [%d] from the broker.',
                    $command
                ));
        }
    }

    /**
     * Attempt to decode the given message. If successful, the result is true and the reference
     * parameters are set accordingly. Otherwise, false is returned and the reference parameters
     * remain untouched.
     */
    protected function tryDecodeMessage(
        string $message,
        ?int &$command = null,
        ?int &$qualityOfService = null,
        ?bool &$retained = null,
        ?string &$data = null
    ): bool
    {
        // If we received no input, we can return immediately without doing work.
        if (strlen($message) === 0) {
            return false;
        }

        // If we received not at least the fixed header with one length indicating byte,
        // we know that there can't be a valid message in the buffer. So we return early.
        if (strlen($message) < 2) {
            return false;
        }

        // Read the first byte of a message (command and flags).
        $byte             = $message[0];
        $command          = ord($byte) >> 4;
        $qualityOfService = (ord($byte) & 0x06) >> 1;
        $retained         = (bool) (ord($byte) & 0x01);

        // Validate the fixed-header flags before interpreting the packet body.
        $this->assertValidFixedHeaderFlags($command, ord($byte));

        // Read the remaining length starting at the second byte of the message.
        $byteIndex       = 1;
        $remainingLength = 0;
        if (!$this->decodeRemainingLength($message, strlen($message), $byteIndex, $remainingLength)) {
            return false;
        }

        // At this point, we can now tell whether the remaining length amount of bytes are available
        // or not. If not, the message is incomplete.
        $requiredBytes = $byteIndex + $remainingLength;
        if ($requiredBytes > strlen($message)) {
            return false;
        }

        // Set the output data based on the calculated bytes.
        $data = substr($message, $byteIndex, $remainingLength);

        return true;
    }

    /**
     * Decodes the variable-length Remaining Length field starting at byte one.
     *
     * Returns false when the available data does not yet contain the complete field.
     *
     * @throws InvalidMessageException If the Remaining Length field is malformed.
     */
    private function decodeRemainingLength(
        string $message,
        int $length,
        int &$byteIndex,
        int &$remainingLength
    ): bool
    {
        $remainingLength = 0;
        $multiplier      = 1;
        $bytesRead       = 0;
        $lastByte        = 0;

        while (true) {
            if ($byteIndex >= $length) {
                return false;
            }

            $lastByte         = ord($message[$byteIndex]);
            $remainingLength += ($lastByte & 0x7F) * $multiplier;
            $byteIndex++;
            $bytesRead++;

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

        return true;
    }

    /**
     * Validates the fixed-header flag nibble for the given control packet type.
     *
     * @throws ProtocolViolationException If the flags are invalid for the packet type.
     */
    private function assertValidFixedHeaderFlags(int $command, int $firstByte): void
    {
        $flags = $firstByte & 0x0F;

        if ($command === 3) {
            $qualityOfService = ($flags >> 1) & 0x03;

            if ($qualityOfService === 3) {
                throw new ProtocolViolationException('The PUBLISH fixed header contains an invalid QoS of 3.');
            }

            if ($qualityOfService === QualityOfService::AT_MOST_ONCE && ($flags & 0x08) !== 0) {
                throw new ProtocolViolationException('The DUP flag must be zero for QoS 0 PUBLISH packets.');
            }

            return;
        }

        if ($command === 6) {
            // MQTT 3.1 carries QoS 1 in bits 2-1 of PUBREL; DUP and RETAIN are unused or
            // retransmission hints there, while MQTT 3.1.1 reserves the full flag nibble.
            if (($flags & 0x06) !== 0x02) {
                throw new ProtocolViolationException('The PUBREL fixed header must use QoS level 1.');
            }

            if ($this->enforcesReservedFixedHeaderFlags() && $flags !== 0x02) {
                throw new ProtocolViolationException('The PUBREL fixed header flags must be 0x2.');
            }

            return;
        }

        if (!$this->enforcesReservedFixedHeaderFlags()) {
            return;
        }

        $expected = in_array($command, [8, 10], true) ? 0x02 : 0x00;

        if ($flags !== $expected) {
            throw new ProtocolViolationException(sprintf(
                'The fixed header flags [0x%X] are invalid for control packet type [%d].',
                $flags,
                $command
            ));
        }
    }

    /**
     * Determines whether the protocol version requires reserved fixed-header flag bits to be zero.
     */
    protected function enforcesReservedFixedHeaderFlags(): bool
    {
        return false;
    }

    /**
     * Validates CONNACK acknowledge flags and session-present semantics for the protocol version.
     *
     * MQTT 3.1 accepts reserved CONNACK acknowledge flags; MQTT 3.1.1 overrides this hook
     * to enforce the reserved bit and session-present rules.
     */
    protected function validateConnectAcknowledgementFlags(int $acknowledgeFlags, int $errorCode): void // NOSONAR - intentional no-op hook.
    {
    }

    /**
     * Decodes a packet identifier and rejects the reserved zero value.
     *
     * @throws ProtocolViolationException If the packet identifier is zero.
     */
    protected function decodePacketIdentifier(string $encodedMessageId, string $packetName): int
    {
        $messageId = $this->decodeMessageId($encodedMessageId);

        if ($messageId === 0) {
            throw new ProtocolViolationException(sprintf(
                'The %s packet identifier must not be zero.',
                $packetName
            ));
        }

        return $messageId;
    }

    /**
     * Parses a received published message. The data contains the whole message except the
     * fixed header with command and length. The message structure is:
     *
     *   [topic-length:topic:message]+
     */
    protected function parseAndValidatePublishMessage(string $data, int $qualityOfServiceLevel, bool $retained): ?Message
    {
        if (strlen($data) < 2) {
            throw new ProtocolViolationException('The PUBLISH packet is truncated.');
        }

        $topicLength = (ord($data[0]) << 8) + ord($data[1]);

        if ($topicLength + 2 > strlen($data)) {
            throw new ProtocolViolationException('The PUBLISH topic exceeds the packet length.');
        }

        $topic   = substr(string: $data, offset: 2, length: $topicLength);
        $content = substr($data, ($topicLength + 2));

        try {
            Wire::assertTopicName($topic, 'PUBLISH topic name');
        } catch (\InvalidArgumentException $e) {
            throw new ProtocolViolationException(rtrim($e->getMessage(), '.'));
        }

        $message = new Message(MessageType::PUBLISH, $qualityOfServiceLevel, $retained);

        if ($qualityOfServiceLevel > QualityOfService::AT_MOST_ONCE) {
            if (strlen($content) < 2) {
                throw new ProtocolViolationException('The PUBLISH packet with QoS greater than 0 is missing a packet identifier.');
            }

            // Publish messages with a quality of service level > 0 require acknowledgement and therefore
            // also a message identifier.
            $messageId = $this->decodePacketIdentifier($this->pop(buffer: $content, limit: 2), 'PUBLISH');
            $message->setMessageId($messageId);
        }

        return $message
            ->setTopic($topic)
            ->setContent($content);
    }

    /**
     * Parses a received publish acknowledgement. The data contains the whole message except
     * the fixed header with command and length. The message structure is:
     *
     *   [message-identifier]
     *
     * @throws InvalidMessageException
     */
    protected function parseAndValidatePublishAcknowledgementMessage(string $data): Message
    {
        if (strlen($data) !== 2) {
            $this->logger->notice('Received invalid publish acknowledgement from the broker.');
            throw new InvalidMessageException('Received invalid publish acknowledgement from the broker.');
        }

        $messageId = $this->decodePacketIdentifier($this->pop(buffer: $data, limit: 2), 'PUBACK');

        return (new Message(MessageType::PUBLISH_ACKNOWLEDGEMENT))
            ->setMessageId($messageId);
    }

    /**
     * Parses a received publish receipt. The data contains the whole message except the
     * fixed header with command and length. The message structure is:
     *
     *   [message-identifier]
     *
     * @throws InvalidMessageException
     */
    protected function parseAndValidatePublishReceiptMessage(string $data): Message
    {
        if (strlen($data) !== 2) {
            $this->logger->notice('Received invalid publish receipt from the broker.');
            throw new InvalidMessageException('Received invalid publish receipt from the broker.');
        }

        $messageId = $this->decodePacketIdentifier($this->pop(buffer: $data, limit: 2), 'PUBREC');

        return (new Message(MessageType::PUBLISH_RECEIPT))
            ->setMessageId($messageId);
    }

    /**
     * Parses a received publish release message. The data contains the whole message except the
     * fixed header with command and length. The message structure is:
     *
     *   [message-identifier]
     *
     * @throws InvalidMessageException
     */
    protected function parseAndValidatePublishReleaseMessage(string $data): Message
    {
        if (strlen($data) !== 2) {
            $this->logger->notice('Received invalid publish release from the broker.');
            throw new InvalidMessageException('Received invalid publish release from the broker.');
        }

        $messageId = $this->decodePacketIdentifier($this->pop(buffer: $data, limit: 2), 'PUBREL');

        return (new Message(MessageType::PUBLISH_RELEASE))
            ->setMessageId($messageId);
    }

    /**
     * Parses a received publish confirmation message. The data contains the whole message except the
     * fixed header with command and length. The message structure is:
     *
     *   [message-identifier]
     *
     * @throws InvalidMessageException
     */
    protected function parseAndValidatePublishCompleteMessage(string $data): Message
    {
        if (strlen($data) !== 2) {
            $this->logger->notice('Received invalid publish complete from the broker.');
            throw new InvalidMessageException('Received invalid complete release from the broker.');
        }

        $messageId = $this->decodePacketIdentifier($this->pop(buffer: $data, limit: 2), 'PUBCOMP');

        return (new Message(MessageType::PUBLISH_COMPLETE))
            ->setMessageId($messageId);
    }

    /**
     * Parses a received subscription acknowledgement. The data contains the whole message except the
     * fixed header with command and length. The message structure is:
     *
     *   [message-identifier:[qos-level]+]
     *
     * The order of the received QoS levels matches the order of the sent subscriptions.
     *
     * @throws InvalidMessageException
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
            if (!in_array($acknowledgement, [0, 1, 2])) {
                throw new InvalidMessageException('Received subscribe acknowledgement with invalid QoS values from the broker.');
            }
        }

        return (new Message(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT))
            ->setMessageId($messageId)
            ->setAcknowledgedQualityOfServices($acknowledgements);
    }

    /**
     * Parses a received unsubscribe acknowledgement. The data contains the whole message except the
     * fixed header with command and length. The message structure is:
     *
     *   [message-identifier]
     *
     * @throws InvalidMessageException
     */
    protected function parseAndValidateUnsubscribeAcknowledgementMessage(string $data): Message
    {
        if (strlen($data) !== 2) {
            $this->logger->notice('Received invalid unsubscribe acknowledgement from the broker.');
            throw new InvalidMessageException('Received invalid unsubscribe acknowledgement from the broker.');
        }

        $messageId = $this->decodePacketIdentifier($this->pop(buffer: $data, limit: 2), 'UNSUBACK');

        return (new Message(MessageType::UNSUBSCRIBE_ACKNOWLEDGEMENT))
            ->setMessageId($messageId);
    }

    /**
     * Parses a received ping acknowledgement.
     */
    protected function parseAndValidatePingAcknowledgementMessage(string $data): Message
    {
        if ($data !== '') {
            throw new ProtocolViolationException('The PINGRESP packet must not contain a payload.');
        }

        return new Message(MessageType::PING_RESPONSE);
    }
}
