<?php

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../shared/config.php';

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Examples\Shared\SimpleLogger;
use PhpMqtt\Client\Exceptions\MqttClientException;
use PhpMqtt\Client\Exceptions\RepositoryException;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\Repositories\RedisRepository;
use Psr\Log\LogLevel;

// Create an instance of a PSR-3 compliant logger. For this example, we will also use the logger to log exceptions.
$logger = new SimpleLogger(logLevel: LogLevel::INFO);

try {
    if (!class_exists(\Redis::class)) {
        throw new RepositoryException('The ext-redis extension is required to run this example.');
    }

    $redis = new \Redis();
    try {
        if (!$redis->connect(host: REDIS_HOST, port: REDIS_PORT)) {
            throw new RepositoryException('Could not connect to Redis.');
        }
    } catch (\RedisException $e) {
        throw new RepositoryException('Could not connect to Redis: ' . $e->getMessage(), 0, $e);
    }

    // A durable repository binds one client/session namespace to a Redis key prefix. The prefixes keep
    // independent sessions isolated while sharing one Redis instance.
    $sessionId = sprintf('redis-example@tcp://%s:%d', MQTT_BROKER_HOST, MQTT_BROKER_PORT);
    $repository = RedisRepository::create(
        connection: $redis,
        sessionId: $sessionId,
        keyPrefix: REDIS_KEY_PREFIX,
    );

    // Create a new MQTT 5 client using the durable repository.
    $client = new Mqtt5Client(
        endpoint: Endpoint::createTcp(host: MQTT_BROKER_HOST, port: MQTT_BROKER_PORT),
        clientId: 'test-redis-repository-publisher',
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
        topic: 'examples/redis-repository',
        message: 'Hello from the Redis-backed durable repository!',
        qualityOfService: QualityOfService::AT_LEAST_ONCE,
    );

    // Run the loop until the QoS 1 message is acknowledged.
    $client->loop(allowSleep: true, exitWhenQueuesEmpty: true);

    // Gracefully terminate the connection to the broker.
    $client->disconnect();
} catch (MqttClientException $e) {
    // MqttClientException is the base exception of all exceptions in the library. Catching it will catch all MQTT related exceptions.
    $logger->error('Publishing with the Redis repository failed. An exception occurred.', ['exception' => $e]);
}
