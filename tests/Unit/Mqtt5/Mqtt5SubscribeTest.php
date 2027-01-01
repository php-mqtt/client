<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\AcknowledgementHandle;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\Exceptions\UnsupportedFeatureException;
use PhpMqtt\Client\MessageContext;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\Repositories\MemoryRepository;
use PhpMqtt\Client\RetainHandling;
use PhpMqtt\Client\SubscribeOptions;
use PhpMqtt\Client\Subscription;
use PhpMqtt\Client\SubscriptionOptions;
use PhpMqtt\Client\TopicFilterResult;
use PhpMqtt\Client\UserProperty;
use PHPUnit\Framework\TestCase;
use Tests\Fakes\FakeClock;
use Tests\Harness\FakePeerTransport;
use Tests\Harness\Mqtt5Wire;
use Tests\Harness\ScriptedPeer;
use Tests\Helpers\RepositoryTestHelpers;

/**
 * Tests MQTT 5 subscription semantics, acknowledgements and inbound message delivery with a fake peer.
 *
 * @package Tests\Unit\Mqtt5
 */
class Mqtt5SubscribeTest extends TestCase
{
    use RepositoryTestHelpers;

    public function testSubscribeSendsAllOptionsPropertiesAndStoresGrantedSubscription(): void
    {
        $peer       = new ScriptedPeer();
        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $client->connect();

        $callback = static function (): void {
            // Intentionally empty callback.
        };
        $options  = SubscribeOptions::single(new SubscriptionOptions(
            'events/+/temperature',
            1,
            true,
            true,
            RetainHandling::SEND_IF_NEW,
            42,
            [new UserProperty('region', 'eu')],
            $callback
        ));

        $handle = $client->subscribeWithOptions($options);

        $this->assertInstanceOf(AcknowledgementHandle::class, $handle);
        $this->assertSame(1, $handle->packetIdentifier);
        $this->assertSame(MessageType::SUBSCRIBE_ACKNOWLEDGEMENT, $handle->messageType);
        $this->assertFalse($handle->isSettled());

        $subscribe = $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE)[0]->decoded;

        $this->assertSame(1, $subscribe['packetId']);
        $this->assertSame([42], $subscribe['properties']['subscriptionIdentifier']);
        $this->assertSame([['region', 'eu']], $subscribe['properties']['userProperty']);
        $this->assertCount(1, $subscribe['subscriptions']);
        $this->assertSame('events/+/temperature', $subscribe['subscriptions'][0]['filter']);
        $this->assertSame(1, $subscribe['subscriptions'][0]['qos']);
        $this->assertTrue($subscribe['subscriptions'][0]['noLocal']);
        $this->assertTrue($subscribe['subscriptions'][0]['retainAsPublished']);
        $this->assertSame(RetainHandling::SEND_IF_NEW->value, $subscribe['subscriptions'][0]['retainHandling']);
        $this->assertSame(
            Mqtt5Wire::subscriptionOptions(1, true, true, RetainHandling::SEND_IF_NEW->value),
            $subscribe['subscriptions'][0]['options']
        );

        $results = [];
        $handle?->onComplete(static function ($result) use (&$results): void {
            $results[] = $result;
        });

        $client->loopOnce(0.0);

        $this->assertTrue($handle?->isSettled());
        $this->assertCount(1, $results);
        $this->assertSame(ReasonCode::GRANTED_QOS_1, $results[0]->reasonCode);
        $this->assertTrue($results[0]->isSuccess());
        $this->assertSame(1, $results[0]->packetId);
        $this->assertCount(1, $results[0]->filterResults);
        $this->assertInstanceOf(TopicFilterResult::class, $results[0]->filterResults[0]);
        $this->assertSame('events/+/temperature', $results[0]->filterResults[0]->topicFilter);
        $this->assertSame(ReasonCode::GRANTED_QOS_1, $results[0]->filterResults[0]->reasonCode);
        $this->assertSame(1, $repository->countSubscriptions());
        $this->assertSame(0, $repository->countPendingOutgoing());

        $subscription = $this->subscriptionsMatching($repository, 'events/room1/temperature')[0];

        $this->assertSame('events/+/temperature', $subscription->topicFilter);
        $this->assertSame(1, $subscription->qualityOfService);
        $this->assertSame(42, $subscription->subscriptionIdentifier);
        $this->assertTrue($subscription->noLocal);
        $this->assertTrue($subscription->retainAsPublished);
        $this->assertSame(RetainHandling::SEND_IF_NEW, $subscription->retainHandling);
        $this->assertCount(1, $subscription->userProperties);
        $this->assertSame('eu', $subscription->userProperties[0]->value);
    }

    public function testRejectedSubAckDoesNotRemovePendingReplacement(): void
    {
        $this->assertPendingReplacementReceivesPublish(ReasonCode::NOT_AUTHORIZED);
    }

    public function testSuccessfulSubAckDoesNotOverwritePendingReplacement(): void
    {
        $this->assertPendingReplacementReceivesPublish(ReasonCode::GRANTED_QOS_1);
    }

    private function assertPendingReplacementReceivesPublish(ReasonCode $firstResult): void
    {
        $peer                   = new ScriptedPeer();
        $peer->autoAckSubscribe = false;
        $client                 = $this->createClient($peer);
        $client->connect();

        $deliveries = [];
        $handles    = [];
        foreach ([11, 22] as $id) {
            $handles[$id] = $client->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions(
                topicFilter: 'events/+',
                qualityOfService: 1,
                subscriptionIdentifier: $id,
                callback: static function (string $topic, string $payload) use (&$deliveries, $id): void {
                    $deliveries[] = [$id, $payload];
                },
            )));
        }

        $peer->sendSubAck(packetId: $handles[11]->packetIdentifier, reasonCodes: [$firstResult->value]);
        $client->loopOnce(0.0);

        $this->assertSame($firstResult, $handles[11]->getResult()?->reasonCode);
        $this->assertFalse($handles[22]->isSettled());

        // The broker can start publishing to the replacement before its SUBACK.
        $properties = ['subscriptionIdentifier' => [22]];
        $peer->sendPublish('events/temp', 'early', qos: 1, packetId: 41, properties: $properties);
        $client->loopOnce(0.0);

        $peer->sendSubAck(packetId: $handles[22]->packetIdentifier, reasonCodes: [ReasonCode::GRANTED_QOS_1->value]);
        $client->loopOnce(0.0);
        $peer->sendPublish('events/temp', 'late', qos: 1, packetId: 42, properties: $properties);
        $client->loopOnce(0.0);

        $this->assertSame(ReasonCode::GRANTED_QOS_1, $handles[22]->getResult()?->reasonCode);
        $acks = $peer->receivedPacketsOfType(Mqtt5Wire::PUBACK);
        $this->assertSame([41, 42], array_map(static fn ($packet) => $packet->decoded['packetId'], $acks));
        $this->assertSame([[22, 'early'], [22, 'late']], $deliveries);
    }

    public function testSubAckGrantsLowerQosThanRequested(): void
    {
        $peer                     = new ScriptedPeer();
        $peer->subscribeReasonCodes = [ReasonCode::GRANTED_QOS_1->value];
        $repository               = new MemoryRepository();
        $client                   = $this->createClient($peer, $repository);

        $client->connect();

        $handle = $client->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions('events/#', 2)));
        $client->loopOnce(0.0);

        $this->assertNotNull($handle);
        $this->assertTrue($handle->isSettled());
        $this->assertSame(ReasonCode::GRANTED_QOS_1, $handle->getResult()?->reasonCode);
        $this->assertSame(1, $this->subscriptionsMatching($repository, 'events/temp')[0]->qualityOfService);
    }

    public function testBulkSubscribeReportsPerFilterReasonCodesAndSkipsRejectedFilters(): void
    {
        $peer                       = new ScriptedPeer();
        $peer->subscribeReasonCodes = [
            ReasonCode::SUCCESS->value,
            ReasonCode::NOT_AUTHORIZED->value,
            ReasonCode::GRANTED_QOS_1->value,
        ];

        $peer->subackProperties = [
            'reasonString' => 'mixed result',
            'userProperty' => [['broker', 'mock']],
        ];

        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $client->connect();

        $options = new SubscribeOptions([
            new SubscriptionOptions('a/#', 0),
            new SubscriptionOptions('b/+', 1),
            new SubscriptionOptions('c/d', 1),
        ]);

        $handle = $client->subscribeWithOptions($options);
        $client->loopOnce(0.0);

        $this->assertNotNull($handle);
        $this->assertTrue($handle->isSettled());

        $result = $handle->getResult();

        $this->assertNotNull($result);
        $this->assertSame(ReasonCode::NOT_AUTHORIZED, $result->reasonCode);
        $this->assertTrue($result->isError());
        $this->assertSame('mixed result', $result->reasonString);
        $this->assertCount(1, $result->userProperties);
        $this->assertSame('mock', $result->userProperties[0]->value);
        $this->assertTrue($result->hasFilterErrors());
        $this->assertCount(3, $result->filterResults);
        $this->assertSame('a/#', $result->filterResults[0]->topicFilter);
        $this->assertSame(ReasonCode::SUCCESS, $result->filterResults[0]->reasonCode);
        $this->assertSame('b/+', $result->filterResults[1]->topicFilter);
        $this->assertSame(ReasonCode::NOT_AUTHORIZED, $result->filterResults[1]->reasonCode);
        $this->assertTrue($result->filterResults[1]->isError());
        $this->assertSame('c/d', $result->filterResults[2]->topicFilter);
        $this->assertSame(ReasonCode::GRANTED_QOS_1, $result->filterResults[2]->reasonCode);
        $this->assertSame(ReasonCode::NOT_AUTHORIZED, $result->getFilterResult('b/+')?->reasonCode);
        $this->assertNull($result->getFilterResult('missing'));
        $this->assertSame(2, $repository->countSubscriptions());
        $this->assertSame([], $this->subscriptionsMatching($repository, 'b/value'));
        $this->assertCount(1, $this->subscriptionsMatching($repository, 'c/d'));
        $this->assertSame(0, $repository->countPendingOutgoing());
    }

    public function testSubscriptionsWithDifferentIdentifiersAreSplitIntoPacketsAndAggregated(): void
    {
        $peer       = new ScriptedPeer();
        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $client->connect();

        $options = new SubscribeOptions([
            new SubscriptionOptions('a/#', 0, subscriptionIdentifier: 7, userProperties: [new UserProperty('k', 'v')]),
            new SubscriptionOptions('b/#', 1, subscriptionIdentifier: 7, userProperties: [new UserProperty('k', 'v')]),
            new SubscriptionOptions('c/#', 2, subscriptionIdentifier: 8, userProperties: [new UserProperty('k', 'v')]),
        ]);

        $handle = $client->subscribeWithOptions($options);

        $this->assertNotNull($handle);
        $this->assertSame(1, $handle->packetIdentifier);

        $packets = $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE);

        $this->assertCount(2, $packets);
        $this->assertSame(1, $packets[0]->decoded['packetId']);
        $this->assertSame([7], $packets[0]->decoded['properties']['subscriptionIdentifier']);
        $this->assertCount(2, $packets[0]->decoded['subscriptions']);
        $this->assertSame('a/#', $packets[0]->decoded['subscriptions'][0]['filter']);
        $this->assertSame('b/#', $packets[0]->decoded['subscriptions'][1]['filter']);
        $this->assertSame(2, $packets[1]->decoded['packetId']);
        $this->assertSame([8], $packets[1]->decoded['properties']['subscriptionIdentifier']);
        $this->assertCount(1, $packets[1]->decoded['subscriptions']);
        $this->assertSame('c/#', $packets[1]->decoded['subscriptions'][0]['filter']);

        $client->loopOnce(0.0);

        $this->assertTrue($handle->isSettled());
        $this->assertSame(3, $repository->countSubscriptions());
        $result = $handle->getResult();

        $this->assertNotNull($result);
        $this->assertCount(3, $result->filterResults);
        $this->assertSame('a/#', $result->filterResults[0]->topicFilter);
        $this->assertSame('b/#', $result->filterResults[1]->topicFilter);
        $this->assertSame('c/#', $result->filterResults[2]->topicFilter);
        $this->assertSame(0, $repository->countPendingOutgoing());
    }

    public function testSubAckWithMismatchedReasonCodeCountIsProtocolViolation(): void
    {
        $peer                       = new ScriptedPeer();
        $peer->subscribeReasonCodes = [ReasonCode::SUCCESS->value];
        $repository                 = new MemoryRepository();
        $client                     = $this->createClient($peer, $repository);

        $client->connect();

        $handle = $client->subscribeWithOptions(new SubscribeOptions([
            new SubscriptionOptions('a/#', 0),
            new SubscriptionOptions('b/#', 0),
        ]));

        try {
            $client->loopOnce(0.0);
            $this->fail('Expected a protocol violation exception.');
        } catch (ProtocolViolationException $exception) {
            $this->assertStringContainsString('SUBACK', $exception->getMessage());
            $this->assertNotNull($handle);
            $this->assertFalse($handle->isSettled());
            $this->assertSame(0, $repository->countSubscriptions());
            $this->assertSame(1, $repository->countPendingOutgoing());
        }
    }

    public function testUnsubscribeSendsFiltersAndAppliesPerFilterReasonCodes(): void
    {
        $peer                         = new ScriptedPeer();
        $peer->unsubscribeReasonCodes = [
            ReasonCode::SUCCESS->value,
            ReasonCode::UNSPECIFIED_ERROR->value,
            ReasonCode::NO_SUBSCRIPTION_EXISTED->value,
        ];

        $peer->unsubackProperties = ['reasonString' => 'unsubscribe mixed'];

        $repository = new MemoryRepository();
        $repository->upsertSubscription((new Subscription('a/#', 0))->toRecord());
        $repository->upsertSubscription((new Subscription('b/#', 0))->toRecord());
        $repository->upsertSubscription((new Subscription('c/#', 0))->toRecord());

        $client = $this->createClient($peer, $repository);
        $client->connect();

        $callbackResults = [];
        $handle          = $client->unsubscribeWithOptions(
            new \PhpMqtt\Client\UnsubscribeOptions(['a/#', 'b/#', 'c/#']),
            static function ($result) use (&$callbackResults): void {
                $callbackResults[] = $result;
            }
        );

        $this->assertNotNull($handle);
        $this->assertSame(MessageType::UNSUBSCRIBE_ACKNOWLEDGEMENT, $handle->messageType);

        $unsubscribe = $peer->receivedPacketsOfType(Mqtt5Wire::UNSUBSCRIBE)[0]->decoded;

        $this->assertSame(['a/#', 'b/#', 'c/#'], $unsubscribe['filters']);

        $client->loopOnce(0.0);

        $this->assertTrue($handle->isSettled());
        $this->assertCount(1, $callbackResults);
        $result = $handle->getResult();

        $this->assertNotNull($result);
        $this->assertSame(ReasonCode::UNSPECIFIED_ERROR, $result->reasonCode);
        $this->assertTrue($result->isError());
        $this->assertSame('unsubscribe mixed', $result->reasonString);
        $this->assertSame(ReasonCode::SUCCESS, $result->filterResults[0]->reasonCode);
        $this->assertSame(ReasonCode::UNSPECIFIED_ERROR, $result->filterResults[1]->reasonCode);
        $this->assertSame(ReasonCode::NO_SUBSCRIPTION_EXISTED, $result->filterResults[2]->reasonCode);
        $this->assertTrue($result->filterResults[2]->isSuccess());
        $this->assertSame(1, $repository->countSubscriptions());
        $this->assertCount(1, $this->subscriptionsMatching($repository, 'b/topic'));
        $this->assertSame([], $this->subscriptionsMatching($repository, 'a/topic'));
        $this->assertSame([], $this->subscriptionsMatching($repository, 'c/topic'));
        $this->assertSame(0, $repository->countPendingOutgoing());
    }

    public function testUnsubAckWithMismatchedReasonCodeCountIsProtocolViolation(): void
    {
        $peer                         = new ScriptedPeer();
        $peer->unsubscribeReasonCodes = [ReasonCode::SUCCESS->value];
        $repository                   = new MemoryRepository();
        $repository->upsertSubscription((new Subscription('a/#', 0))->toRecord());
        $repository->upsertSubscription((new Subscription('b/#', 0))->toRecord());

        $client = $this->createClient($peer, $repository);
        $client->connect();

        $handle = $client->unsubscribeWithOptions(new \PhpMqtt\Client\UnsubscribeOptions(['a/#', 'b/#']));

        try {
            $client->loopOnce(0.0);
            $this->fail('Expected a protocol violation exception.');
        } catch (ProtocolViolationException $exception) {
            $this->assertStringContainsString('UNSUBACK', $exception->getMessage());
            $this->assertNotNull($handle);
            $this->assertFalse($handle->isSettled());
            $this->assertSame(2, $repository->countSubscriptions());
            $this->assertSame(1, $repository->countPendingOutgoing());
        }
    }

    public function testUnknownSubAckAndUnsubAckPacketsAreIgnored(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer);

        $client->connect();

        $peer->sendSubAck(99, [ReasonCode::SUCCESS->value]);
        $peer->sendUnsubAck(100, [ReasonCode::SUCCESS->value]);

        $client->loopOnce(0.0);

        $this->assertTrue($client->isConnected());
    }

    public function testSubscriptionsMayRequestQosAboveBrokerMaximumQos(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->connackProperties = ['maximumQos' => 0];
        $client                  = $this->createClient($peer);

        $client->connect();
        $client->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions('events/#', 2)));

        $this->assertSame([Mqtt5Wire::CONNECT, Mqtt5Wire::SUBSCRIBE], $peer->receivedTypes());
    }

    public function testWildcardSubscriptionCapabilityIsEnforced(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->connackProperties = ['wildcardSubscriptionAvailable' => 0];
        $client                  = $this->createClient($peer);

        $client->connect();

        try {
            $client->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions('events/+', 0)));
            $this->fail('Expected an unsupported feature exception.');
        } catch (UnsupportedFeatureException $exception) {
            $this->assertStringContainsString('wildcard', $exception->getMessage());
        }

        $client->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions('events/temp', 0)));
        $this->assertSame([Mqtt5Wire::CONNECT, Mqtt5Wire::SUBSCRIBE], $peer->receivedTypes());
    }

    public function testSharedSubscriptionCapabilityIsEnforced(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->connackProperties = ['sharedSubscriptionAvailable' => 0];
        $client                  = $this->createClient($peer);

        $client->connect();

        try {
            $client->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions('$share/group/events/#', 0)));
            $this->fail('Expected an unsupported feature exception.');
        } catch (UnsupportedFeatureException $exception) {
            $this->assertStringContainsString('shared subscription', $exception->getMessage());
        }

        $this->assertSame([Mqtt5Wire::CONNECT], $peer->receivedTypes());
    }

    public function testSubscriptionIdentifierCapabilityIsEnforced(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->connackProperties = ['subscriptionIdentifierAvailable' => 0];
        $client                  = $this->createClient($peer);

        $client->connect();

        try {
            $client->subscribeWithOptions(SubscribeOptions::single(
                new SubscriptionOptions('events/#', 0, subscriptionIdentifier: 5)
            ));
            $this->fail('Expected an unsupported feature exception.');
        } catch (UnsupportedFeatureException $exception) {
            $this->assertStringContainsString('subscription identifiers', $exception->getMessage());
        }

        $this->assertSame([Mqtt5Wire::CONNECT], $peer->receivedTypes());
    }

    public function testRetainAvailableStillAllowsSubscriptionOptionsButRejectsRetainedPublish(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->connackProperties = ['retainAvailable' => 0];
        $repository              = new MemoryRepository();
        $client                  = $this->createClient($peer, $repository);

        $client->connect();

        $client->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions('events/#', 0)));
        $client->loopOnce(0.0);

        try {
            $client->publishWithOptions('events/topic', 'retained', 0, true);
            $this->fail('Expected an unsupported feature exception.');
        } catch (UnsupportedFeatureException $exception) {
            $this->assertStringContainsString('retained', $exception->getMessage());
        }

        $this->assertSame([Mqtt5Wire::CONNECT, Mqtt5Wire::SUBSCRIBE], $peer->receivedTypes());
        $this->assertSame(1, $repository->countSubscriptions());
    }

    public function testMaximumQosCapabilityIsEnforcedForPublishes(): void
    {
        $peer                    = new ScriptedPeer();
        $peer->connackProperties = ['maximumQos' => 0];
        $client                  = $this->createClient($peer);

        $client->connect();

        $this->expectException(UnsupportedFeatureException::class);

        $client->publishWithOptions('events/topic', 'payload', 1);
    }

    public function testInboundPublishFansOutOncePerMatchingSubscriptionWithTypedContext(): void
    {
        $peer       = new ScriptedPeer();
        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $client->connect();

        $deliveries = [];

        $this->seedSubscription($client, $repository, new Subscription(
            'events/+',
            1,
            static function (
                string $topic,
                string $message,
                bool $retained,
                array $wildcards,
                MessageContext $context
            ) use (&$deliveries): void {
                $deliveries[] = [
                    'filter'      => $context->getTopicFilter(),
                    'topic'       => $topic,
                    'message'     => $message,
                    'retained'    => $retained,
                    'wildcards'   => $wildcards,
                    'identifiers' => $context->getSubscriptionIdentifiers(),
                    'context'     => $context,
                ];
            },
            7,
            [],
            false,
            false,
            RetainHandling::SEND_ALWAYS
        ));

        $legacyDeliveries = [];

        $this->seedSubscription($client, $repository, new Subscription(
            'events/#',
            1,
            static function (
                string $topic,
                string $message,
                bool $retained,
                array $wildcards
            ) use (&$legacyDeliveries): void {
                $legacyDeliveries[] = [$topic, $message, $retained, $wildcards];
            },
            8,
            [],
            false,
            false,
            RetainHandling::SEND_ALWAYS
        ));

        $hookDeliveries = [];

        $client->registerMessageReceivedEventHandler(static function (
            Mqtt5Client $mqtt,
            string $topic,
            string $message,
            int $qualityOfService,
            bool $retained,
            MessageContext $context
        ) use (&$hookDeliveries): void {
            $hookDeliveries[] = [$topic, $message, $qualityOfService, $retained, $context];
        });

        $peer->sendPublish('events/temp', '21.5', qos: 1, packetId: 5, properties: [
            'contentType'          => 'text/plain',
            'subscriptionIdentifier' => [7, 8],
            'userProperty'         => [['trace', 'abc']],
        ]);

        $client->loopOnce(0.0);

        $this->assertCount(1, $deliveries);
        $this->assertSame('events/+', $deliveries[0]['filter']);
        $this->assertSame('events/temp', $deliveries[0]['topic']);
        $this->assertSame('21.5', $deliveries[0]['message']);
        $this->assertFalse($deliveries[0]['retained']);
        $this->assertSame(['temp'], $deliveries[0]['wildcards']);
        $this->assertSame([7], $deliveries[0]['identifiers']);

        $context = $deliveries[0]['context'];

        $this->assertSame('events/+', $context->getTopicFilter());
        $this->assertSame([7], $context->getSubscriptionIdentifiers());
        $this->assertSame(7, $context->getSubscriptionIdentifier());
        $this->assertSame(['temp'], $context->getMatchedWildcards());
        $this->assertFalse($context->isRetained());
        $this->assertFalse($context->isRawRetained());
        $this->assertFalse($context->isDeliveredRetained());
        $this->assertFalse($context->isRetainAsPublished());
        $this->assertSame(RetainHandling::SEND_ALWAYS, $context->getRetainHandling());
        $this->assertSame('text/plain', $context->getProperties()->contentType);
        $this->assertSame([7, 8], $context->getProperties()->subscriptionIdentifiers);
        $this->assertCount(1, $context->getProperties()->userProperties);
        $this->assertSame('trace', $context->getProperties()->userProperties[0]->name);

        $this->assertSame([['events/temp', '21.5', false, ['temp']]], $legacyDeliveries);
        $this->assertCount(1, $hookDeliveries);
        $this->assertSame('events/temp', $hookDeliveries[0][0]);
        $this->assertSame('21.5', $hookDeliveries[0][1]);
        $this->assertSame(1, $hookDeliveries[0][2]);
        $this->assertFalse($hookDeliveries[0][3]);
        $this->assertInstanceOf(MessageContext::class, $hookDeliveries[0][4]);
        $this->assertSame([7, 8], $hookDeliveries[0][4]->getSubscriptionIdentifiers());
        $this->assertNull($hookDeliveries[0][4]->getTopicFilter());
        $this->assertSame([], $hookDeliveries[0][4]->getMatchedWildcards());
        $this->assertSame('text/plain', $hookDeliveries[0][4]->getProperties()->contentType);

        $pubacks = $peer->receivedPacketsOfType(Mqtt5Wire::PUBACK);

        $this->assertCount(1, $pubacks);
        $this->assertSame(5, $pubacks[0]->decoded['packetId']);
        $this->assertSame(ReasonCode::SUCCESS->value, $pubacks[0]->decoded['reasonCode']);
    }

    public function testSubscriptionIdentifiersAreNotMisattributedAcrossOverlappingSubscriptions(): void
    {
        $peer       = new ScriptedPeer();
        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $client->connect();

        $identifiersByFilter = [];

        $this->seedSubscription($client, $repository, new Subscription(
            'events/+',
            0,
            static function (string $topic, string $message, bool $retained, array $wildcards, MessageContext $context) use (&$identifiersByFilter): void {
                $identifiersByFilter[$context->getTopicFilter()] = $context->getSubscriptionIdentifiers();
            }
        ));

        $this->seedSubscription($client, $repository, new Subscription(
            'events/#',
            0,
            static function (string $topic, string $message, bool $retained, array $wildcards, MessageContext $context) use (&$identifiersByFilter): void {
                $identifiersByFilter[$context->getTopicFilter()] = $context->getSubscriptionIdentifiers();
            },
            9
        ));

        $peer->sendPublish('events/temp', 'payload', properties: ['subscriptionIdentifier' => [9]]);
        $client->loopOnce(0.0);

        $this->assertSame([
            'events/+' => [],
            'events/#' => [9],
        ], $identifiersByFilter);

        $identifiersByFilter = [];

        $peer->sendPublish('events/temp', 'payload');
        $client->loopOnce(0.0);

        $this->assertSame([
            'events/+' => [],
            'events/#' => [9],
        ], $identifiersByFilter);
    }

    public function testRetainSemanticsExposeRawAndDeliveredFlagsPerSubscription(): void
    {
        $peer       = new ScriptedPeer();
        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $client->connect();

        $contexts = [];

        $this->seedSubscription($client, $repository, new Subscription(
            'retained/+',
            0,
            static function (string $topic, string $message, bool $retained, array $wildcards, MessageContext $context) use (&$contexts): void {
                $contexts[$context->getTopicFilter()] = [$retained, $context];
            },
            null,
            [],
            false,
            false,
            RetainHandling::SEND_ALWAYS
        ));

        $this->seedSubscription($client, $repository, new Subscription(
            'retained/#',
            0,
            static function (string $topic, string $message, bool $retained, array $wildcards, MessageContext $context) use (&$contexts): void {
                $contexts[$context->getTopicFilter()] = [$retained, $context];
            },
            null,
            [],
            false,
            true,
            RetainHandling::SEND_ALWAYS
        ));

        $peer->sendPublish('retained/topic', 'payload', retain: true);
        $client->loopOnce(0.0);

        $this->assertCount(2, $contexts);

        [$legacyRetained, $plainContext] = $contexts['retained/+'];

        $this->assertTrue($legacyRetained);
        $this->assertTrue($plainContext->isRetained());
        $this->assertTrue($plainContext->isRawRetained());
        $this->assertTrue($plainContext->isDeliveredRetained());
        $this->assertFalse($plainContext->isRetainAsPublished());

        [$rapLegacyRetained, $rapContext] = $contexts['retained/#'];

        $this->assertTrue($rapLegacyRetained);
        $this->assertTrue($rapContext->isRetained());
        $this->assertTrue($rapContext->isRawRetained());
        $this->assertFalse($rapContext->isDeliveredRetained());
        $this->assertTrue($rapContext->isRetainAsPublished());
    }

    public function testSubscriberCallbackExceptionsDoNotPreventFanOutOrAcknowledgement(): void
    {
        $peer       = new ScriptedPeer();
        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $client->connect();

        $delivered = [];

        $this->seedSubscription($client, $repository, new Subscription('events/+', 1, static function (): void {
            throw new \RuntimeException('subscriber failure'); // NOSONAR
        }));

        $this->seedSubscription($client, $repository, new Subscription(
            'events/#',
            1,
            static function (string $topic, string $message) use (&$delivered): void {
                $delivered[] = [$topic, $message];
            }
        ));

        $peer->sendPublish('events/temp', '21.5', qos: 1, packetId: 3);
        $client->loopOnce(0.0);

        $this->assertSame([['events/temp', '21.5']], $delivered);
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBACK));
    }

    public function testPendingSubscribeIsReplayedOnReconnectAndSettledBySubAck(): void
    {
        $peer                      = new ScriptedPeer();
        $peer->autoAckSubscribe    = false;
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = true;
        });

        $repository = new MemoryRepository();
        $client     = $this->createClient($peer, $repository);

        $settings = (new ConnectionSettings())
            ->setReconnectAutomatically(true)
            ->setMaxReconnectAttempts(1)
            ->setKeepAliveInterval(1000)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: false, sessionExpiryInterval: 60));

        $client->connect($settings);

        $handle = $client->subscribeWithOptions(SubscribeOptions::single(
            new SubscriptionOptions('events/#', 1, subscriptionIdentifier: 12, userProperties: [new UserProperty('k', 'v')])
        ));

        $this->assertNotNull($handle);
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE));

        $peer->dropConnection();

        // A QoS 0 publish triggers the reconnect; the pending SUBSCRIBE is rebuilt from logical state.
        $this->assertNull($client->publishWithOptions('events/trigger', 'go', 0));

        $this->assertSame(2, $peer->connectionCount());

        $subscribes = $peer->receivedPacketsOfType(Mqtt5Wire::SUBSCRIBE);

        $this->assertCount(2, $subscribes);
        $this->assertSame(2, $subscribes[1]->connectionIndex);
        $this->assertSame($handle->packetIdentifier, $subscribes[1]->decoded['packetId']);
        $this->assertSame('events/#', $subscribes[1]->decoded['subscriptions'][0]['filter']);
        $this->assertSame([12], $subscribes[1]->decoded['properties']['subscriptionIdentifier']);
        $this->assertSame([['k', 'v']], $subscribes[1]->decoded['properties']['userProperty']);

        $peer->sendSubAck($handle->packetIdentifier, [ReasonCode::GRANTED_QOS_1->value]);
        $client->loopOnce(0.0);

        $this->assertTrue($handle->isSettled());
        $this->assertSame(ReasonCode::GRANTED_QOS_1, $handle->getResult()?->reasonCode);
        $this->assertSame(1, $repository->countSubscriptions());
        $this->assertSame(0, $repository->countPendingOutgoing());
    }

    public function testPendingUnsubscribeIsReplayedOnReconnectAndSettledByUnsubAck(): void
    {
        $peer                        = new ScriptedPeer();
        $peer->autoAckUnsubscribe    = false;
        $peer->onConnection(2, static function (ScriptedPeer $peer): void {
            $peer->connackSessionPresent = true;
        });

        $repository = new MemoryRepository();
        $repository->upsertSubscription((new Subscription('events/#', 0))->toRecord());
        $client = $this->createClient($peer, $repository);

        $settings = (new ConnectionSettings())
            ->setReconnectAutomatically(true)
            ->setMaxReconnectAttempts(1)
            ->setKeepAliveInterval(1000)
            ->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: false, sessionExpiryInterval: 60));

        $client->connect($settings);

        $handle = $client->unsubscribeWithOptions(new \PhpMqtt\Client\UnsubscribeOptions(['events/#']));

        $this->assertNotNull($handle);

        $peer->dropConnection();

        // A QoS 0 publish triggers the reconnect; the pending UNSUBSCRIBE is rebuilt from logical state.
        $this->assertNull($client->publishWithOptions('events/trigger', 'go', 0));

        $this->assertSame(2, $peer->connectionCount());

        $unsubscribes = $peer->receivedPacketsOfType(Mqtt5Wire::UNSUBSCRIBE);

        $this->assertCount(2, $unsubscribes);
        $this->assertSame(2, $unsubscribes[1]->connectionIndex);
        $this->assertSame($handle->packetIdentifier, $unsubscribes[1]->decoded['packetId']);
        $this->assertSame(['events/#'], $unsubscribes[1]->decoded['filters']);

        $peer->sendUnsubAck($handle->packetIdentifier, [ReasonCode::SUCCESS->value]);
        $client->loopOnce(0.0);

        $this->assertTrue($handle->isSettled());
        $this->assertSame(ReasonCode::SUCCESS, $handle->getResult()?->reasonCode);
        $this->assertSame(0, $repository->countSubscriptions());
        $this->assertSame(0, $repository->countPendingOutgoing());
    }

    public function testCoalescedPublishBurstInSingleReadIsDeliveredInOrder(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer);

        $deliveries = [];

        $client->registerMessageReceivedEventHandler(static function (
            Mqtt5Client $mqtt,
            string $topic,
            string $message,
            int $qualityOfService
        ) use (&$deliveries): void {
            $deliveries[] = [$topic, $message, $qualityOfService];
        });

        $client->connect();

        $burst = '';

        for ($i = 1; $i <= 100; $i++) {
            $burst .= Mqtt5Wire::publish('events/burst', (string) $i, qos: 1, packetId: $i);
        }

        $peer->sendRaw($burst);
        $client->loopOnce(0.0);

        $this->assertCount(100, $deliveries);
        $this->assertSame('events/burst', $deliveries[0][0]);
        $this->assertSame('1', $deliveries[0][1]);
        $this->assertSame('100', $deliveries[99][1]);
        $this->assertCount(100, $peer->receivedPacketsOfType(Mqtt5Wire::PUBACK));

        // A second burst after the buffer was fully consumed must keep working.
        $peer->sendRaw(Mqtt5Wire::publish('events/burst', 'after-compaction', qos: 1, packetId: 101));
        $client->loopOnce(0.0);

        $this->assertCount(101, $deliveries);
        $this->assertSame('after-compaction', $deliveries[100][1]);
    }

    public function testCoalescedBurstWithTrailingPartialPacketDeliversOnlyCompletePackets(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer);

        $deliveries = [];

        $client->registerMessageReceivedEventHandler(static function (
            Mqtt5Client $mqtt,
            string $topic,
            string $message
        ) use (&$deliveries): void {
            $deliveries[] = [$topic, $message];
        });

        $client->connect();

        $first    = Mqtt5Wire::publish('events/partial', 'first', qos: 1, packetId: 1);
        $second   = Mqtt5Wire::publish('events/partial', 'second', qos: 1, packetId: 2);
        $splitAt  = intdiv(strlen($second), 2);

        $peer->sendRaw($first . substr($second, 0, $splitAt));
        $client->loopOnce(0.0);

        $this->assertSame([['events/partial', 'first']], $deliveries);
        $this->assertCount(1, $peer->receivedPacketsOfType(Mqtt5Wire::PUBACK));

        $peer->sendRaw(substr($second, $splitAt));
        $client->loopOnce(0.0);

        $this->assertSame(
            [['events/partial', 'first'], ['events/partial', 'second']],
            $deliveries
        );
        $this->assertCount(2, $peer->receivedPacketsOfType(Mqtt5Wire::PUBACK));
    }

    public function testOutboundPublishDoesNotContainSubscriptionIdentifier(): void
    {
        $peer   = new ScriptedPeer();
        $client = $this->createClient($peer);

        $client->connect();

        $handle = $client->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions(
            topicFilter: 'events/#',
            qualityOfService: 1,
            subscriptionIdentifier: 42
        )));

        $this->assertNotNull($handle);
        $client->loopOnce(0.0);
        $this->assertTrue($handle->isSettled());

        $client->publishWithOptions('events/outbound', 'payload', 0);

        $publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);

        $this->assertCount(1, $publishes);
        $this->assertSame('events/outbound', $publishes[0]->decoded['topic']);
        $this->assertSame([], $publishes[0]->decoded['properties']);
        $this->assertArrayNotHasKey('subscriptionIdentifier', $publishes[0]->decoded['properties']);
    }

    private function createClient(
        ScriptedPeer $peer,
        ?MemoryRepository $repository = null,
        ?FakeClock $clock = null,
    ): Mqtt5Client {
        return new Mqtt5Client(
            Endpoint::createTcp('localhost', 1883),
            'subscribe-client',
            repository: $repository ?? new MemoryRepository(),
            transport: new FakePeerTransport($peer),
            clock: $clock ?? new FakeClock(1_700_000_000.0)
        );
    }
}
