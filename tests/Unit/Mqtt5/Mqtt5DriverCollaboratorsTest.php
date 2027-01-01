<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\ConnectionInfo;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Protocol\Mqtt5\Mqtt5ConnectionNegotiator;
use PhpMqtt\Client\Protocol\Mqtt5\Mqtt5DriverContext;
use PhpMqtt\Client\Protocol\Mqtt5\Mqtt5InboundDispatcher;
use PhpMqtt\Client\Protocol\Mqtt5\Mqtt5OutboundQueue;
use PhpMqtt\Client\Protocol\Mqtt5\Mqtt5PacketGateway;
use PhpMqtt\Client\Protocol\Mqtt5\Mqtt5ProtocolDriver;
use PhpMqtt\Client\Protocol\Mqtt5\Mqtt5Session;
use PhpMqtt\Client\Protocol\Mqtt5\Mqtt5SubscriptionManager;
use PhpMqtt\Client\Protocol\Mqtt5\PingReqPacket;
use PHPUnit\Framework\TestCase;

/**
 * Tests the internal collaborator seams of the MQTT 5 protocol driver.
 *
 * @package Tests\Unit\Mqtt5
 */
class Mqtt5DriverCollaboratorsTest extends TestCase
{
    public function testDriverAndCollaboratorsStayWithinSonarMethodLimit(): void
    {
        $classes = [
            Mqtt5ProtocolDriver::class,
            Mqtt5DriverContext::class,
            Mqtt5PacketGateway::class,
            Mqtt5ConnectionNegotiator::class,
            Mqtt5SubscriptionManager::class,
            Mqtt5OutboundQueue::class,
            Mqtt5InboundDispatcher::class,
        ];

        foreach ($classes as $class) {
            $methods = (new \ReflectionClass($class))->getMethods();

            $this->assertLessThanOrEqual(40, count($methods), sprintf('%s exceeds the Sonar method limit.', $class));
        }
    }

    public function testContextPrefersActiveSessionOverProvidedSession(): void
    {
        $context       = new Mqtt5DriverContext();
        $activeSession = new Mqtt5Session();
        $context->session = $activeSession;

        $this->assertSame($activeSession, $context->getSession(new Mqtt5Session()));
        $this->assertSame($activeSession, $context->getSessionFromDriver());
    }

    public function testContextFallsBackToProvidedSession(): void
    {
        $context = new Mqtt5DriverContext();
        $session = new Mqtt5Session();

        $this->assertSame($session, $context->getSession($session));
    }

    public function testContextRejectsMissingSessionAndRepository(): void
    {
        $context = new Mqtt5DriverContext();

        try {
            $context->getSessionFromDriver();
            $this->fail('Expected a LogicException for a missing active session.');
        } catch (\LogicException) {
            // Expected.
        }

        try {
            $context->getRepository();
            $this->fail('Expected a LogicException for a missing repository.');
        } catch (\LogicException) {
            // Expected.
        }

        $this->expectException(\LogicException::class);
        $context->getSession(new \Tests\Fakes\FakeSession());
    }

    public function testGatewayEnforcesNegotiatedMaximumOutboundPacketSize(): void
    {
        $context = new Mqtt5DriverContext();
        $gateway = new Mqtt5PacketGateway($context);
        $session = new Mqtt5Session();
        $session->setConnectionInfo(new ConnectionInfo(maximumPacketSize: 1));

        $this->expectException(ProtocolViolationException::class);
        $gateway->encodeOutboundPacket($session, new PingReqPacket());
    }
}
