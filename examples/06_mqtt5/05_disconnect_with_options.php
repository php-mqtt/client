<?php

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../shared/config.php';

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\DisconnectOptions;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Examples\Shared\SimpleLogger;
use PhpMqtt\Client\Exceptions\MqttClientException;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\UserProperty;
use Psr\Log\LogLevel;

// Create an instance of a PSR-3 compliant logger. For this example, we will also use the logger to log exceptions.
$logger = new SimpleLogger(logLevel: LogLevel::INFO);

try {
    // Create a new MQTT 5 client and configure it to use the shared broker host and port.
    $client = new Mqtt5Client(
        endpoint: Endpoint::createTcp(host: MQTT_BROKER_HOST, port: MQTT_BROKER_PORT),
        clientId: 'test-mqtt5-disconnect',
        logger: $logger,
    );

    $client->connect(settings: (new ConnectionSettings())->setMqtt5Options(mqtt5Options: new Mqtt5ConnectionOptions(
        cleanStart: true,
        sessionExpiryInterval: 300,
    )));

    $client->publish(topic: 'foo/bar/baz', message: 'Hello MQTT 5!', qualityOfService: QualityOfService::AT_LEAST_ONCE);

    // Wait for the PUBACK before sending DISCONNECT.
    $client->loop(allowSleep: true, exitWhenQueuesEmpty: true);

    // Send an MQTT 5 DISCONNECT with a reason string, an expiry override and user properties.
    $client->disconnectWithOptions(options: new DisconnectOptions(
        reasonCode: ReasonCode::SUCCESS,
        sessionExpiryInterval: 0,
        reasonString: 'Example finished',
        userProperties: [new UserProperty(name: 'shutdown', value: 'example')],
    ));
} catch (MqttClientException $e) {
    // MqttClientException is the base exception of all exceptions in the library. Catching it will catch all MQTT related exceptions.
    $logger->error('Disconnecting with MQTT 5 options failed. An exception occurred.', ['exception' => $e]);
}
