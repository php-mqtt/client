<?php

declare(strict_types=1);

namespace Tests\Fakes;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Contracts\Transport;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Exceptions\DataTransferException;

/**
 * An in-memory transport double for deterministic client and runtime tests.
 *
 * @package Tests\Fakes
 */
class FakeTransport implements Transport
{
    public bool $connected = false;

    /** @var string[] */
    public array $written = [];

    /** @var string[] */
    public array $reads = [];

    /** @var int[] */
    public array $connectAttempts = [];

    public int $failConnectAttempts = 0;

    public int $failWriteAttempts = 0;

    public ?bool $readiness = null;

    public ?ConnectionSettings $settings = null;

    public function connect(ConnectionSettings $settings): void
    {
        $this->connectAttempts[] = count($this->connectAttempts) + 1;

        if ($this->failConnectAttempts > 0) {
            $this->failConnectAttempts--;

            throw new ConnectingToBrokerFailedException(
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_FAILED,
                'Simulated connection failure.'
            );
        }

        $this->settings  = $settings;
        $this->connected = true;
    }

    public function write(string $data, ?int $length = null): int
    {
        if ($this->failWriteAttempts > 0) {
            $this->failWriteAttempts--;

            throw new DataTransferException(
                DataTransferException::EXCEPTION_TX_DATA,
                'Simulated write failure.'
            );
        }

        $length = min($length ?? strlen($data), strlen($data));
        $this->written[] = substr($data, 0, $length);

        return $length;
    }

    public function read(int $limit = 8192, bool $withoutBlocking = false, ?float $timeout = null): string
    {
        if ($this->reads !== []) {
            return substr(array_shift($this->reads), 0, $limit);
        }

        return '';
    }

    public function waitForReadable(int $microseconds): ?bool
    {
        return $this->readiness;
    }

    public function shutdownWrite(): void
    {
        $this->connected = false;
    }

    public function close(): void
    {
        $this->connected = false;
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }
}
