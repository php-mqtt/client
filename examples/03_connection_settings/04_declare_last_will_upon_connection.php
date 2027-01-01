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

    // Create and configure the connection settings as required. The provided last will is the message the broker will publish
    // on behalf of the client when the client disconnects abnormally (i.e. no graceful disconnect).
    $connectionSettings = (new ConnectionSettings)
        ->setLastWillTopic(lastWillTopic: 'test/client/test-publisher')
        ->setLastWillMessage(lastWillMessage: 'offline')
        ->setLastWillQualityOfService(lastWillQualityOfService: QualityOfService::AT_LEAST_ONCE)
        ->setRetainLastWill(lastWillRetain: true);

    // Connect to the broker with the configured connection settings and with a clean session.
    $client->connect(settings: $connectionSettings, useCleanSession: true);

    // Publish the message 'online' on the topic 'test/client/test-publisher' using QoS 1.
    $client->publish(topic: 'test/client/test-publisher', message: 'online', qualityOfService: QualityOfService::AT_LEAST_ONCE);

    // Do not terminate the connection to the broker gracefully, to trigger publishing of our last will.
    //$client->disconnect();
} catch (MqttClientException $e) {
    // MqttClientException is the base exception of all exceptions in the library. Catching it will catch all MQTT related exceptions.
    $logger->error('Connecting with last will or publishing online state with QoS 1 failed. An exception occurred.', ['exception' => $e]);
}
