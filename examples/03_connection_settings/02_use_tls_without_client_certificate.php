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
use PhpMqtt\Client\TlsSettings;
use Psr\Log\LogLevel;

// Create an instance of a PSR-3 compliant logger. For this example, we will also use the logger to log exceptions.
$logger = new SimpleLogger(logLevel: LogLevel::INFO);

try {
    // TLS is configured on the endpoint via TlsSettings. In this example, we allow self-signed certificates
    // for a local development broker. Do not disable peer verification in production.
    $endpoint = Endpoint::createTls(
        host: MQTT_BROKER_HOST,
        port: MQTT_BROKER_TLS_PORT,
        tls: new TlsSettings(
            verifyPeer: false,      // Do not require the self-signed certificate to match the host. Discouraged.
            allowSelfSigned: true,  // Allow self-signed certificates. Discouraged for production use.
        ),
    );

    // Create a new instance of an MQTT client using the TLS endpoint.
    $client = new Mqtt3Client(
        endpoint: $endpoint,
        clientId: 'test-publisher',
        protocol: Mqtt3ProtocolVersion::MQTT_3_1,
        logger: $logger,
    );

    // Connect to the broker with a clean session.
    $client->connect(useCleanSession: true);

    // Publish the message 'Hello world!' on the topic 'foo/bar/baz' using QoS 0.
    $client->publish(
        topic: 'foo/bar/baz',
        message: 'Hello world!',
        qualityOfService: QualityOfService::AT_MOST_ONCE,
    );

    // Gracefully terminate the connection to the broker.
    $client->disconnect();
} catch (MqttClientException $e) {
    // MqttClientException is the base exception of all exceptions in the library. Catching it will catch all MQTT related exceptions.
    $logger->error('Connecting with TLS or publishing with QoS 0 failed. An exception occurred.', ['exception' => $e]);
}
