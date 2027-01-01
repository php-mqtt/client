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
use PhpMqtt\Client\Repositories\SqliteRepository;
use Psr\Log\LogLevel;

// Create an instance of a PSR-3 compliant logger. For this example, we will also use the logger to log exceptions.
$logger = new SimpleLogger(logLevel: LogLevel::INFO);

try {
    // A durable repository binds one client/session namespace to a SQLite database file. The database
    // file keeps pending publishes and session metadata across PHP processes. The pdo_sqlite extension is required.
    $sessionId = sprintf('sqlite-example@tcp://%s:%d', MQTT_BROKER_HOST, MQTT_BROKER_PORT);
    $repository = SqliteRepository::createForFile(
        databasePath: SQLITE_DATABASE_PATH,
        sessionId: $sessionId,
    );

    // Create a new MQTT 5 client using the durable repository.
    $client = new Mqtt5Client(
        endpoint: Endpoint::createTcp(host: MQTT_BROKER_HOST, port: MQTT_BROKER_PORT),
        clientId: 'test-sqlite-repository-publisher',
        repository: $repository,
        logger: $logger,
    );

    // Persistent session settings allow the broker and the local repository to resume the session.
    $connectionSettings = (new ConnectionSettings())
        ->setMqtt5Options(mqtt5Options: new Mqtt5ConnectionOptions(
            cleanStart: false,
            sessionExpiryInterval: 3600,
        ));

    $client->connect(settings: $connectionSettings);

    // Publish a QoS 1 message. The pending publish is recorded durably before it is sent.
    $client->publish(
        topic: 'examples/sqlite-repository',
        message: 'Hello from the SQLite-backed durable repository!',
        qualityOfService: QualityOfService::AT_LEAST_ONCE,
    );

    // Run the loop until the QoS 1 message is acknowledged.
    $client->loop(allowSleep: true, exitWhenQueuesEmpty: true);

    // Gracefully terminate the connection to the broker.
    $client->disconnect();
} catch (MqttClientException $e) {
    // MqttClientException is the base exception of all exceptions in the library. Catching it will catch all MQTT related exceptions.
    $logger->error('Publishing with the SQLite repository failed. An exception occurred.', ['exception' => $e]);
}
