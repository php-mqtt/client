<?php

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../shared/config.php';

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Examples\Shared\SimpleLogger;
use PhpMqtt\Client\Exceptions\MqttClientException;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\TlsSettings;
use Psr\Log\LogLevel;

// Create an instance of a PSR-3 compliant logger. For this example, we will also use the logger to log exceptions.
$logger = new SimpleLogger(logLevel: LogLevel::INFO);

try {
    // Secure WebSocket endpoints combine the WSS scheme with TlsSettings. This example allows self-signed
    // certificates for a local development broker; keep peer verification enabled in production.
    $endpoint = Endpoint::createSecureWebSocket(
        host: MQTT_BROKER_HOST,
        port: MQTT_BROKER_WSS_PORT,
        tls: new TlsSettings(
            verifyPeer: false,      // Do not require the self-signed certificate to match the host. Discouraged.
            allowSelfSigned: true,  // Allow self-signed certificates. Discouraged for production use.
        ),
        path: MQTT_BROKER_WS_PATH,
    );

    // Create a new instance of an MQTT client using the secure WebSocket endpoint.
    $client = new Mqtt3Client(
        endpoint: $endpoint,
        clientId: 'wss-publisher',
        logger: $logger,
    );

    // Connect to the broker with a clean session.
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
    $logger->error('Publishing a message over secure WebSockets failed. An exception occurred.', ['exception' => $e]);
}
