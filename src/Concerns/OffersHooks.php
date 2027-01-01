<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Concerns;

use PhpMqtt\Client\Contracts\MqttClient;
use PhpMqtt\Client\Runtime\ClientRuntime;

/**
 * Contains common methods and properties necessary to offer hooks.
 *
 * The hook registry and invocation live in the shared {@see ClientRuntime},
 * while this trait exposes the fluent public hook API on clients.
 *
 * @mixin MqttClient
 * @package PhpMqtt\Client\Concerns
 */
trait OffersHooks
{
    /**
     * Returns the shared client runtime holding the hook registry.
     */
    abstract protected function getRuntime(): ClientRuntime;

    /**
     * Registers a loop event handler which is called each iteration of the loop.
     * This event handler can be used for example to interrupt the loop under
     * certain conditions.
     *
     * The loop event handler is passed the MQTT client instance as first and
     * the elapsed time which the loop is already running for as second
     * parameter. The elapsed time is a float containing seconds.
     *
     * Multiple event handlers can be registered at the same time.
     */
    public function registerLoopEventHandler(\Closure $callback): static
    {
        $this->getRuntime()->getHooks()->registerLoopEventHandler($callback);

        return $this;
    }

    /**
     * Unregisters a loop event handler which prevents it from being called
     * in the future.
     *
     * This does not affect other registered event handlers. It is possible
     * to unregister all registered event handlers by passing null as callback.
     */
    public function unregisterLoopEventHandler(?\Closure $callback = null): static
    {
        $this->getRuntime()->getHooks()->unregisterLoopEventHandler($callback);

        return $this;
    }

    /**
     * Runs all registered loop event handlers with the given parameters.
     * Each event handler is executed in a try-catch block to avoid spilling exceptions.
     */
    private function runLoopEventHandlers(float $elapsedTime): void
    {
        $this->getRuntime()->getHooks()->runLoopEventHandlers($this, $elapsedTime);
    }

    /**
     * Registers a publish event handler which is called when a message is published.
     *
     * The event handler is passed the MQTT client as first, the topic as
     * second and the message as third parameter. As fourth parameter, the message identifier
     * will be passed, which can be null in case of QoS 0. The QoS level as well as the retained
     * flag will also be passed as fifth and sixth parameters.
     *
     * Multiple event handlers can be registered at the same time.
     */
    public function registerPublishEventHandler(\Closure $callback): static
    {
        $this->getRuntime()->getHooks()->registerPublishEventHandler($callback);

        return $this;
    }

    /**
     * Unregisters a publish event handler which prevents it from being called
     * in the future.
     *
     * This does not affect other registered event handlers. It is possible
     * to unregister all registered event handlers by passing null as callback.
     */
    public function unregisterPublishEventHandler(?\Closure $callback = null): static
    {
        $this->getRuntime()->getHooks()->unregisterPublishEventHandler($callback);

        return $this;
    }

    /**
     * Runs all the registered publish event handlers with the given parameters.
     * Each event handler is executed in a try-catch block to avoid spilling exceptions.
     */
    private function runPublishEventHandlers(string $topic, string $message, ?int $messageId, int $qualityOfService, bool $retain): void
    {
        $this->getRuntime()->getHooks()->runPublishEventHandlers($this, $topic, $message, $messageId, $qualityOfService, $retain);
    }

    /**
     * Registers an event handler which is called when a message is received from the broker.
     *
     * The message received event handler is passed the MQTT client as first, the topic as
     * second and the message as third parameter. As fourth parameter, the QoS level will be
     * passed and the retained flag as fifth. MQTT 5 clients append a {@see \PhpMqtt\Client\MessageContext}
     * as an optional sixth parameter with typed properties and subscription metadata.
     *
     * Multiple event handlers can be registered at the same time.
     */
    public function registerMessageReceivedEventHandler(\Closure $callback): static
    {
        $this->getRuntime()->getHooks()->registerMessageReceivedEventHandler($callback);

        return $this;
    }

    /**
     * Unregisters a message received event handler which prevents it from being called in the future.
     *
     * This does not affect other registered event handlers. It is possible
     * to unregister all registered event handlers by passing null as callback.
     */
    public function unregisterMessageReceivedEventHandler(?\Closure $callback = null): static
    {
        $this->getRuntime()->getHooks()->unregisterMessageReceivedEventHandler($callback);

        return $this;
    }

    /**
     * Runs all the registered message received event handlers with the given parameters.
     * Each event handler is executed in a try-catch block to avoid spilling exceptions.
     */
    private function runMessageReceivedEventHandlers(string $topic, string $message, int $qualityOfService, bool $retained): void
    {
        $this->getRuntime()->getHooks()->runMessageReceivedEventHandlers($this, $topic, $message, $qualityOfService, $retained);
    }

    /**
     * Registers an event handler which is called when the client established a connection to the broker.
     * This also includes manual reconnects as well as auto-reconnects by the client itself.
     *
     * The event handler is passed the MQTT client as first argument,
     * followed by a flag which indicates whether an auto-reconnect occurred as second argument.
     *
     * Multiple event handlers can be registered at the same time.
     */
    public function registerConnectedEventHandler(\Closure $callback): static
    {
        $this->getRuntime()->getHooks()->registerConnectedEventHandler($callback);

        return $this;
    }

    /**
     * Unregisters a connected event handler which prevents it from being called in the future.
     *
     * This does not affect other registered event handlers. It is possible
     * to unregister all registered event handlers by passing null as callback.
     */
    public function unregisterConnectedEventHandler(?\Closure $callback = null): static
    {
        $this->getRuntime()->getHooks()->unregisterConnectedEventHandler($callback);

        return $this;
    }

    /**
     * Runs all the registered connected event handlers.
     * Each event handler is executed in a try-catch block to avoid spilling exceptions.
     */
    private function runConnectedEventHandlers(bool $isAutoReconnect): void
    {
        $this->getRuntime()->getHooks()->runConnectedEventHandlers($this, $isAutoReconnect);
    }
}
