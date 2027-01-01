<?php

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../shared/config.php';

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
        clientId: 'test-subscriber',
        protocol: Mqtt3ProtocolVersion::MQTT_3_1,
        logger: $logger,
    );

    // Connect to the broker without specific connection settings but with a clean session.
    $client->connect(useCleanSession: true);

    // Subscribe to the topic 'foo/bar/baz' using QoS 1.
    $client->subscribe(
        topicFilter: 'foo/bar/baz',
        callback: function (string $topic, string $message, bool $retained) use ($logger, $client) {
            $logger->info('We received a {typeOfMessage} on topic [{topic}]: {message}', [
                'topic' => $topic,
                'message' => $message,
                'typeOfMessage' => $retained ? 'retained message' : 'message',
            ]);

            // After receiving the first message on the subscribed topic, we want the client to stop listening for messages.
            $client->interrupt();
        },
        qualityOfService: QualityOfService::AT_LEAST_ONCE,
    );

    // Since subscribing requires to wait for messages, we need to start the client loop which takes care of receiving,
    // parsing and delivering messages to the registered callbacks. The loop will run indefinitely, until a message
    // is received, which will interrupt the loop.
    $client->loop(allowSleep: true);

    // Gracefully terminate the connection to the broker.
    $client->disconnect();
} catch (MqttClientException $e) {
    // MqttClientException is the base exception of all exceptions in the library. Catching it will catch all MQTT related exceptions.
    $logger->error('Subscribing to a topic using QoS 1 failed. An exception occurred.', ['exception' => $e]);
}
