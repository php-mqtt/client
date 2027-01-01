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
use PhpMqtt\Client\UserProperty;
use PhpMqtt\Client\WillOptions;
use Psr\Log\LogLevel;

// Create an instance of a PSR-3 compliant logger. For this example, we will also use the logger to log exceptions.
$logger = new SimpleLogger(logLevel: LogLevel::INFO);

try {
    // Create a new MQTT 5 client and configure it to use the shared broker host and port.
    $client = new Mqtt5Client(
        endpoint: Endpoint::createTcp(host: MQTT_BROKER_HOST, port: MQTT_BROKER_PORT),
        clientId: 'test-mqtt5-connection-options',
        logger: $logger,
    );

    // MQTT 5 connection options include session, flow control, property and will settings.
    $connectionSettings = (new ConnectionSettings())
        ->setMqtt5Options(mqtt5Options: new Mqtt5ConnectionOptions(
            cleanStart: true,
            sessionExpiryInterval: 3600,
            receiveMaximum: 100,
            maximumPacketSize: 262_144,
            topicAliasMaximum: 16,
            requestResponseInformation: true,
            requestProblemInformation: true,
            userProperties: [new UserProperty(name: 'app', value: 'mqtt5-connection-example')],
            will: new WillOptions(
                topic: 'clients/mqtt5-connection-example/status',
                payload: 'offline',
                qualityOfService: QualityOfService::AT_LEAST_ONCE,
                retain: true,
                willDelayInterval: 30,
                contentType: 'text/plain',
            ),
        ));

    $client->connect(settings: $connectionSettings);

    // The negotiated MQTT 5 capabilities from CONNACK are available via getConnectionInfo().
    $connectionInfo = $client->getConnectionInfo();

    $logger->info('Connected via MQTT 5. Session present: {sessionPresent}; receive maximum: {receiveMaximum}; maximum packet size: {maximumPacketSize}; topic alias maximum: {topicAliasMaximum}.', [
        'sessionPresent' => $connectionInfo?->sessionPresent ? 'yes' : 'no',
        'receiveMaximum' => $connectionInfo?->receiveMaximum ?? 65535,
        'maximumPacketSize' => $connectionInfo?->maximumPacketSize ?? 268435455,
        'topicAliasMaximum' => $connectionInfo?->topicAliasMaximum ?? 0,
    ]);

    // Publish an online status message; the configured will is published when the connection ends abnormally
    // (or when the broker honours the will delay after an ungraceful disconnect).
    $client->publish(topic: 'clients/mqtt5-connection-example/status', message: 'online', qualityOfService: QualityOfService::AT_LEAST_ONCE, retain: true);

    // Wait for the PUBACK before disconnecting gracefully.
    $client->loop(allowSleep: true, exitWhenQueuesEmpty: true);

    // A graceful disconnect does not trigger the will message.
    $client->disconnect();
} catch (MqttClientException $e) {
    // MqttClientException is the base exception of all exceptions in the library. Catching it will catch all MQTT related exceptions.
    $logger->error('Connecting with MQTT 5 options failed. An exception occurred.', ['exception' => $e]);
}
