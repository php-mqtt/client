<?php

declare(strict_types=1);

require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/../shared/config.php';

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Examples\Shared\SimpleLogger;
use PhpMqtt\Client\Exceptions\ConfigurationInvalidException;
use PhpMqtt\Client\Exceptions\MqttClientException;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\TlsSettings;
use Psr\Log\LogLevel;

// Create an instance of a PSR-3 compliant logger. For this example, we will also use the logger to log exceptions.
$logger = new SimpleLogger(logLevel: LogLevel::INFO);

try {
    // Configure the CA file, client certificate and client key in shared/config.php. Peer and hostname
    // verification stay enabled; never disable them for a client-certificate connection in production.
    if (TLS_SERVER_CA_FILE === '' || TLS_CLIENT_CERTIFICATE_FILE === '' || TLS_CLIENT_CERTIFICATE_KEY_FILE === '') {
        throw new ConfigurationInvalidException(
            'Configure TLS_SERVER_CA_FILE, TLS_CLIENT_CERTIFICATE_FILE and TLS_CLIENT_CERTIFICATE_KEY_FILE in examples/shared/config.php.'
        );
    }

    $tlsSettings = new TlsSettings(
        certificateAuthorityFile: TLS_SERVER_CA_FILE,
        clientCertificateFile: TLS_CLIENT_CERTIFICATE_FILE,
        clientCertificateKeyFile: TLS_CLIENT_CERTIFICATE_KEY_FILE,
        clientCertificateKeyPassphrase: TLS_CLIENT_CERTIFICATE_KEY_PASSPHRASE !== '' ? TLS_CLIENT_CERTIFICATE_KEY_PASSPHRASE : null,
    );

    $endpoint = Endpoint::createTls(
        host: MQTT_BROKER_HOST,
        port: MQTT_BROKER_TLS_PORT,
        tls: $tlsSettings,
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
