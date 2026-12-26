<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\ConnectionInfo;
use PhpMqtt\Client\Protocol\Mqtt5\Mqtt5Session;
use PHPUnit\Framework\TestCase;

/**
 * Tests the MQTT 5 session state.
 *
 * @package Tests\Unit\Mqtt5
 */
class Mqtt5SessionTest extends TestCase
{
    public function testSessionTracksConnectionInfoAndConnectionState(): void
    {
        $session = new Mqtt5Session();
        $info    = new ConnectionInfo(sessionPresent: true, serverKeepAlive: 15);

        $this->assertNull($session->getConnectionInfo());
        $this->assertFalse($session->isConnected());

        $session->setConnectionInfo($info);
        $session->markConnected();

        $this->assertSame($info, $session->getConnectionInfo());
        $this->assertTrue($session->isConnected());

        $session->markDisconnected();

        $this->assertFalse($session->isConnected());
        $this->assertSame($info, $session->getConnectionInfo());
    }

    public function testSessionAllocatesPacketIdentifiersAndWrapsAround(): void
    {
        $session = new Mqtt5Session();

        $this->assertSame(1, $session->nextPacketIdentifier());
        $this->assertSame(2, $session->nextPacketIdentifier());

        for ($i = 0; $i < 65532; $i++) {
            $session->nextPacketIdentifier();
        }

        $this->assertSame(65535, $session->nextPacketIdentifier());
        $this->assertSame(1, $session->nextPacketIdentifier());
    }

    public function testResetClearsConnectionInfoAndPacketIdentifiers(): void
    {
        $session = new Mqtt5Session();
        $session->setConnectionInfo(new ConnectionInfo(sessionPresent: true));
        $session->markConnected();
        $session->nextPacketIdentifier();

        $session->reset();

        $this->assertNull($session->getConnectionInfo());
        $this->assertFalse($session->isConnected());
        $this->assertSame(1, $session->nextPacketIdentifier());
    }
}
