<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Transport;

use PhpMqtt\Client\Contracts\Clock;
use PhpMqtt\Client\Contracts\Transport;
use PhpMqtt\Client\Contracts\TransportFactory;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\EndpointScheme;
use Psr\Log\LoggerInterface;

/**
 * Default transport factory mapping endpoint schemes to the built-in transports.
 *
 * `tcp` and `tls` endpoints use {@see StreamTransport}; `ws` and `wss` endpoints
 * use {@see WebSocketTransport}.
 *
 * @package PhpMqtt\Client\Transport
 */
final class DefaultTransportFactory implements TransportFactory
{
    /**
     * {@inheritDoc}
     */
    public function create(Endpoint $endpoint, LoggerInterface $logger, Clock $clock): Transport
    {
        return match ($endpoint->getScheme()) {
            EndpointScheme::TCP, EndpointScheme::TLS => new StreamTransport($endpoint, $logger, $clock),
            EndpointScheme::WS, EndpointScheme::WSS => new WebSocketTransport($endpoint, $logger, $clock),
        };
    }
}
