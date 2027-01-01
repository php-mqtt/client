<?php

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../shared/config.php';

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Examples\Shared\SimpleLogger;
use PhpMqtt\Client\Exceptions\MqttClientException;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\ProxySettings;
use PhpMqtt\Client\QualityOfService;
use Psr\Log\LogLevel;

// Create an instance of a PSR-3 compliant logger. For this example, we will also use the logger to log exceptions.
$logger = new SimpleLogger(logLevel: LogLevel::INFO);

try {
    // Create a new MQTT 3 client using the shared broker endpoint.
    $client = new Mqtt3Client(
        endpoint: Endpoint::createTcp(host: MQTT_BROKER_HOST, port: MQTT_BROKER_PORT),
        clientId: 'test-proxy-publisher',
        protocol: Mqtt3ProtocolVersion::MQTT_3_1,
        logger: $logger,
    );

    // Configure an HTTP CONNECT proxy. The broker traffic is tunneled through the proxy; if the
    // endpoint uses TLS, end-to-end TLS to the broker is negotiated through the resulting tunnel.
    $proxy = new ProxySettings(
        host: PROXY_HOST,
        port: PROXY_PORT,
        username: PROXY_USERNAME,
        password: PROXY_PASSWORD,
    );

    $connectionSettings = (new ConnectionSettings())
        ->setProxy(proxy: $proxy);

    $client->connect(settings: $connectionSettings, useCleanSession: true);

    // Publish the message 'Hello world through a proxy!' using QoS 0.
    $client->publish(
        topic: 'foo/bar/baz',
        message: 'Hello world through a proxy!',
        qualityOfService: QualityOfService::AT_MOST_ONCE,
    );

    // Gracefully terminate the connection to the broker.
    $client->disconnect();
} catch (MqttClientException $e) {
    // MqttClientException is the base exception of all exceptions in the library. Catching it will catch all MQTT related exceptions.
    $logger->error('Publishing through an HTTP proxy failed. An exception occurred.', ['exception' => $e]);
}
