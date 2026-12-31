<?php

/** @noinspection PhpUnhandledExceptionInspection */

declare(strict_types=1);

namespace Tests\Feature;

use InvalidArgumentException;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt3Client;
use Tests\TestCase;

/**
 * Tests that the client rejects invalid broker ports at endpoint construction.
 *
 * @package Tests\Feature
 */
class ConnectWithInvalidHostAndPortTest extends TestCase
{
    public function test_throws_exception_when_using_out_of_range_port(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The broker port must be between 1 and 65535.');

        new Mqtt3Client(Endpoint::createTcp('127.0.0.1', 65_536), 'test-invalid-host'); // NOSONAR
    }
}
