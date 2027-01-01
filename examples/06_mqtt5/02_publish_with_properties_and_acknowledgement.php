<?php

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../shared/config.php';

use PhpMqtt\Client\AcknowledgementResult;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Examples\Shared\SimpleLogger;
use PhpMqtt\Client\Exceptions\MqttClientException;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\PayloadFormatIndicator;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\UserProperty;
use Psr\Log\LogLevel;

// Create an instance of a PSR-3 compliant logger. For this example, we will also use the logger to log exceptions.
$logger = new SimpleLogger(logLevel: LogLevel::INFO);

try {
    // Create a new MQTT 5 client and configure it to use the shared broker host and port.
    $client = new Mqtt5Client(
        endpoint: Endpoint::createTcp(host: MQTT_BROKER_HOST, port: MQTT_BROKER_PORT),
        clientId: 'test-mqtt5-properties-publisher',
        logger: $logger,
    );

    $client->connect(settings: (new ConnectionSettings())->setMqtt5Options(mqtt5Options: new Mqtt5ConnectionOptions(cleanStart: true)));

    // Publish with MQTT 5 properties and register a callback for the PUBACK result.
    $handle = $client->publishWithOptions(
        topic: 'devices/42/telemetry',
        message: json_encode(['temperature' => 21.5], JSON_THROW_ON_ERROR),
        qualityOfService: QualityOfService::AT_LEAST_ONCE,
        retain: false,
        options: new PublishOptions(
            payloadFormatIndicator: PayloadFormatIndicator::UTF8,
            messageExpiryInterval: 60,
            contentType: 'application/json',
            responseTopic: 'devices/42/commands',
            correlationData: 'request-123',
            userProperties: [new UserProperty(name: 'schema', value: 'v2')],
        ),
        onAcknowledged: function (AcknowledgementResult $result) use ($logger): void {
            if ($result->isError()) {
                $logger->error('The broker rejected the publish with reason code [{reasonCode}]: {reason}.', [
                    'reasonCode' => $result->reasonCode->name,
                    'reason' => $result->reasonString ?? 'no reason given',
                ]);
            } else {
                $logger->info('The broker acknowledged the publish with reason code [{reasonCode}].', [
                    'reasonCode' => $result->reasonCode->name,
                ]);
            }
        },
    );

    $logger->info('Waiting for acknowledgement of packet [{packetId}]...', [
        'packetId' => $handle?->packetIdentifier ?? 'none',
    ]);

    // Run the loop until the PUBACK is processed and the acknowledgement handle is settled.
    $client->loop(allowSleep: true, exitWhenQueuesEmpty: true);

    // Gracefully terminate the connection to the broker.
    $client->disconnect();
} catch (MqttClientException $e) {
    // MqttClientException is the base exception of all exceptions in the library. Catching it will catch all MQTT related exceptions.
    $logger->error('Publishing a message with MQTT 5 properties failed. An exception occurred.', ['exception' => $e]);
}
