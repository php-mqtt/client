<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

/**
 * A simple DTO for published messages which need to be stored in a repository
 * while waiting for the confirmation to be deliverable.
 *
 * @package PhpMqtt\Client
 */
class PublishedMessage extends PendingMessage
{
    private static int $nextReceivedSequence = 0;

    private bool $received = false;

    private bool $sent = false;

    private ?int $receivedSequence = null;

    private ?float $expiresAt = null;

    /**
     * Creates a new published message object.
     */
    public function __construct(
        int $messageId,
        private string $topicName,
        private string $message,
        private int $qualityOfService,
        private bool $retain,
        private ?PublishOptions $publishOptions = null,
    )
    {
        parent::__construct($messageId);
    }

    /**
     * Returns the topic name of the published message.
     */
    public function getTopicName(): string
    {
        return $this->topicName;
    }

    /**
     * Returns the content of the published message.
     */
    public function getMessage(): string
    {
        return $this->message;
    }

    /**
     * Returns the requested quality of service level.
     */
    public function getQualityOfServiceLevel(): int
    {
        return $this->qualityOfService;
    }

    /**
     * Determines whether this message wants to be retained.
     */
    public function wantsToBeRetained(): bool
    {
        return $this->retain;
    }

    /**
     * Returns the MQTT 5 publish options for the message, if any.
     */
    public function getPublishOptions(): ?PublishOptions
    {
        return $this->publishOptions;
    }

    /**
     * Determines whether the message has been confirmed as received.
     */
    public function hasBeenReceived(): bool
    {
        return $this->received;
    }

    /**
     * Marks the published message as received (QoS level 2).
     *
     * Returns `true` if the message was not previously received. Otherwise `false` will be returned.
     */
    public function markAsReceived(): bool
    {
        $result = !$this->received;

        $this->received = true;

        if ($this->receivedSequence === null) {
            $this->receivedSequence = ++self::$nextReceivedSequence;
        }

        return $result;
    }

    /**
     * Returns the sequence in which PUBREC was received for this message, if any.
     */
    public function getReceivedSequence(): ?int
    {
        return $this->receivedSequence;
    }

    /**
     * Determines whether the message has been transmitted at least once.
     */
    public function hasBeenSent(): bool
    {
        return $this->sent;
    }

    /**
     * Marks the published message as transmitted at least once.
     */
    public function markAsSent(): void
    {
        $this->sent = true;
    }

    /**
     * Returns the absolute message-expiry deadline as Unix timestamp with microseconds, if any.
     */
    public function getExpiresAt(): ?float
    {
        return $this->expiresAt;
    }

    /**
     * Sets the absolute message-expiry deadline as Unix timestamp with microseconds.
     */
    public function setExpiresAt(?float $expiresAt): void
    {
        $this->expiresAt = $expiresAt;
    }
}
