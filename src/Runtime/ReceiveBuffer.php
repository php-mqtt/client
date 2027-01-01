<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Runtime;

/**
 * Mutable receive buffer with an offset for cheap consumption of leading bytes.
 *
 * @internal
 * @package PhpMqtt\Client\Runtime
 */
final class ReceiveBuffer
{
    private string $buffer = '';
    private int $offset    = 0;

    /**
     * Appends data to the receive buffer, compacting consumed bytes first if necessary.
     */
    public function append(string $data): void
    {
        if ($this->offset > 0) {
            $this->buffer = substr($this->buffer, $this->offset);
            $this->offset = 0;
        }

        $this->buffer .= $data;
    }

    /**
     * Returns the unread portion of the receive buffer.
     */
    public function contents(): string
    {
        return $this->offset === 0 ? $this->buffer : substr($this->buffer, $this->offset);
    }

    /**
     * Returns the full underlying receive buffer, including already consumed bytes.
     */
    public function raw(): string
    {
        return $this->buffer;
    }

    /**
     * Returns the number of consumed bytes at the beginning of the underlying receive buffer.
     */
    public function offset(): int
    {
        return $this->offset;
    }

    /**
     * Replaces the receive buffer contents.
     */
    public function replace(string $buffer): void
    {
        $this->buffer = $buffer;
        $this->offset = 0;
    }

    /**
     * Removes the given number of bytes from the beginning of the receive buffer.
     */
    public function consume(int $length): void
    {
        if ($length < 0) {
            throw new \InvalidArgumentException(sprintf('The number of bytes to consume must not be negative, got %d.', $length));
        }

        if ($length >= $this->length()) {
            $this->buffer = '';
            $this->offset = 0;

            return;
        }

        $this->offset += $length;
    }

    /**
     * Returns the number of bytes currently held in the receive buffer.
     */
    public function length(): int
    {
        return strlen($this->buffer) - $this->offset;
    }
}
