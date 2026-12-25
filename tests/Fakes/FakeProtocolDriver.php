<?php

declare(strict_types=1);

namespace Tests\Fakes;

use PhpMqtt\Client\AcknowledgementHandle;
use PhpMqtt\Client\ConnectionInfo;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Contracts\Repository;
use PhpMqtt\Client\DisconnectOptions;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\Protocol\ProtocolDriver;
use PhpMqtt\Client\Protocol\Session;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\Runtime\ClientRuntime;
use PhpMqtt\Client\ServerDisconnect;
use PhpMqtt\Client\SubscribeOptions;
use PhpMqtt\Client\UnsubscribeOptions;

/**
 * A deterministic MQTT 5 protocol driver double that records all protocol operations.
 *
 * @package Tests\Fakes
 */
final class FakeProtocolDriver implements ProtocolDriver
{
    /** @var string[] */
    public array $calls = [];

    public ?ConnectionInfo $connectionInfo = null;

    public ?Mqtt5ConnectionOptions $lastConnectionOptions = null;

    public ?PublishOptions $lastPublishOptions = null;

    public ?SubscribeOptions $lastSubscribeOptions = null;

    /** @var string[] */
    public array $lastUnsubscribeTopicFilters = [];

    public ?DisconnectOptions $lastDisconnectOptions = null;

    public ?AcknowledgementHandle $publishHandle = null;

    public ?AcknowledgementHandle $subscribeHandle = null;

    public ?AcknowledgementHandle $unsubscribeHandle = null;

    public ?FakeSession $session = null;

    public int $loopOnceCalls = 0;

    public bool $disconnectCalled = false;

    public mixed $authenticationHandler = null;

    public bool $reauthenticateCalled = false;

    public ?ServerDisconnect $lastServerDisconnect = null;

    public function connect(
        ClientRuntime $runtime,
        Repository $repository,
        ConnectionSettings $settings,
        Mqtt5ConnectionOptions $options,
    ): Session {
        $this->calls[]                = 'connect';
        $this->lastConnectionOptions  = $options;
        $this->session                = new FakeSession($this->connectionInfo ?? new ConnectionInfo());
        $this->session->markConnected();

        return $this->session;
    }

    public function disconnect(Session $session, ClientRuntime $runtime, ?DisconnectOptions $options = null): void
    {
        $this->calls[]               = 'disconnect';
        $this->disconnectCalled      = true;
        $this->lastDisconnectOptions = $options;
        $session->markDisconnected();
    }

    public function publish(
        Session $session,
        ClientRuntime $runtime,
        string $topic,
        string $message,
        int $qualityOfService,
        bool $retain,
        ?PublishOptions $options = null,
    ): ?AcknowledgementHandle {
        $this->calls[]             = 'publish';
        $this->lastPublishOptions  = $options;

        return $this->publishHandle;
    }

    public function subscribe(
        Session $session,
        ClientRuntime $runtime,
        SubscribeOptions $options,
    ): ?AcknowledgementHandle {
        $this->calls[]               = 'subscribe';
        $this->lastSubscribeOptions  = $options;

        return $this->subscribeHandle;
    }

    public function unsubscribe(
        Session $session,
        ClientRuntime $runtime,
        UnsubscribeOptions $options,
    ): ?AcknowledgementHandle {
        $this->calls[]                    = 'unsubscribe';
        $this->lastUnsubscribeTopicFilters = $options->topicFilters;

        return $this->unsubscribeHandle;
    }

    public function loopOnce(
        Session $session,
        ClientRuntime $runtime,
        float $loopStartedAt,
        bool $allowSleep = false,
        int $sleepMicroseconds = 100000,
    ): void {
        $this->calls[] = 'loopOnce';
        $this->loopOnceCalls++;
    }

    public function setAuthenticationHandler(?callable $handler): void
    {
        $this->calls[]              = 'setAuthenticationHandler';
        $this->authenticationHandler = $handler;
    }

    public function reauthenticate(Session $session, ClientRuntime $runtime): void
    {
        $this->calls[]                 = 'reauthenticate';
        $this->reauthenticateCalled    = true;
    }

    public function getLastServerDisconnect(): ?ServerDisconnect
    {
        return $this->lastServerDisconnect;
    }
}
