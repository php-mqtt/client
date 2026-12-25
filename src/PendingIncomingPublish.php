<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

/**
 * Represents an incoming MQTT 5 QoS 2 PUBLISH which has been acknowledged with
 * PUBREC but not yet released by the broker.
 *
 * @package PhpMqtt\Client
 */
class PendingIncomingPublish extends PendingMessage
{
    /**
     * Creates a new pending incoming publish object.
     */
    public function __construct(int $messageId, private ReceivedMessage $message)
    {
        parent::__construct($messageId);
    }

    /**
     * Returns the received message awaiting release.
     */
    public function getMessage(): ReceivedMessage
    {
        return $this->message;
    }
}
