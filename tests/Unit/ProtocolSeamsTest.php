<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\ConnectionInfo;
use PhpMqtt\Client\Exceptions\InvalidMessageException;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Protocol\Packet;
use PhpMqtt\Client\Protocol\PacketCodec;
use PhpMqtt\Client\Protocol\ProtocolDriver;
use PhpMqtt\Client\Protocol\Session;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakePacket;
use Tests\Fakes\FakePacketCodec;
use Tests\Fakes\FakeProtocolDriver;
use Tests\Fakes\FakeSession;

/**
 * Tests the internal packet codec, protocol driver and session seams with fakes.
 *
 * @package Tests\Unit
 */
class ProtocolSeamsTest extends TestCase
{
    public function testFakesImplementTheInternalSeams(): void
    {
        $this->assertInstanceOf(Packet::class, new FakePacket(MessageType::PUBLISH));
        $this->assertInstanceOf(PacketCodec::class, new FakePacketCodec());
        $this->assertInstanceOf(ProtocolDriver::class, new FakeProtocolDriver());
        $this->assertInstanceOf(Session::class, new FakeSession());
    }

    public function testFakePacketExposesItsMessageType(): void
    {
        $packet = new FakePacket(MessageType::PUBLISH);

        $this->assertSame(MessageType::PUBLISH, $packet->getType());
    }

    public function testFakePacketCodecEncodesPackets(): void
    {
        $codec  = new FakePacketCodec();
        $packet = new FakePacket(MessageType::PING_REQUEST);

        $this->assertSame('PINGREQ', $codec->encode($packet));
        $this->assertSame([$packet], $codec->encodedPackets);
    }

    public function testPacketCodecTryDecodeReportsIncompletePackets(): void
    {
        $codec = new FakePacketCodec();
        $codec->pendingRequiredBytes = 12;

        $packet        = null;
        $requiredBytes = -1;
        $result        = $codec->tryDecode("\x00", $packet, $requiredBytes);

        $this->assertFalse($result);
        $this->assertNull($packet);
        $this->assertSame(12, $requiredBytes);
    }

    public function testPacketCodecTryDecodeReturnsQueuedPackets(): void
    {
        $codec  = new FakePacketCodec();
        $packet = new FakePacket(MessageType::PUBLISH);
        $codec->decodeQueue[] = $packet;

        $decoded       = null;
        $requiredBytes = -1;
        $result        = $codec->tryDecode("\x30\x00", $decoded, $requiredBytes);

        $this->assertTrue($result);
        $this->assertSame($packet, $decoded);
        $this->assertSame(0, $requiredBytes);
    }

    public function testPacketCodecDecodeReturnsQueuedPacket(): void
    {
        $codec  = new FakePacketCodec();
        $packet = new FakePacket(MessageType::PUBLISH_ACKNOWLEDGEMENT);
        $codec->decodeQueue[] = $packet;

        $this->assertSame($packet, $codec->decode("\x40\x02\x00\x01"));
    }

    public function testPacketCodecDecodeWithoutQueuedPacketThrows(): void
    {
        $codec = new FakePacketCodec();

        $this->expectException(InvalidMessageException::class);

        $codec->decode("\x40\x02\x00\x01");
    }

    public function testFakeSessionTracksNegotiatedInfoAndPacketIdentifiers(): void
    {
        $session = new FakeSession();
        $info    = new ConnectionInfo(true);

        $this->assertNull($session->getConnectionInfo());
        $this->assertFalse($session->isConnected());

        $session->setConnectionInfo($info);
        $session->markConnected();

        $this->assertSame($info, $session->getConnectionInfo());
        $this->assertTrue($session->isConnected());
        $this->assertSame(1, $session->nextPacketIdentifier());
        $this->assertSame(2, $session->nextPacketIdentifier());

        $session->markDisconnected();
        $this->assertFalse($session->isConnected());

        $session->reset();
        $this->assertSame(1, $session->resets);
        $this->assertNull($session->getConnectionInfo());
        $this->assertSame(1, $session->nextPacketIdentifier());
    }

    public function testFakeSessionWrapsPacketIdentifier(): void
    {
        $session = new FakeSession();

        for ($i = 0; $i < 65535; $i++) {
            $session->nextPacketIdentifier();
        }

        $this->assertSame(1, $session->nextPacketIdentifier());
    }

    public function testFakeProtocolDriverRecordsUnsubscribeAndLoopCalls(): void
    {
        $driver  = new FakeProtocolDriver();
        $session = new FakeSession();

        $driver->unsubscribe($session, $this->createMock(\PhpMqtt\Client\Runtime\ClientRuntime::class), \PhpMqtt\Client\UnsubscribeOptions::single('events/#'));
        $driver->loopOnce($session, $this->createMock(\PhpMqtt\Client\Runtime\ClientRuntime::class), 0.0);

        $this->assertSame(['unsubscribe', 'loopOnce'], $driver->calls);
        $this->assertSame(['events/#'], $driver->lastUnsubscribeTopicFilters);
        $this->assertSame(1, $driver->loopOnceCalls);
    }
}
