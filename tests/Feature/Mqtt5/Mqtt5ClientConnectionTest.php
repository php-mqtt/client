<?php

declare(strict_types=1);

namespace Tests\Feature\Mqtt5;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\TlsSettings;
use PhpMqtt\Client\WillOptions;
use Tests\TestCase;

/**
 * MQTT 5 client connection integration tests against a real Mosquitto 2.x broker.
 *
 * @package Tests\Feature\Mqtt5
 */
class Mqtt5ClientConnectionTest extends TestCase
{
    public function testClientConnectsNegotiatesAndDisconnects(): void
    {
        $client = new Mqtt5Client(Endpoint::createTcp($this->mqttBrokerHost, $this->mqttBrokerPort), $this->uniqueClientId('mqtt5-connect'));

        $client->connect(null, true);

        $this->assertTrue($client->isConnected());

        $info = $client->getConnectionInfo();

        $this->assertNotNull($info);
        $this->assertSame(ReasonCode::SUCCESS, $info->reasonCode);
        $this->assertFalse($info->sessionPresent);
        $this->assertGreaterThanOrEqual(1, $info->receiveMaximum);
        $this->assertGreaterThanOrEqual(1, $info->maximumPacketSize);
        $this->assertGreaterThanOrEqual(0, $info->topicAliasMaximum);
        $this->assertGreaterThanOrEqual(0, $info->maximumQos);
        $this->assertLessThanOrEqual(2, $info->maximumQos);

        $client->disconnect();

        $this->assertFalse($client->isConnected());
    }

    public function testClientConnectsWithExplicitCleanStartAndSessionExpiry(): void
    {
        $client = new Mqtt5Client(Endpoint::createTcp($this->mqttBrokerHost, $this->mqttBrokerPort), $this->uniqueClientId('mqtt5-options'));
        $settings = (new ConnectionSettings())
            ->setKeepAliveInterval(30)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true, sessionExpiryInterval: 120));

        $client->connect($settings);

        $this->assertTrue($client->isConnected());
        $this->assertNotNull($client->getConnectionInfo());
        $this->assertFalse($client->getConnectionInfo()->sessionPresent);

        $client->disconnect();
    }

    public function testClientReceivesSessionPresentOnReconnectWithSessionExpiry(): void
    {
        $clientId = $this->uniqueClientId('mqtt5-session');
        $identity = (new ConnectionSettings())
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true, sessionExpiryInterval: 120));

        $first = new Mqtt5Client(Endpoint::createTcp($this->mqttBrokerHost, $this->mqttBrokerPort), $clientId);
        $first->connect($identity);
        $this->assertNotNull($first->getConnectionInfo());
        $this->assertFalse($first->getConnectionInfo()->sessionPresent);
        $first->disconnect();

        $repository = new \PhpMqtt\Client\Repositories\MemoryRepository();
        $repository->upsertSubscription(new \PhpMqtt\Client\Persistence\SubscriptionRecord('session/#', 0));

        $second = new Mqtt5Client(
            Endpoint::createTcp($this->mqttBrokerHost, $this->mqttBrokerPort),
            $clientId,
            repository: $repository
        );
        $resume = (new ConnectionSettings())
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: false, sessionExpiryInterval: 120));
        $second->connect($resume);

        $this->assertNotNull($second->getConnectionInfo());
        $this->assertTrue($second->getConnectionInfo()->sessionPresent);

        $second->disconnect();
    }

    public function testClientWithCleanStartDiscardsExistingSession(): void
    {
        $clientId = $this->uniqueClientId('mqtt5-clean-start');
        $identity = (new ConnectionSettings())
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true, sessionExpiryInterval: 120));

        $first = new Mqtt5Client(Endpoint::createTcp($this->mqttBrokerHost, $this->mqttBrokerPort), $clientId);
        $first->connect($identity);
        $first->disconnect();

        $second = new Mqtt5Client(Endpoint::createTcp($this->mqttBrokerHost, $this->mqttBrokerPort), $clientId);
        $second->connect($identity);

        $this->assertNotNull($second->getConnectionInfo());
        $this->assertFalse($second->getConnectionInfo()->sessionPresent);

        $second->disconnect();
    }

    public function testClientReceivesAssignedClientIdentifierWhenConnectingWithEmptyClientId(): void
    {
        $client = new Mqtt5Client(Endpoint::createTcp($this->mqttBrokerHost, $this->mqttBrokerPort), '');

        $client->connect(null, true);

        $info = $client->getConnectionInfo();

        $this->assertNotNull($info);
        $this->assertNotNull($info->assignedClientIdentifier);
        $this->assertNotSame('', $info->assignedClientIdentifier);

        $client->disconnect();
    }

    public function testClientAcceptsUsernameAndPasswordOnAuthenticatedListener(): void
    {
        $client = new Mqtt5Client(
            Endpoint::createTcp($this->mqttBrokerHost, $this->mqttBrokerPortWithAuthentication),
            $this->uniqueClientId('mqtt5-auth')
        );
        $settings = (new ConnectionSettings())
            ->setUsername($this->mqttBrokerUsername)
            ->setPassword($this->mqttBrokerPassword)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true));

        $client->connect($settings);

        $this->assertTrue($client->isConnected());
        $this->assertNotNull($client->getConnectionInfo());

        $client->disconnect();
    }

    public function testClientRejectsInvalidCredentialsWithErrorConnack(): void
    {
        $client = new Mqtt5Client(
            Endpoint::createTcp($this->mqttBrokerHost, $this->mqttBrokerPortWithAuthentication),
            $this->uniqueClientId('mqtt5-auth-fail')
        );
        $settings = (new ConnectionSettings())
            ->setUsername($this->mqttBrokerUsername)
            ->setPassword('definitely-wrong-password')
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true));

        try {
            $client->connect($settings);
            $this->fail('Expected a connection failure exception.');
        } catch (ConnectingToBrokerFailedException $e) {
            $this->assertContains($e->getCode(), [
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_INVALID_CREDENTIALS,
                ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_UNAUTHORIZED,
            ]);
            $this->assertContains($e->getConnectionErrorCode(), ['0x86', '0x87']);
        }

        $this->assertFalse($client->isConnected());
        $this->assertNull($client->getConnectionInfo());
    }

    public function testClientConnectsWithBasicWill(): void
    {
        $client = new Mqtt5Client(Endpoint::createTcp($this->mqttBrokerHost, $this->mqttBrokerPort), $this->uniqueClientId('mqtt5-will'));
        $settings = (new ConnectionSettings())
            ->setMqtt5Options(new Mqtt5ConnectionOptions(
                cleanStart: true,
                will: new WillOptions($this->uniqueTopic('last-will'), 'offline', 1, false)
            ));

        $client->connect($settings);

        $this->assertTrue($client->isConnected());

        $client->disconnect();
    }

    public function testClientConnectsOverTlsWithValidatedCertificate(): void
    {
        if ($this->skipTlsTests) {
            $this->markTestSkipped('TLS tests are disabled.');
        }

        $client = new Mqtt5Client(
            Endpoint::createTls(
                $this->mqttBrokerHost,
                $this->mqttBrokerTlsPort,
                new TlsSettings(certificateAuthorityFile: $this->tlsCertificateDirectory . '/ca.crt'),
            ),
            $this->uniqueClientId('mqtt5-tls')
        );
        $settings = (new ConnectionSettings())
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true));

        $client->connect($settings);

        $this->assertTrue($client->isConnected());
        $this->assertNotNull($client->getConnectionInfo());

        $client->disconnect();
    }
}
