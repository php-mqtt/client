<?php

declare(strict_types=1);

namespace PhpMqtt\Client;

/**
 * Completion handle for an MQTT 5 operation that is acknowledged asynchronously by the broker.
 *
 * The synchronous client loop settles the handle as soon as the matching
 * acknowledgement packet arrives. Callbacks registered before or after settling
 * are invoked once with the final {@see AcknowledgementResult}.
 *
 * @package PhpMqtt\Client
 */
final class AcknowledgementHandle
{
    private bool $settled = false;

    private ?AcknowledgementResult $result = null;

    /** @var \Closure[] */
    private array $completionCallbacks = [];

    /**
     * Creates a new acknowledgement handle.
     */
    public function __construct(
        public readonly int $packetIdentifier,
        public readonly MessageType $messageType,
    )
    {
        if ($this->packetIdentifier < 1 || $this->packetIdentifier > 65535) {
            throw new \InvalidArgumentException('The packet identifier must be in the range of 1 to 65535.');
        }
    }

    /**
     * Registers a callback invoked with the final acknowledgement result.
     *
     * If the handle is already settled, the callback is invoked immediately.
     *
     * @param callable(AcknowledgementResult): void $callback
     */
    public function onComplete(callable $callback): self
    {
        $closure = \Closure::fromCallable($callback);

        if ($this->settled && $this->result !== null) {
            try {
                $closure($this->result);
            } catch (\Throwable) {
                // A completion callback must not fail registration on an already-settled handle.
            }

            return $this;
        }

        $this->completionCallbacks[] = $closure;

        return $this;
    }

    /**
     * Settles the handle with the given result and invokes all registered completion callbacks.
     */
    public function settle(AcknowledgementResult $result): void
    {
        if ($this->settled) {
            throw new \LogicException('The acknowledgement handle has already been settled.');
        }

        $this->settled = true;
        $this->result  = $result;

        $callbacks                 = $this->completionCallbacks;
        $this->completionCallbacks = [];

        foreach ($callbacks as $callback) {
            try {
                $callback($result);
            } catch (\Throwable) {
                // One completion callback must not prevent the remaining callbacks from running.
            }
        }
    }

    /**
     * Determines whether the handle has been settled.
     */
    public function isSettled(): bool
    {
        return $this->settled;
    }

    /**
     * Returns the acknowledgement result, or null if the handle is not settled yet.
     */
    public function getResult(): ?AcknowledgementResult
    {
        return $this->result;
    }
}
