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
use PhpMqtt\Client\OutboundTopicAliasPolicy;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\QualityOfService;
use Psr\Log\LogLevel;

// Create an instance of a PSR-3 compliant logger. For this example, we will also use the logger to log exceptions.
$logger = new SimpleLogger(logLevel: LogLevel::INFO);

try {
    // Create a new MQTT 5 client and configure it to use the shared broker host and port.
    $client = new Mqtt5Client(
        endpoint: Endpoint::createTcp(host: MQTT_BROKER_HOST, port: MQTT_BROKER_PORT),
        clientId: 'test-mqtt5-topic-aliases',
        logger: $logger,
    );

    // The opt-in outbound topic-alias policy assigns broker-supported aliases to frequently used topics.
    // The policy is advisory: if the broker does not advertise outbound topic aliases, full topics are sent.
    $connectionSettings = (new ConnectionSettings())
        ->setMqtt5Options(mqtt5Options: new Mqtt5ConnectionOptions(
            cleanStart: true,
            outboundTopicAliasPolicy: new OutboundTopicAliasPolicy(maximumAliases: 8),
        ));

    $client->connect(settings: $connectionSettings);

    // The first publish registers a topic alias; subsequent publishes on the same topic can use the
    // short alias-only representation automatically.
    for ($i = 1; $i <= 5; $i++) {
        $client->publishWithOptions(
            topic: 'devices/42/telemetry',
            message: '{"sequence":' . $i . '}',
            qualityOfService: QualityOfService::AT_LEAST_ONCE,
            options: new PublishOptions(contentType: 'application/json'),
        );
    }

    // Run the loop until all QoS 1 publishes have been acknowledged.
    $client->loop(allowSleep: true, exitWhenQueuesEmpty: true);

    // Gracefully terminate the connection to the broker.
    $client->disconnect();
} catch (MqttClientException $e) {
    // MqttClientException is the base exception of all exceptions in the library. Catching it will catch all MQTT related exceptions.
    $logger->error('Publishing with automatic topic aliases failed. An exception occurred.', ['exception' => $e]);
}
