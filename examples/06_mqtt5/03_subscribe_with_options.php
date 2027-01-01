<?php

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../shared/config.php';

use PhpMqtt\Client\AcknowledgementResult;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Examples\Shared\SimpleLogger;
use PhpMqtt\Client\Exceptions\MqttClientException;
use PhpMqtt\Client\MessageContext;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\RetainHandling;
use PhpMqtt\Client\SubscribeOptions;
use PhpMqtt\Client\SubscriptionOptions;
use PhpMqtt\Client\UserProperty;
use Psr\Log\LogLevel;

// Create an instance of a PSR-3 compliant logger. For this example, we will also use the logger to log exceptions.
$logger = new SimpleLogger(logLevel: LogLevel::INFO);

try {
    // Create a new MQTT 5 client and configure it to use the shared broker host and port.
    $client = new Mqtt5Client(
        endpoint: Endpoint::createTcp(host: MQTT_BROKER_HOST, port: MQTT_BROKER_PORT),
        clientId: 'test-mqtt5-subscriber',
        logger: $logger,
    );

    $client->connect(settings: (new ConnectionSettings())->setMqtt5Options(mqtt5Options: new Mqtt5ConnectionOptions(cleanStart: true)));

    // Subscribe with MQTT 5 subscription options, a subscription identifier and a completion callback for the SUBACK.
    $client->subscribeWithOptions(
        SubscribeOptions::single(subscription: new SubscriptionOptions(
            topicFilter: 'sensors/+/temperature',
            qualityOfService: QualityOfService::AT_LEAST_ONCE,
            noLocal: true,
            retainAsPublished: false,
            retainHandling: RetainHandling::SEND_IF_NEW,
            subscriptionIdentifier: 7,
            userProperties: [new UserProperty(name: 'consumer', value: 'mqtt5-subscriber-example')],
            callback: function (
                string $topic,
                string $message,
                bool $retained,
                array $matchedWildcards,
                MessageContext $context,
            ) use ($logger, $client): void {
                $logger->info('Received MQTT 5 message on [{topic}]: {message}', [
                    'topic' => $topic,
                    'message' => $message,
                    'retained' => $retained ? 'yes' : 'no',
                    'matchedWildcards' => implode(',', $matchedWildcards),
                    'subscriptionIds' => implode(',', $context->getSubscriptionIdentifiers()),
                    'contentType' => $context->getProperties()->contentType ?? 'none',
                    'userProperties' => array_map(
                        fn (UserProperty $property): string => $property->name . '=' . $property->value,
                        $context->getProperties()->userProperties
                    ),
                ]);

                // After receiving the first message, stop listening for messages.
                $client->interrupt();
            },
        )),
        onAcknowledged: function (AcknowledgementResult $result) use ($logger): void {
            foreach ($result->filterResults as $filterResult) {
                if ($filterResult->isError()) {
                    $logger->error('The broker rejected subscription [{topicFilter}] with reason code [{reasonCode}].', [
                        'topicFilter' => $filterResult->topicFilter,
                        'reasonCode' => $filterResult->reasonCode->name,
                    ]);
                } else {
                    $logger->info('Subscription [{topicFilter}] granted with reason code [{reasonCode}].', [
                        'topicFilter' => $filterResult->topicFilter,
                        'reasonCode' => $filterResult->reasonCode->name,
                    ]);
                }
            }
        },
    );

    // Stop the loop after 30 seconds if no message arrives; publish one from another client to see the callback.
    $client->registerLoopEventHandler(function (Mqtt5Client $client, float $elapsedTime) use ($logger): void {
        if ($elapsedTime >= 30) {
            $logger->info('No message received within 30 seconds; stopping the loop.');
            $client->interrupt();
        }
    });

    // The loop is required to receive messages and process SUBACK.
    $client->loop(allowSleep: true);

    // Gracefully terminate the connection to the broker.
    $client->disconnect();
} catch (MqttClientException $e) {
    // MqttClientException is the base exception of all exceptions in the library. Catching it will catch all MQTT related exceptions.
    $logger->error('Subscribing to a topic using MQTT 5 failed. An exception occurred.', ['exception' => $e]);
}
