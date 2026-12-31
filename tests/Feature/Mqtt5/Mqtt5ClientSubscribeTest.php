<?php

declare(strict_types=1);

namespace Tests\Feature\Mqtt5;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\AcknowledgementHandle;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\MessageContext;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\RetainHandling;
use PhpMqtt\Client\SubscribeOptions;
use PhpMqtt\Client\SubscriptionOptions;
use PhpMqtt\Client\UserProperty;
use Tests\TestCase;

/**
 * MQTT 5 client subscription integration tests against a real Mosquitto 2.x broker.
 *
 * @package Tests\Feature\Mqtt5
 */
class Mqtt5ClientSubscribeTest extends TestCase
{
    /** @var Mqtt5Client[] */
    private array $clients = [];

    protected function tearDown(): void
    {
        foreach ($this->clients as $client) {
            try {
                if ($client->isConnected()) {
                    $client->disconnect();
                }
            } catch (\Throwable) {
                // Ignore cleanup failures during teardown.
            }
        }

        $this->clients = [];

        parent::tearDown();
    }

    public function testClientSubscribesWithOptionsAndReceivesTypedContext(): void
    {
        $prefix      = $this->uniqueTopic('events');
        $filter      = $prefix . '/+/temperature';
        $subscriber  = $this->createClient('mqtt5-sub-typed');
        $publisher   = $this->createClient('mqtt5-pub-typed');
        $deliveries  = [];

        $subscriber->connect($this->cleanStartSettings());
        $publisher->connect($this->cleanStartSettings());

        $callback = static function (
            string $topic,
            string $message,
            bool $retained,
            array $matchedWildcards,
            MessageContext $context
        ) use (&$deliveries): void {
            $deliveries[] = [$topic, $message, $retained, $matchedWildcards, $context];
        };

        $handle = $subscriber->subscribeWithOptions(
            SubscribeOptions::single(new SubscriptionOptions(
                $filter,
                1,
                false,
                false,
                RetainHandling::DO_NOT_SEND,
                21,
                [new UserProperty('client', 'integration')],
                $callback
            ))
        );

        $this->assertNotNull($handle);
        $this->waitForAcknowledgement($subscriber, $handle);

        $this->assertTrue($handle->isSettled());
        $this->assertSame(ReasonCode::GRANTED_QOS_1, $handle->getResult()?->reasonCode);
        $this->assertSame('GRANTED_QOS_1', $handle->getResult()?->reasonCode->name);
        $this->assertSame($filter, $handle->getResult()?->filterResults[0]->topicFilter);
        $this->assertSame(ReasonCode::GRANTED_QOS_1, $handle->getResult()?->filterResults[0]->reasonCode);

        $publishHandle = $publisher->publishWithOptions(
            $prefix . '/room1/temperature',
            '21.5',
            1,
            false,
            new PublishOptions(
                contentType: 'text/plain',
                userProperties: [new UserProperty('trace', 'abc')]
            )
        );

        $this->assertNotNull($publishHandle);
        $this->waitForAcknowledgement($publisher, $publishHandle);

        $this->waitForDeliveries($subscriber, $deliveries, 1);

        $this->assertCount(1, $deliveries);

        [$topic, $message, $retained, $wildcards, $context] = $deliveries[0];

        $this->assertSame($prefix . '/room1/temperature', $topic);
        $this->assertSame('21.5', $message);
        $this->assertFalse($retained);
        $this->assertSame(['room1'], $wildcards);
        $this->assertInstanceOf(MessageContext::class, $context);
        $this->assertSame($filter, $context->getTopicFilter());
        $this->assertSame([21], $context->getSubscriptionIdentifiers());
        $this->assertSame(21, $context->getSubscriptionIdentifier());
        $this->assertSame(['room1'], $context->getMatchedWildcards());
        $this->assertFalse($context->isRetained());
        $this->assertFalse($context->isRawRetained());
        $this->assertFalse($context->isDeliveredRetained());
        $this->assertFalse($context->isRetainAsPublished());
        $this->assertSame(RetainHandling::DO_NOT_SEND, $context->getRetainHandling());
        $this->assertSame(1, $context->getQualityOfService());
        $this->assertSame('text/plain', $context->getProperties()->contentType);
        $this->assertSame([21], $context->getProperties()->subscriptionIdentifiers);
        $this->assertCount(1, $context->getProperties()->userProperties);
        $this->assertSame('trace', $context->getProperties()->userProperties[0]->name);
        $this->assertSame('abc', $context->getProperties()->userProperties[0]->value);
    }

    public function testRetainHandlingAndRetainAsPublishedOptionsAreHonoredByBroker(): void
    {
        $topic         = $this->uniqueTopic('retained');
        $publisher     = $this->createClient('mqtt5-retain-pub');
        $doNotSend     = $this->createClient('mqtt5-retain-none');
        $sendAlways    = $this->createClient('mqtt5-retain-always');
        $noRetained    = $this->createClient('mqtt5-retain-rap-none');
        $rap           = $this->createClient('mqtt5-retain-rap');
        $doNotSendMsgs = [];
        $sendAlwaysMsgs = [];
        $noRetainedMsgs = [];
        $rapMsgs        = [];

        foreach ([$publisher, $doNotSend, $sendAlways, $noRetained, $rap] as $client) {
            $client->connect($this->cleanStartSettings());
        }

        $publishHandle = $publisher->publishWithOptions($topic, 'stored', 1, true);
        $this->assertNotNull($publishHandle);
        $this->waitForAcknowledgement($publisher, $publishHandle);

        $doNotSendHandle = $doNotSend->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions(
            $topic,
            0,
            retainHandling: RetainHandling::DO_NOT_SEND,
            callback: static function (string $topic, string $message, bool $retained, array $wildcards, MessageContext $context) use (&$doNotSendMsgs): void {
                $doNotSendMsgs[] = [$retained, $context];
            }
        )));
        $this->assertNotNull($doNotSendHandle);
        $this->waitForAcknowledgement($doNotSend, $doNotSendHandle);

        $doNotSend->registerMessageReceivedEventHandler(static function () use (&$doNotSendMsgs): void {
            $doNotSendMsgs[] = [true, null];
        });

        $sendAlwaysHandle = $sendAlways->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions(
            $topic,
            0,
            callback: static function (string $topic, string $message, bool $retained, array $wildcards, MessageContext $context) use (&$sendAlwaysMsgs): void {
                $sendAlwaysMsgs[] = [$retained, $context];
            }
        )));
        $this->assertNotNull($sendAlwaysHandle);
        $this->waitForAcknowledgement($sendAlways, $sendAlwaysHandle);
        $this->waitForDeliveries($sendAlways, $sendAlwaysMsgs, 1);

        $this->assertCount(1, $sendAlwaysMsgs);
        [$retained, $retainedContext] = $sendAlwaysMsgs[0];
        $this->assertTrue($retained);
        $this->assertTrue($retainedContext->isRetained());
        $this->assertTrue($retainedContext->isRawRetained());
        $this->assertTrue($retainedContext->isDeliveredRetained());
        $this->assertFalse($retainedContext->isRetainAsPublished());

        $this->loopFor($doNotSend, 0.3);
        $this->assertSame([], $doNotSendMsgs);

        $noRetainedHandle = $noRetained->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions(
            $topic,
            0,
            retainHandling: RetainHandling::DO_NOT_SEND,
            callback: static function (string $topic, string $message, bool $retained, array $wildcards, MessageContext $context) use (&$noRetainedMsgs): void {
                $noRetainedMsgs[] = [$retained, $context];
            }
        )));
        $this->assertNotNull($noRetainedHandle);
        $this->waitForAcknowledgement($noRetained, $noRetainedHandle);

        $rapHandle = $rap->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions(
            $topic,
            0,
            retainAsPublished: true,
            retainHandling: RetainHandling::DO_NOT_SEND,
            callback: static function (string $topic, string $message, bool $retained, array $wildcards, MessageContext $context) use (&$rapMsgs): void {
                $rapMsgs[] = [$retained, $context];
            }
        )));
        $this->assertNotNull($rapHandle);
        $this->waitForAcknowledgement($rap, $rapHandle);

        // A live retained publish is delivered with RETAIN preserved for RAP and cleared otherwise.
        $liveHandle = $publisher->publishWithOptions($topic, 'live', 1, true);
        $this->assertNotNull($liveHandle);
        $this->waitForAcknowledgement($publisher, $liveHandle);

        $this->waitForDeliveries($rap, $rapMsgs, 1);
        $this->waitForDeliveries($noRetained, $noRetainedMsgs, 1);

        [$rapRetained, $rapContext] = $rapMsgs[0];
        $this->assertTrue($rapRetained);
        $this->assertTrue($rapContext->isRawRetained());
        $this->assertTrue($rapContext->isRetainAsPublished());
        $this->assertFalse($rapContext->isDeliveredRetained());

        [$noRetainedRetained, $noRetainedContext] = $noRetainedMsgs[0];
        $this->assertFalse($noRetainedRetained);
        $this->assertFalse($noRetainedContext->isRawRetained());
        $this->assertFalse($noRetainedContext->isDeliveredRetained());

        // Clear the retained message on the unique topic.
        $clearHandle = $publisher->publishWithOptions($topic, '', 1, true);
        $this->assertNotNull($clearHandle);
        $this->waitForAcknowledgement($publisher, $clearHandle);
    }

    public function testNoLocalSuppressesOwnPublishesButReceivesOtherClientPublishes(): void
    {
        $topic      = $this->uniqueTopic('nolocal');
        $subscriber = $this->createClient('mqtt5-nolocal-sub');
        $publisher  = $this->createClient('mqtt5-nolocal-pub');
        $deliveries = [];

        $subscriber->connect($this->cleanStartSettings());
        $publisher->connect($this->cleanStartSettings());

        $handle = $subscriber->subscribeWithOptions(SubscribeOptions::single(new SubscriptionOptions(
            $topic,
            0,
            true,
            false,
            RetainHandling::DO_NOT_SEND,
            null,
            [],
            static function (string $topic, string $message, bool $retained, array $wildcards, MessageContext $context) use (&$deliveries): void {
                $deliveries[] = [$message, $context];
            }
        )));

        $this->assertNotNull($handle);
        $this->waitForAcknowledgement($subscriber, $handle);

        $subscriber->publish($topic, 'from-self', 0);
        $this->loopFor($subscriber, 0.3);
        $this->assertSame([], $deliveries);

        $publisher->publish($topic, 'from-other', 0);
        $this->waitForDeliveries($subscriber, $deliveries, 1);
        $this->assertCount(1, $deliveries);
        $this->assertSame('from-other', $deliveries[0][0]);
    }

    public function testUnsubscribeStopsDeliveryAndReportsAlreadyRemovedFilters(): void
    {
        $prefix     = $this->uniqueTopic('unsub');
        $filterA    = $prefix . '/a';
        $filterB    = $prefix . '/b';
        $subscriber = $this->createClient('mqtt5-unsub');
        $publisher  = $this->createClient('mqtt5-unsub-pub');
        $deliveries = [];

        $subscriber->connect($this->cleanStartSettings());
        $publisher->connect($this->cleanStartSettings());

        $subscribeHandle = $subscriber->subscribeWithOptions(new SubscribeOptions([
            new SubscriptionOptions($filterA, 0, callback: static function (string $topic, string $message) use (&$deliveries): void {
                $deliveries[] = [$topic, $message];
            }),
            new SubscriptionOptions($filterB, 0, callback: static function (string $topic, string $message) use (&$deliveries): void {
                $deliveries[] = [$topic, $message];
            }),
        ]));

        $this->assertNotNull($subscribeHandle);
        $this->waitForAcknowledgement($subscriber, $subscribeHandle);
        $this->assertCount(2, $subscribeHandle->getResult()?->filterResults ?? []);

        $unsubscribeHandle = $subscriber->unsubscribeWithOptions(new \PhpMqtt\Client\UnsubscribeOptions([$filterA, $filterB]));
        $this->assertNotNull($unsubscribeHandle);
        $this->waitForAcknowledgement($subscriber, $unsubscribeHandle);

        $result = $unsubscribeHandle->getResult();

        $this->assertNotNull($result);
        $this->assertSame(ReasonCode::SUCCESS, $result->reasonCode);
        $this->assertCount(2, $result->filterResults);
        $this->assertSame(ReasonCode::SUCCESS, $result->filterResults[0]->reasonCode);
        $this->assertSame(ReasonCode::SUCCESS, $result->filterResults[1]->reasonCode);

        $secondUnsubscribe = $subscriber->unsubscribeWithOptions(new \PhpMqtt\Client\UnsubscribeOptions([$filterA]));
        $this->assertNotNull($secondUnsubscribe);
        $this->waitForAcknowledgement($subscriber, $secondUnsubscribe);
        $secondResult = $secondUnsubscribe->getResult();

        $this->assertNotNull($secondResult);
        $this->assertSame(ReasonCode::NO_SUBSCRIPTION_EXISTED, $secondResult->reasonCode);
        $this->assertTrue($secondResult->isSuccess());
        $this->assertSame(ReasonCode::NO_SUBSCRIPTION_EXISTED, $secondResult->filterResults[0]->reasonCode);

        $publisher->publish($filterA, 'after-unsubscribe', 0);
        $publisher->publish($filterB, 'after-unsubscribe', 0);
        $this->loopFor($subscriber, 0.3);
        $this->assertSame([], $deliveries);
    }

    private function createClient(string $prefix): Mqtt5Client
    {
        $client = new Mqtt5Client(Endpoint::createTcp($this->mqttBrokerHost, $this->mqttBrokerPort), $this->uniqueClientId($prefix));

        $this->clients[] = $client;

        return $client;
    }

    private function cleanStartSettings(): ConnectionSettings
    {
        return (new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(cleanStart: true));
    }

    private function waitForAcknowledgement(Mqtt5Client $client, AcknowledgementHandle $handle, float $timeout = 3.0): void
    {
        $deadline = microtime(true) + $timeout;

        while (!$handle->isSettled() && microtime(true) < $deadline) {
            $client->loopOnce(0.0, true, 10_000);
        }

        $this->assertTrue($handle->isSettled(), 'The broker acknowledgement was not received in time.');
    }

    private function waitForDeliveries(Mqtt5Client $client, array &$deliveries, int $count, float $timeout = 3.0): void
    {
        $deadline = microtime(true) + $timeout;

        while (count($deliveries) < $count && microtime(true) < $deadline) {
            $client->loopOnce(0.0, true, 10_000);
        }

        $this->assertGreaterThanOrEqual($count, count($deliveries), 'The expected messages were not received in time.');
    }

    private function loopFor(Mqtt5Client $client, float $seconds): void
    {
        $deadline = microtime(true) + $seconds;

        while (microtime(true) < $deadline) {
            $client->loopOnce(0.0, true, 10_000);
        }
    }
}
