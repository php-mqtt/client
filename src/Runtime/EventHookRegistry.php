<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Runtime;

use PhpMqtt\Client\Contracts\MqttClient;
use PhpMqtt\Client\MessageContext;
use PhpMqtt\Client\ServerDisconnect;
use Psr\Log\LoggerInterface;

/**
 * Registry and dispatcher for client lifecycle event handlers.
 *
 * Every handler is executed in a try-catch block so a throwing handler never prevents
 * other handlers or the client loop from running.
 *
 * @internal
 * @package PhpMqtt\Client\Runtime
 */
final class EventHookRegistry
{
    /** @var \SplObjectStorage<object, null> */
    private \SplObjectStorage $loopEventHandlers;

    /** @var \SplObjectStorage<object, null> */
    private \SplObjectStorage $publishEventHandlers;

    /** @var \SplObjectStorage<object, null> */
    private \SplObjectStorage $messageReceivedEventHandlers;

    /** @var \SplObjectStorage<object, null> */
    private \SplObjectStorage $connectedEventHandlers;

    /** @var \SplObjectStorage<object, null> */
    private \SplObjectStorage $serverDisconnectEventHandlers;

    /**
     * EventHookRegistry constructor.
     */
    public function __construct(
        private LoggerInterface $logger,
    )
    {
        $this->loopEventHandlers             = new \SplObjectStorage();
        $this->publishEventHandlers          = new \SplObjectStorage();
        $this->messageReceivedEventHandlers  = new \SplObjectStorage();
        $this->connectedEventHandlers        = new \SplObjectStorage();
        $this->serverDisconnectEventHandlers = new \SplObjectStorage();
    }

    /**
     * Registers a loop event handler which is called each iteration of the loop.
     */
    public function registerLoopEventHandler(\Closure $callback): void
    {
        $this->loopEventHandlers->offsetSet($callback);
    }

    /**
     * Unregisters a loop event handler. Passing null removes all registered handlers.
     */
    public function unregisterLoopEventHandler(?\Closure $callback = null): void
    {
        $this->detachHandler($this->loopEventHandlers, $callback);
    }

    /**
     * Runs all registered loop event handlers with the given parameters.
     */
    public function runLoopEventHandlers(MqttClient $client, float $elapsedTime): void
    {
        foreach ($this->loopEventHandlers as $handler) {
            try {
                call_user_func($handler, $client, $elapsedTime);
            } catch (\Throwable $e) {
                $this->logger->error(message: 'Loop hook callback threw exception.', context: ['exception' => $e]);
            }
        }
    }

    /**
     * Registers a publish event handler which is called when a message is published.
     */
    public function registerPublishEventHandler(\Closure $callback): void
    {
        $this->publishEventHandlers->offsetSet($callback);
    }

    /**
     * Unregisters a publish event handler. Passing null removes all registered handlers.
     */
    public function unregisterPublishEventHandler(?\Closure $callback = null): void
    {
        $this->detachHandler($this->publishEventHandlers, $callback);
    }

    /**
     * Runs all the registered publish event handlers with the given parameters.
     */
    public function runPublishEventHandlers(
        MqttClient $client,
        string $topic,
        string $message,
        ?int $messageId,
        int $qualityOfService,
        bool $retain,
    ): void
    {
        foreach ($this->publishEventHandlers as $handler) {
            try {
                call_user_func($handler, $client, $topic, $message, $messageId, $qualityOfService, $retain);
            } catch (\Throwable $e) {
                $this->logger->error(message: 'Publish hook callback threw exception for published message on topic [{topic}].', context: [
                    'topic' => $topic,
                    'exception' => $e,
                ]);
            }
        }
    }

    /**
     * Registers an event handler which is called when a message is received from the broker.
     */
    public function registerMessageReceivedEventHandler(\Closure $callback): void
    {
        $this->messageReceivedEventHandlers->offsetSet($callback);
    }

    /**
     * Unregisters a message received event handler. Passing null removes all registered handlers.
     */
    public function unregisterMessageReceivedEventHandler(?\Closure $callback = null): void
    {
        $this->detachHandler($this->messageReceivedEventHandlers, $callback);
    }

    /**
     * Runs all the registered message received event handlers with the given parameters.
     *
     * MQTT 5 clients may pass an optional {@see MessageContext} as sixth argument.
     * Existing handlers declaring five parameters keep working unchanged.
     */
    public function runMessageReceivedEventHandlers(
        MqttClient $client,
        string $topic,
        string $message,
        int $qualityOfService,
        bool $retained,
        ?MessageContext $context = null,
    ): void
    {
        foreach ($this->messageReceivedEventHandlers as $handler) {
            try {
                if ($context !== null) {
                    call_user_func($handler, $client, $topic, $message, $qualityOfService, $retained, $context);
                } else {
                    call_user_func($handler, $client, $topic, $message, $qualityOfService, $retained);
                }
            } catch (\Throwable $e) {
                $this->logger->error(message: 'Received message hook callback threw exception for received message on topic [{topic}].', context: [
                    'topic' => $topic,
                    'exception' => $e,
                ]);
            }
        }
    }

    /**
     * Registers an event handler which is called when the client established a connection to the broker.
     */
    public function registerConnectedEventHandler(\Closure $callback): void
    {
        $this->connectedEventHandlers->offsetSet($callback);
    }

    /**
     * Unregisters a connected event handler. Passing null removes all registered handlers.
     */
    public function unregisterConnectedEventHandler(?\Closure $callback = null): void
    {
        $this->detachHandler($this->connectedEventHandlers, $callback);
    }

    /**
     * Runs all registered connected event handlers.
     */
    public function runConnectedEventHandlers(MqttClient $client, bool $isAutoReconnect): void
    {
        foreach ($this->connectedEventHandlers as $handler) {
            try {
                call_user_func($handler, $client, $isAutoReconnect);
            } catch (\Throwable $e) {
                $this->logger->error(message: 'Connected hook callback threw exception.', context: ['exception' => $e]);
            }
        }
    }

    /**
     * Registers an event handler which is called when the broker sends a DISCONNECT packet.
     */
    public function registerServerDisconnectEventHandler(\Closure $callback): void
    {
        $this->serverDisconnectEventHandlers->offsetSet($callback);
    }

    /**
     * Unregisters a server disconnect event handler. Passing null removes all registered handlers.
     */
    public function unregisterServerDisconnectEventHandler(?\Closure $callback = null): void
    {
        $this->detachHandler($this->serverDisconnectEventHandlers, $callback);
    }

    /**
     * Runs all registered server disconnect event handlers.
     */
    public function runServerDisconnectEventHandlers(MqttClient $client, ServerDisconnect $disconnect): void
    {
        foreach ($this->serverDisconnectEventHandlers as $handler) {
            try {
                call_user_func($handler, $client, $disconnect);
            } catch (\Throwable $e) {
                $this->logger->error(message: 'Server disconnect hook callback threw exception.', context: ['exception' => $e]);
            }
        }
    }

    /**
     * Removes a single handler from the given storage or all handlers when null is given.
     *
     * @param \SplObjectStorage<object, null> $handlers
     */
    private function detachHandler(\SplObjectStorage $handlers, ?\Closure $callback): void
    {
        if ($callback === null) {
            $handlers->removeAll($handlers);
        } else {
            $handlers->offsetUnset($callback);
        }
    }
}
