<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\OutboundTopicAliasPolicy;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PhpMqtt\Client\UserProperty;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Harness\FakePeerTransport;
use Tests\Harness\Mqtt5Wire;
use Tests\Harness\ReceivedPacket;
use Tests\Harness\ScriptedPeer;

/**
 * Tests opt-in automatic outbound topic-alias compression.
 *
 * @package Tests\Unit\Mqtt5
 */
class Mqtt5TopicAliasCompressionTest extends TestCase
{
    public function testDefaultBehaviorSendsFullTopicOnEveryPublish(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->connackProperties = ['topicAliasMaximum' => 5];

        $client = $this->createClient($peer);
        $client->connect($this->settings());

        $client->publishWithOptions('events/alias', 'one');
        $client->publishWithOptions('events/alias', 'two');

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);

        $this->assertCount(2, $publishes);
        $this->assertSame('events/alias', $publishes[0]->decoded['topic']);
        $this->assertSame('events/alias', $publishes[1]->decoded['topic']);
        $this->assertArrayNotHasKey('topicAlias', $publishes[0]->decoded['properties']);
        $this->assertArrayNotHasKey('topicAlias', $publishes[1]->decoded['properties']);
    }

    public function testAutomaticCompressionEstablishesMappingAndSendsAliasOnlyPublishes(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->connackProperties = ['topicAliasMaximum' => 5];

        $client = $this->createClient($peer);
        $client->connect($this->settings(new OutboundTopicAliasPolicy()));

        $client->publishWithOptions('events/alias', 'one');
        $client->publishWithOptions('events/alias', 'two');
        $client->publishWithOptions('events/alias', 'three');

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);

        $this->assertCount(3, $publishes);
        $this->assertSame('events/alias', $publishes[0]->decoded['topic']);
        $this->assertSame(1, $publishes[0]->decoded['properties']['topicAlias']);
        $this->assertSame('', $publishes[1]->decoded['topic']);
        $this->assertSame(1, $publishes[1]->decoded['properties']['topicAlias']);
        $this->assertSame('', $publishes[2]->decoded['topic']);
        $this->assertSame(1, $publishes[2]->decoded['properties']['topicAlias']);
        $this->assertSame('two', $publishes[1]->decoded['payload']);
        $this->assertSame('three', $publishes[2]->decoded['payload']);
    }

    public function testAutomaticCompressionPreservesPublishPropertiesOnAliasOnlyPackets(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->connackProperties = ['topicAliasMaximum' => 5];

        $client = $this->createClient($peer);
        $client->connect($this->settings(new OutboundTopicAliasPolicy()));

        $options = new PublishOptions(
            contentType: 'text/plain',
            userProperties: [new UserProperty('trace', 'abc')]
        );

        $client->publishWithOptions('events/properties', 'one', options: $options);
        $client->publishWithOptions('events/properties', 'two', options: $options);

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);

        $this->assertCount(2, $publishes);
        $this->assertSame('', $publishes[1]->decoded['topic']);
        $this->assertSame(1, $publishes[1]->decoded['properties']['topicAlias']);
        $this->assertSame('text/plain', $publishes[1]->decoded['properties']['contentType']);
        $this->assertSame([['trace', 'abc']], $publishes[1]->decoded['properties']['userProperty']);
    }

    public function testBrokerTopicAliasMaximumLimitsAutomaticAliasSelection(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->connackProperties = ['topicAliasMaximum' => 0];

        $client = $this->createClient($peer);
        $client->connect($this->settings(new OutboundTopicAliasPolicy()));

        $client->publishWithOptions('events/alias', 'one');
        $client->publishWithOptions('events/alias', 'two');

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);

        $this->assertCount(2, $publishes);
        $this->assertSame('events/alias', $publishes[0]->decoded['topic']);
        $this->assertSame('events/alias', $publishes[1]->decoded['topic']);
        $this->assertArrayNotHasKey('topicAlias', $publishes[0]->decoded['properties']);
        $this->assertArrayNotHasKey('topicAlias', $publishes[1]->decoded['properties']);
    }

    public function testPolicyMaximumAliasesCapsTheNegotiatedBrokerMaximum(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->connackProperties = ['topicAliasMaximum' => 5];

        $client = $this->createClient($peer);
        $client->connect($this->settings(new OutboundTopicAliasPolicy(maximumAliases: 1)));

        $client->publishWithOptions('events/alpha', 'a');
        $client->publishWithOptions('events/beta', 'b');
        $client->publishWithOptions('events/alpha', 'c');

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);

        $this->assertCount(3, $publishes);
        $this->assertSame(['events/alpha', 'events/beta', 'events/alpha'], array_map(
            static fn (ReceivedPacket $packet): string => $packet->decoded['topic'],
            $publishes
        ));
        $this->assertSame([1, 1, 1], array_map(
            static fn (ReceivedPacket $packet): int => $packet->decoded['properties']['topicAlias'],
            $publishes
        ));
    }

    public function testLeastRecentlyUsedAutomaticAliasIsReusedWhenCapacityIsExhausted(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->connackProperties = ['topicAliasMaximum' => 2];

        $client = $this->createClient($peer);
        $client->connect($this->settings(new OutboundTopicAliasPolicy()));

        $client->publishWithOptions('events/a', 'a1');
        $client->publishWithOptions('events/b', 'b1');
        $client->publishWithOptions('events/a', 'a2');
        $client->publishWithOptions('events/c', 'c1');
        $client->publishWithOptions('events/b', 'b2');

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);

        $this->assertCount(5, $publishes);
        $this->assertSame(['events/a', 'events/b', '', 'events/c', 'events/b'], array_map(
            static fn (ReceivedPacket $packet): string => $packet->decoded['topic'],
            $publishes
        ));
        $this->assertSame([1, 2, 1, 2, 1], array_map(
            static fn (ReceivedPacket $packet): int => $packet->decoded['properties']['topicAlias'],
            $publishes
        ));
        $this->assertSame('events/c', $peer->resolveClientTopicAlias(2));
        $this->assertSame('events/b', $peer->resolveClientTopicAlias(1));
    }

    public function testManualAliasMappingsAreNotEvictedByAutomaticCompression(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->connackProperties = ['topicAliasMaximum' => 1];

        $client = $this->createClient($peer);
        $client->connect($this->settings(new OutboundTopicAliasPolicy()));

        $client->publishWithOptions('events/manual', 'one', options: new PublishOptions(topicAlias: 1));
        $client->publishWithOptions('events/automatic', 'two');
        $client->publishWithOptions('', 'three', options: new PublishOptions(topicAlias: 1));

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);

        $this->assertCount(3, $publishes);
        $this->assertSame('events/manual', $publishes[0]->decoded['topic']);
        $this->assertSame(1, $publishes[0]->decoded['properties']['topicAlias']);
        $this->assertSame('events/automatic', $publishes[1]->decoded['topic']);
        $this->assertArrayNotHasKey('topicAlias', $publishes[1]->decoded['properties']);
        $this->assertSame('', $publishes[2]->decoded['topic']);
        $this->assertSame(1, $publishes[2]->decoded['properties']['topicAlias']);
    }

    public function testManualAliasReplacementInvalidatesAutomaticMappingForPreviousTopic(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->connackProperties = ['topicAliasMaximum' => 1];

        $client = $this->createClient($peer);
        $client->connect($this->settings(new OutboundTopicAliasPolicy()));

        $client->publishWithOptions('events/automatic', 'one');
        $client->publishWithOptions('events/manual', 'two', options: new PublishOptions(topicAlias: 1));
        $client->publishWithOptions('events/automatic', 'three');

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);

        $this->assertCount(3, $publishes);
        $this->assertSame('events/automatic', $publishes[0]->decoded['topic']);
        $this->assertSame(1, $publishes[0]->decoded['properties']['topicAlias']);
        $this->assertSame('events/manual', $publishes[1]->decoded['topic']);
        $this->assertSame(1, $publishes[1]->decoded['properties']['topicAlias']);
        $this->assertSame('events/automatic', $publishes[2]->decoded['topic']);
        $this->assertArrayNotHasKey('topicAlias', $publishes[2]->decoded['properties']);
    }

    public function testUserSuppliedTopicAliasBypassesAutomaticCompressionForThatPublish(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->connackProperties = ['topicAliasMaximum' => 5];

        $client = $this->createClient($peer);
        $client->connect($this->settings(new OutboundTopicAliasPolicy()));

        $client->publishWithOptions('events/alpha', 'one', options: new PublishOptions(topicAlias: 2));
        $client->publishWithOptions('events/beta', 'two');
        $client->publishWithOptions('events/alpha', 'three');

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);

        $this->assertCount(3, $publishes);
        $this->assertSame('events/alpha', $publishes[0]->decoded['topic']);
        $this->assertSame(2, $publishes[0]->decoded['properties']['topicAlias']);
        $this->assertSame('events/beta', $publishes[1]->decoded['topic']);
        $this->assertSame(1, $publishes[1]->decoded['properties']['topicAlias']);
        $this->assertSame('', $publishes[2]->decoded['topic']);
        $this->assertSame(2, $publishes[2]->decoded['properties']['topicAlias']);
    }

    public function testQueuedPublishesReceiveAliasCompressionWhenActuallyTransmitted(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->autoAckPublish    = false;
        $peer->connackProperties = [
            'receiveMaximum'  => 1,
            'topicAliasMaximum' => 2,
        ];

        $client = $this->createClient($peer);
        $client->connect($this->settings(new OutboundTopicAliasPolicy()));

        $first  = $client->publishWithOptions('events/alpha', 'one', qualityOfService: 1);
        $second = $client->publishWithOptions('events/alpha', 'two', qualityOfService: 1);
        $third  = $client->publishWithOptions('events/beta', 'three', qualityOfService: 1);

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertNotNull($third);
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH));

        $peer->sendPubAck($first->packetIdentifier);
        $client->loopOnce(0.0);

        $peer->sendPubAck($second->packetIdentifier);
        $client->loopOnce(0.0);

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);

        $this->assertCount(3, $publishes);
        $this->assertSame(['events/alpha', '', 'events/beta'], array_map(
            static fn (ReceivedPacket $packet): string => $packet->decoded['topic'],
            $publishes
        ));
        $this->assertSame([1, 1, 2], array_map(
            static fn (ReceivedPacket $packet): int => $packet->decoded['properties']['topicAlias'],
            $publishes
        ));

        $peer->sendPubAck($third->packetIdentifier);
        $client->loopOnce(0.0);
    }

    public function testReconnectReplayReestablishesAliasMappingsWithFullTopic(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->autoAckPublish    = false;
        $peer->connackProperties = ['topicAliasMaximum' => 5];
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = true;
        });

        $client = $this->createClient($peer);
        $client->connect($this->reconnectingSettings(new OutboundTopicAliasPolicy()));

        $client->publishWithOptions('events/replayed', 'one', qualityOfService: 1);
        $client->publishWithOptions('events/replayed', 'two', qualityOfService: 1);

        $peer->dropConnection();
        $client->publishWithOptions('events/trigger', 'go');

        $replayed = array_values(array_filter(
            $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH),
            static fn (ReceivedPacket $packet): bool => $packet->connectionIndex === 2
        ));

        $this->assertCount(2, $replayed);
        $this->assertSame('events/replayed', $replayed[0]->decoded['topic']);
        $this->assertSame(1, $replayed[0]->decoded['properties']['topicAlias']);
        $this->assertTrue($replayed[0]->decoded['dup']);
        $this->assertSame('', $replayed[1]->decoded['topic']);
        $this->assertSame(1, $replayed[1]->decoded['properties']['topicAlias']);
        $this->assertTrue($replayed[1]->decoded['dup']);
    }

    public function testReplayRespectsNewBrokerAliasMaximumAfterReconnect(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->autoAckPublish    = false;
        $peer->connackProperties = ['topicAliasMaximum' => 5];
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = true;
            $peer->connackProperties     = ['topicAliasMaximum' => 0];
        });

        $client = $this->createClient($peer);
        $client->connect($this->reconnectingSettings(new OutboundTopicAliasPolicy()));

        $client->publishWithOptions('events/replayed', 'one', qualityOfService: 1);

        $peer->dropConnection();
        $client->publishWithOptions('events/trigger', 'go');

        $replayed = array_values(array_filter(
            $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH),
            static fn (ReceivedPacket $packet): bool => $packet->connectionIndex === 2
        ));

        $this->assertCount(1, $replayed);
        $this->assertSame('events/replayed', $replayed[0]->decoded['topic']);
        $this->assertArrayNotHasKey('topicAlias', $replayed[0]->decoded['properties']);
    }

    public function testPublishHookPublishingRecursivelyDoesNotSendStaleAliasOnlyPacket(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->connackProperties = ['topicAliasMaximum' => 1];

        $client = $this->createClient($peer);
        $client->connect($this->settings(new OutboundTopicAliasPolicy()));

        $client->publishWithOptions('events/a', 'first');

        $client->registerPublishEventHandler(static function (
            Mqtt5Client $client,
            string $topic,
            string $message
        ): void {
            if ($topic === 'events/a' && $message === 'outer') {
                $client->publishWithOptions('events/b', 'inner');
            }
        });

        $client->publishWithOptions('events/a', 'outer');

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);

        $this->assertCount(3, $publishes);
        $this->assertSame('events/a', $publishes[0]->decoded['topic']);
        $this->assertSame('events/b', $publishes[1]->decoded['topic']);
        $this->assertSame('events/a', $publishes[2]->decoded['topic']);
        $this->assertSame(1, $publishes[2]->decoded['properties']['topicAlias']);
        $this->assertSame('events/a', $peer->resolveClientTopicAlias(1));
    }

    public function testPublishHookReconnectRevalidatesAgainstNewConnectionSession(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->connackProperties = ['topicAliasMaximum' => 1];
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = true;
        });

        $client = $this->createClient($peer);
        $client->connect($this->reconnectingSettings(new OutboundTopicAliasPolicy()));

        $client->publishWithOptions('events/a', 'first');

        $client->registerPublishEventHandler(static function (
            Mqtt5Client $client,
            string $topic,
            string $message,
            ?int $messageId,
            int $qualityOfService,
            bool $retain
        ) use ($peer): void {
            if ($topic === 'events/a' && $message === 'outer') {
                $peer->dropConnection();
                $client->publishWithOptions('events/trigger', 'inner');
            }
        });

        $client->publishWithOptions('events/a', 'outer');

        $this->assertSame(2, $peer->connectionCount());

        $replayed = array_values(array_filter(
            $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH),
            static fn (ReceivedPacket $packet): bool => $packet->connectionIndex === 2
        ));

        $this->assertCount(1, $replayed);
        $this->assertSame('events/a', $replayed[0]->decoded['topic']);
        $this->assertSame(1, $replayed[0]->decoded['properties']['topicAlias']);
    }

    public function testManualAliasOnlyPublishReestablishesChangedMappingAfterHooks(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->connackProperties = ['topicAliasMaximum' => 2];

        $client = $this->createClient($peer);
        $client->connect($this->settings(new OutboundTopicAliasPolicy()));

        $client->publishWithOptions('events/a', 'first');

        $client->registerPublishEventHandler(static function (
            Mqtt5Client $client,
            string $topic,
            string $message
        ): void {
            if ($message === 'outer') {
                $client->publishWithOptions('events/b', 'inner', options: new PublishOptions(topicAlias: 1));
            }
        });

        $client->publishWithOptions('', 'outer', options: new PublishOptions(topicAlias: 1));

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);

        $this->assertCount(3, $publishes);
        $this->assertSame('events/b', $publishes[1]->decoded['topic']);
        $this->assertSame('events/a', $publishes[2]->decoded['topic']);
        $this->assertSame(1, $publishes[2]->decoded['properties']['topicAlias']);
        $this->assertSame('events/a', $peer->resolveClientTopicAlias(1));
    }

    public function testAllManualAliasesExhaustedFallsBackToFullTopic(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->connackProperties = ['topicAliasMaximum' => 2];

        $client = $this->createClient($peer);
        $client->connect($this->settings(new OutboundTopicAliasPolicy()));

        $client->publishWithOptions('events/manual-a', '1', options: new PublishOptions(topicAlias: 1));
        $client->publishWithOptions('events/manual-b', '2', options: new PublishOptions(topicAlias: 2));
        $client->publishWithOptions('events/auto-a', '3');
        $client->publishWithOptions('events/auto-b', '4');

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);

        $this->assertCount(4, $publishes);
        $this->assertSame('events/auto-a', $publishes[2]->decoded['topic']);
        $this->assertArrayNotHasKey('topicAlias', $publishes[2]->decoded['properties']);
        $this->assertSame('events/auto-b', $publishes[3]->decoded['topic']);
        $this->assertArrayNotHasKey('topicAlias', $publishes[3]->decoded['properties']);
        $this->assertSame('events/manual-a', $peer->resolveClientTopicAlias(1));
        $this->assertSame('events/manual-b', $peer->resolveClientTopicAlias(2));
    }

    public function testPublishHookReconnectRevalidatesBrokerCapabilities(): void
    {
        $peer = new ScriptedPeer();
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = true;
            $peer->connackProperties     = ['retainAvailable' => false];
        });

        $client = $this->createClient($peer);
        $client->connect($this->reconnectingSettings(new OutboundTopicAliasPolicy()));

        $client->registerPublishEventHandler(static function (
            Mqtt5Client $client,
            string $topic,
            string $message,
            ?int $messageId,
            int $qualityOfService,
            bool $retain
        ) use ($peer): void {
            if ($message === 'outer') {
                $peer->dropConnection();
                $client->publishWithOptions('events/trigger', 'inner');
            }
        });

        try {
            $client->publishWithOptions('events/retained', 'outer', retain: true);
            $this->fail('Expected retained publish capability to be revalidated after hook reconnect.');
        } catch (\PhpMqtt\Client\Exceptions\UnsupportedFeatureException $e) {
            $this->assertStringContainsString('retained', $e->getMessage());
        }

        $this->assertSame(2, $peer->connectionCount());
    }

    public function testAliasOnlyPacketLargerThanMaximumPacketSizeFallsBackToFullTopic(): void
    {
        $topic        = 'a';
        $largePayload = str_repeat('x', 64);
        $maximumSize  = strlen(Mqtt5Wire::publish(topic: $topic, payload: $largePayload));

        $peer                    = new ScriptedPeer();
        $peer->connackProperties = [
            'topicAliasMaximum' => 5,
            'maximumPacketSize' => $maximumSize,
        ];

        $client = $this->createClient($peer);
        $client->connect($this->settings(new OutboundTopicAliasPolicy()));

        $client->publishWithOptions($topic, 'small');
        $client->publishWithOptions($topic, $largePayload);

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);

        $this->assertCount(2, $publishes);
        $this->assertSame($topic, $publishes[0]->decoded['topic']);
        $this->assertSame(1, $publishes[0]->decoded['properties']['topicAlias']);
        $this->assertSame($topic, $publishes[1]->decoded['topic']);
        $this->assertArrayNotHasKey('topicAlias', $publishes[1]->decoded['properties']);
        $this->assertSame($largePayload, $publishes[1]->decoded['payload']);
    }

    public function testReplacingOneAliasPreservesReverseMappingForAnotherAliasOfTheSameTopic(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->connackProperties = ['topicAliasMaximum' => 2];

        $client = $this->createClient($peer);
        $client->connect($this->settings(new OutboundTopicAliasPolicy()));

        $client->publishWithOptions('events/a', 'one');
        $client->publishWithOptions('events/a', 'two', options: new PublishOptions(topicAlias: 2));
        $client->publishWithOptions('events/b', 'three', options: new PublishOptions(topicAlias: 2));
        $client->publishWithOptions('events/a', 'four');

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);

        $this->assertCount(4, $publishes);
        $this->assertSame('', $publishes[3]->decoded['topic']);
        $this->assertSame(1, $publishes[3]->decoded['properties']['topicAlias']);
        $this->assertSame('events/a', $peer->resolveClientTopicAlias(1));
    }

    public function testAliasAdditionThatWouldExceedMaximumPacketSizeFallsBackToFullTopicWithoutAlias(): void
    {
        $topic   = 'events/packet-size';
        $payload = 'payload';
        $plain   = Mqtt5Wire::publish(topic: $topic, payload: $payload);

        $peer                    = new ScriptedPeer();
        $peer->connackProperties = [
            'topicAliasMaximum' => 5,
            'maximumPacketSize' => strlen($plain),
        ];

        $client = $this->createClient($peer);
        $client->connect($this->settings(new OutboundTopicAliasPolicy()));

        $client->publishWithOptions($topic, $payload);
        $client->publishWithOptions($topic, $payload);

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);

        $this->assertCount(2, $publishes);
        $this->assertSame($topic, $publishes[0]->decoded['topic']);
        $this->assertArrayNotHasKey('topicAlias', $publishes[0]->decoded['properties']);
        $this->assertSame($topic, $publishes[1]->decoded['topic']);
        $this->assertArrayNotHasKey('topicAlias', $publishes[1]->decoded['properties']);
    }

    private function createClient(ScriptedPeer $peer): Mqtt5Client
    {
        return new Mqtt5Client(
            Endpoint::createTcp(host: 'localhost', port: 1883),
            clientId: 'topic-alias-compression-client',
            repository: new MemoryRepository(),
            transport: new FakePeerTransport($peer),
            clock: new FakeClock(1_700_000_000.0)
        );
    }

    private function settings(?OutboundTopicAliasPolicy $policy = null): ConnectionSettings
    {
        return (new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(
            cleanStart: true,
            outboundTopicAliasPolicy: $policy
        ));
    }

    private function reconnectingSettings(?OutboundTopicAliasPolicy $policy = null): ConnectionSettings
    {
        return (new ConnectionSettings())
            ->setReconnectAutomatically(true)
            ->setMaxReconnectAttempts(1)
            ->setKeepAliveInterval(1000)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(
                cleanStart: false,
                sessionExpiryInterval: 60,
                outboundTopicAliasPolicy: $policy
            ));
    }
}
