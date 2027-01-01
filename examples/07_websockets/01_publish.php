<?php

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../shared/config.php';

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Examples\Shared\SimpleLogger;
use PhpMqtt\Client\Exceptions\MqttClientException;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\QualityOfService;
use Psr\Log\LogLevel;

// Create an instance of a PSR-3 compliant logger. For this example, we will also use the logger to log exceptions.
$logger = new SimpleLogger(logLevel: LogLevel::INFO);

try {
    // Create a WebSocket endpoint. The default transport factory selects the WebSocket transport from the scheme.
    $endpoint = Endpoint::createWebSocket(
        host: MQTT_BROKER_HOST,
        port: MQTT_BROKER_WS_PORT,
        path: MQTT_BROKER_WS_PATH,
    );

    // Create a new instance of an MQTT client using the WebSocket endpoint.
    $client = new Mqtt3Client(
        endpoint: $endpoint,
        clientId: 'ws-publisher',
        logger: $logger,
    );

    // Connect to the broker without specific connection settings but with a clean session.
    $client->connect(useCleanSession: true);

    // Publish the message 'hello over websocket' on the topic 'foo/bar/baz' using QoS 0.
    $client->publish(
        topic: 'foo/bar/baz',
        message: 'hello over websocket',
        qualityOfService: QualityOfService::AT_MOST_ONCE,
    );

    // Gracefully terminate the connection to the broker.
    $client->disconnect();
} catch (MqttClientException $e) {
    // MqttClientException is the base exception of all exceptions in the library. Catching it will catch all MQTT related exceptions.
    $logger->error('Publishing a message over WebSockets failed. An exception occurred.', ['exception' => $e]);
}
