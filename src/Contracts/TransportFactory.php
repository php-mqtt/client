<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Contracts;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Transport\DefaultTransportFactory;
use Psr\Log\LoggerInterface;

/**
 * Creates the transport used by a client for a given endpoint.
 *
 * The default implementation is {@see DefaultTransportFactory}.
 *
 * @package PhpMqtt\Client\Contracts
 */
interface TransportFactory
{
    /**
     * Creates a transport for the given endpoint.
     */
    public function create(Endpoint $endpoint, LoggerInterface $logger, Clock $clock): Transport;
}
