<?php

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../shared/config.php';

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Examples\Shared\SimpleLogger;
use PhpMqtt\Client\Exceptions\MqttClientException;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\QualityOfService;
use Psr\Log\LogLevel;

// Create an instance of a PSR-3 compliant logger. For this example, we will also use the logger to log exceptions.
$logger = new SimpleLogger(logLevel: LogLevel::INFO);

try {
    // Create a new MQTT 5 client and configure it to use the shared broker host and port.
    $client = new Mqtt5Client(
        endpoint: Endpoint::createTcp(host: MQTT_BROKER_HOST, port: MQTT_BROKER_PORT),
        clientId: 'test-mqtt5-publisher',
        logger: $logger,
    );

    // MQTT 5 connection options are passed via ConnectionSettings.
    $connectionSettings = (new ConnectionSettings())
        ->setMqtt5Options(mqtt5Options: new Mqtt5ConnectionOptions(
            cleanStart: true,
            sessionExpiryInterval: 0,
        ));

    $client->connect(settings: $connectionSettings);

    // Publish the message 'Hello MQTT 5!' on the topic 'foo/bar/baz' using QoS 1.
    $client->publish(topic: 'foo/bar/baz', message: 'Hello MQTT 5!', qualityOfService: QualityOfService::AT_LEAST_ONCE);

    // Run the loop until the PUBACK is processed so the QoS 1 publish is acknowledged.
    $client->loop(allowSleep: true, exitWhenQueuesEmpty: true);

    // Gracefully terminate the connection to the broker.
    $client->disconnect();
} catch (MqttClientException $e) {
    // MqttClientException is the base exception of all exceptions in the library. Catching it will catch all MQTT related exceptions.
    $logger->error('Publishing a message using MQTT 5 failed. An exception occurred.', ['exception' => $e]);
}
