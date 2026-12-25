<?php

declare(strict_types=1);

namespace Tests\Feature;

use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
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
        $client = new Mqtt3Client($this->mqttBrokerHost, $this->mqttBrokerPort, 'test-protocol', Mqtt3ProtocolVersion::MQTT_3_1);

        $this->assertInstanceOf(Mqtt3Client::class, $client);
    }

    public function test_client_supports_mqtt_3_1_1_protocol(): void
    {
        $client = new Mqtt3Client($this->mqttBrokerHost, $this->mqttBrokerPort, 'test-protocol', Mqtt3ProtocolVersion::MQTT_3_1_1);

        $this->assertInstanceOf(Mqtt3Client::class, $client);
    }

    public function test_client_only_accepts_mqtt_3_protocol_version_enum(): void
    {
        $this->expectException(\TypeError::class);

        new Mqtt3Client($this->mqttBrokerHost, $this->mqttBrokerPort, 'test-protocol', '3');
    }

    public function test_client_does_not_accept_wrong_protocol_version_for_mqtt_3(): void
    {
        $this->expectException(\TypeError::class);

        new Mqtt3Client($this->mqttBrokerHost, $this->mqttBrokerPort, 'test-protocol', '5');
    }
}
