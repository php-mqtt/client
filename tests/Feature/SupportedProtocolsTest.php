<?php

declare(strict_types=1);

namespace Tests\Feature;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ProtocolVersion;
use Tests\TestCase;

/**
 * Tests the protocols supported (and not supported) by the client.
 *
 * @package Tests\Feature
 */
class SupportedProtocolsTest extends TestCase
{
    public function test_client_supports_mqtt_3_1_protocol(): void
    {
        $client = new Mqtt3Client(Endpoint::createTcp($this->mqttBrokerHost, $this->mqttBrokerPort), 'test-protocol', Mqtt3ProtocolVersion::MQTT_3_1);

        $this->assertInstanceOf(Mqtt3Client::class, $client);
    }

    public function test_client_supports_mqtt_3_1_1_protocol(): void
    {
        $client = new Mqtt3Client(Endpoint::createTcp($this->mqttBrokerHost, $this->mqttBrokerPort), 'test-protocol', Mqtt3ProtocolVersion::MQTT_3_1_1);

        $this->assertInstanceOf(Mqtt3Client::class, $client);
    }

    public function test_client_only_accepts_mqtt_3_protocol_version_enum(): void
    {
        $this->expectException(\TypeError::class);

        new Mqtt3Client(Endpoint::createTcp($this->mqttBrokerHost, $this->mqttBrokerPort), 'test-protocol', '3'); // NOSONAR
    }

    public function test_client_does_not_accept_wrong_protocol_version_for_mqtt_3(): void
    {
        $this->expectException(\TypeError::class);

        new Mqtt3Client(Endpoint::createTcp($this->mqttBrokerHost, $this->mqttBrokerPort), 'test-protocol', '5'); // NOSONAR
    }

    public function test_client_does_not_accept_mqtt_5_protocol_version_enum_for_mqtt_3(): void
    {
        $this->expectException(\TypeError::class);

        new Mqtt3Client(Endpoint::createTcp($this->mqttBrokerHost, $this->mqttBrokerPort), 'test-protocol', Mqtt5ProtocolVersion::MQTT_5_0); // NOSONAR
    }

    public function test_mqtt_5_client_supports_mqtt_5_0_protocol(): void
    {
        $client = new Mqtt5Client(Endpoint::createTcp($this->mqttBrokerHost, $this->mqttBrokerPort), 'test-protocol', Mqtt5ProtocolVersion::MQTT_5_0);

        $this->assertInstanceOf(Mqtt5Client::class, $client);
    }

    public function test_mqtt_5_client_does_not_accept_mqtt_3_protocol_version_enum(): void
    {
        $this->expectException(\TypeError::class);

        new Mqtt5Client(Endpoint::createTcp($this->mqttBrokerHost, $this->mqttBrokerPort), 'test-protocol', Mqtt3ProtocolVersion::MQTT_3_1_1); // NOSONAR
    }
}
