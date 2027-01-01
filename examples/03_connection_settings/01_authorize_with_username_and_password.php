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
use PhpMqtt\Client\QualityOfService;
use Psr\Log\LogLevel;

// Create an instance of a PSR-3 compliant logger. For this example, we will also use the logger to log exceptions.
$logger = new SimpleLogger(logLevel: LogLevel::INFO);

try {
    // Create a new instance of an MQTT client and configure it to use the shared broker host and port.
    $client = new Mqtt3Client(
        endpoint: Endpoint::createTcp(host: MQTT_BROKER_HOST, port: MQTT_BROKER_PORT),
        clientId: 'test-publisher',
        protocol: Mqtt3ProtocolVersion::MQTT_3_1,
        logger: $logger,
    );

    // Create and configure the connection settings as required.
    $connectionSettings = (new ConnectionSettings)
        ->setUsername(username: AUTHORIZATION_USERNAME)
        ->setPassword(password: AUTHORIZATION_PASSWORD);

    // Connect to the broker with the configured connection settings and with a clean session.
    $client->connect(settings: $connectionSettings, useCleanSession: true);

    // Publish the message 'Hello world!' on the topic 'foo/bar/baz' using QoS 0.
    $client->publish(topic: 'foo/bar/baz', message: 'Hello world!', qualityOfService: QualityOfService::AT_MOST_ONCE);

    // Gracefully terminate the connection to the broker.
    $client->disconnect();
} catch (MqttClientException $e) {
    // MqttClientException is the base exception of all exceptions in the library. Catching it will catch all MQTT related exceptions.
    $logger->error('Connecting with username and password or publishing with QoS 0 failed. An exception occurred.', ['exception' => $e]);
}
