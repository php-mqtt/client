<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\AcknowledgementHandle;
use PhpMqtt\Client\AcknowledgementResult;
use PhpMqtt\Client\ConnectionInfo;
use PhpMqtt\Client\MessageContext;
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\PayloadFormatIndicator;
use PhpMqtt\Client\Persistence\PendingIncomingPublish;
use PhpMqtt\Client\Persistence\UtcTime;
use PhpMqtt\Client\PublishProperties;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\ReceivedMessage;
use PhpMqtt\Client\RetainHandling;
use PhpMqtt\Client\UserProperty;
use PHPUnit\Framework\TestCase;

/**
 * Tests the MQTT 5 message, connection information and acknowledgement value objects.
 *
 * @package Tests\Unit\Mqtt5
 */
class MessagesTest extends TestCase
{
    public function testPublishPropertiesDefaults(): void
    {
        $properties = new PublishProperties();

        $this->assertNull($properties->payloadFormatIndicator);
        $this->assertNull($properties->messageExpiryInterval);
        $this->assertNull($properties->contentType);
        $this->assertNull($properties->responseTopic);
        $this->assertNull($properties->correlationData);
        $this->assertSame([], $properties->userProperties);
        $this->assertNull($properties->topicAlias);
        $this->assertSame([], $properties->subscriptionIdentifiers);
        $this->assertEquals($properties, PublishProperties::none());
    }

    public function testPublishPropertiesAcceptAllFields(): void
    {
        $property   = new UserProperty('key', 'value');
        $properties = new PublishProperties(
            PayloadFormatIndicator::UTF8,
            120,
            'text/plain',
            'reply/topic',
            "\x00binary",
            [$property],
            3,
            [12, 34]
        );

        $this->assertSame(PayloadFormatIndicator::UTF8, $properties->payloadFormatIndicator);
        $this->assertSame(120, $properties->messageExpiryInterval);
        $this->assertSame('text/plain', $properties->contentType);
        $this->assertSame('reply/topic', $properties->responseTopic);
        $this->assertSame("\x00binary", $properties->correlationData);
        $this->assertSame([$property], $properties->userProperties);
        $this->assertSame(3, $properties->topicAlias);
        $this->assertSame([12, 34], $properties->subscriptionIdentifiers);
    }

    public function testPublishPropertiesRejectInvalidSubscriptionIdentifier(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PublishProperties(subscriptionIdentifiers: [0]); // NOSONAR
    }

    public function testPublishPropertiesRejectNonIntegerSubscriptionIdentifier(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PublishProperties(subscriptionIdentifiers: ['12']); // NOSONAR
    }

    public function testPublishPropertiesRejectInvalidTopicAlias(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PublishProperties(topicAlias: 0); // NOSONAR
    }

    public function testReceivedMessageDefaults(): void
    {
        $message = new ReceivedMessage('events/temperature', '21.5');

        $this->assertSame('events/temperature', $message->topic);
        $this->assertSame('21.5', $message->payload);
        $this->assertSame(0, $message->qualityOfService);
        $this->assertFalse($message->duplicate);
        $this->assertFalse($message->retain);
        $this->assertNull($message->packetId);
        $this->assertEquals(new PublishProperties(), $message->properties);
        $this->assertSame([], $message->getSubscriptionIdentifiers());
    }

    public function testReceivedMessageAcceptsAllFields(): void
    {
        $properties = new PublishProperties(subscriptionIdentifiers: [4, 9]);
        $message    = new ReceivedMessage('events/temperature', '21.5', 2, true, true, 17, $properties);

        $this->assertSame(2, $message->qualityOfService);
        $this->assertTrue($message->duplicate);
        $this->assertTrue($message->retain);
        $this->assertSame(17, $message->packetId);
        $this->assertSame($properties, $message->properties);
        $this->assertSame([4, 9], $message->getSubscriptionIdentifiers());
    }

    public function testReceivedMessageRejectsWildcardTopic(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ReceivedMessage('events/+', 'payload'); // NOSONAR
    }

    public function testReceivedMessageRejectsInvalidQos(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ReceivedMessage('events', 'payload', 3); // NOSONAR
    }

    public function testReceivedMessageRejectsPacketIdentifierOnQos0(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ReceivedMessage('events', 'payload', 0, false, false, 5); // NOSONAR
    }

    public function testReceivedMessageRejectsDuplicateFlagOnQos0(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ReceivedMessage('events', 'payload', 0, true); // NOSONAR
    }

    public function testReceivedMessageRejectsInvalidPacketIdentifier(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ReceivedMessage('events', 'payload', 1, false, false, 0); // NOSONAR
    }

    public function testMessageContextExposesMessageAndSubscriptionData(): void
    {
        $message = new ReceivedMessage('events/room1/temperature', '21.5', 1, false, true, 8);
        $context = new MessageContext($message, [7], ['room1'], 'events/+/temperature');

        $this->assertSame($message, $context->message);
        $this->assertSame('events/room1/temperature', $context->getTopic());
        $this->assertSame('21.5', $context->getPayload());
        $this->assertSame(1, $context->getQualityOfService());
        $this->assertFalse($context->isDuplicate());
        $this->assertTrue($context->isRetained());
        $this->assertSame(8, $context->getPacketId());
        $this->assertSame($message->properties, $context->getProperties());
        $this->assertSame([7], $context->subscriptionIdentifiers);
        $this->assertSame(['room1'], $context->matchedWildcards);
        $this->assertSame('events/+/temperature', $context->topicFilter);
    }

    public function testMessageContextExposesDeliveredRetainAndSubscriptionMetadata(): void
    {
        $message = new ReceivedMessage('events/room1/temperature', '21.5', 1, false, true, 8);
        $context = new MessageContext($message, [7], ['room1'], 'events/+/temperature', true, true, RetainHandling::DO_NOT_SEND, 7);

        $this->assertTrue($context->isRetained());
        $this->assertTrue($context->isRawRetained());
        $this->assertTrue($context->isDeliveredRetained());
        $this->assertTrue($context->isRetainAsPublished());
        $this->assertSame(RetainHandling::DO_NOT_SEND, $context->getRetainHandling());
        $this->assertSame(7, $context->getSubscriptionIdentifier());
        $this->assertSame([7], $context->getSubscriptionIdentifiers());
        $this->assertSame(['room1'], $context->getMatchedWildcards());
        $this->assertSame('events/+/temperature', $context->getTopicFilter());

        $defaultContext = new MessageContext($message, [], [], null, null, true);

        $this->assertTrue($defaultContext->isRawRetained());
        $this->assertFalse($defaultContext->isDeliveredRetained());
        $this->assertNull($defaultContext->getRetainHandling());
        $this->assertNull($defaultContext->getSubscriptionIdentifier());
    }

    public function testMessageContextRejectsInvalidSubscriptionIdentifier(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new MessageContext(new ReceivedMessage('events', 'payload'), [0]); // NOSONAR
    }

    public function testMessageContextRejectsInvalidDedicatedSubscriptionIdentifier(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new MessageContext(new ReceivedMessage('events', 'payload'), [], [], null, null, false, null, 0); // NOSONAR
    }

    public function testMessageContextRejectsNonStringMatchedWildcard(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new MessageContext(new ReceivedMessage('events', 'payload'), [], [123]); // NOSONAR
    }

    public function testMessageContextRejectsNulTopicFilter(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new MessageContext(new ReceivedMessage('events', 'payload'), [], [], "events\0"); // NOSONAR
    }

    public function testConnectionInfoDefaultsReflectEffectiveCapabilities(): void
    {
        $info = new ConnectionInfo();

        $this->assertFalse($info->sessionPresent);
        $this->assertSame(ReasonCode::SUCCESS, $info->reasonCode);
        $this->assertNull($info->assignedClientIdentifier);
        $this->assertNull($info->serverKeepAlive);
        $this->assertSame(65535, $info->receiveMaximum);
        $this->assertSame(268_435_455, $info->maximumPacketSize);
        $this->assertSame(2, $info->maximumQos);
        $this->assertTrue($info->retainAvailable);
        $this->assertSame(0, $info->topicAliasMaximum);
        $this->assertTrue($info->wildcardSubscriptionAvailable);
        $this->assertTrue($info->subscriptionIdentifiersAvailable);
        $this->assertTrue($info->sharedSubscriptionAvailable);
        $this->assertNull($info->sessionExpiryInterval);
        $this->assertNull($info->responseInformation);
        $this->assertNull($info->serverReference);
        $this->assertNull($info->authenticationMethod);
        $this->assertNull($info->authenticationData);
        $this->assertNull($info->reasonString);
        $this->assertSame([], $info->userProperties);
    }

    public function testConnectionInfoAcceptsNegotiatedCapabilities(): void
    {
        $property = new UserProperty('server', 'mosquitto');
        $info     = new ConnectionInfo(
            true,
            ReasonCode::SUCCESS,
            'assigned-client',
            30,
            10,
            2048,
            1,
            false,
            5,
            false,
            false,
            false,
            600,
            'response/prefix',
            'mqtt://other:1883',
            'SCRAM-SHA-1',
            "\x00\x01data",
            'connected',
            [$property]
        );

        $this->assertTrue($info->sessionPresent);
        $this->assertSame('assigned-client', $info->assignedClientIdentifier);
        $this->assertSame(30, $info->serverKeepAlive);
        $this->assertSame(10, $info->receiveMaximum);
        $this->assertSame(2048, $info->maximumPacketSize);
        $this->assertSame(1, $info->maximumQos);
        $this->assertFalse($info->retainAvailable);
        $this->assertSame(5, $info->topicAliasMaximum);
        $this->assertFalse($info->wildcardSubscriptionAvailable);
        $this->assertFalse($info->subscriptionIdentifiersAvailable);
        $this->assertFalse($info->sharedSubscriptionAvailable);
        $this->assertSame(600, $info->sessionExpiryInterval);
        $this->assertSame('response/prefix', $info->responseInformation);
        $this->assertSame('mqtt://other:1883', $info->serverReference);
        $this->assertSame('SCRAM-SHA-1', $info->authenticationMethod);
        $this->assertSame("\x00\x01data", $info->authenticationData);
        $this->assertSame('connected', $info->reasonString);
        $this->assertSame([$property], $info->userProperties);
    }

    public function testConnectionInfoRejectsInvalidMaximumQos(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ConnectionInfo(maximumQos: 3); // NOSONAR
    }

    public function testConnectionInfoRejectsInvalidReceiveMaximum(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ConnectionInfo(receiveMaximum: 0); // NOSONAR
    }

    public function testConnectionInfoRejectsInvalidServerKeepAlive(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ConnectionInfo(serverKeepAlive: 65536); // NOSONAR
    }

    public function testAcknowledgementResultSuccessAndErrorHelpers(): void
    {
        $success = new AcknowledgementResult(ReasonCode::SUCCESS, 'ok', [], 5);
        $error   = new AcknowledgementResult(ReasonCode::QUOTA_EXCEEDED, 'quota', [], 6);

        $this->assertTrue($success->isSuccess());
        $this->assertFalse($success->isError());
        $this->assertFalse($error->isSuccess());
        $this->assertTrue($error->isError());
        $this->assertSame(5, $success->packetId);
        $this->assertSame('quota', $error->reasonString);
    }

    public function testAcknowledgementResultRejectsInvalidPacketIdentifier(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new AcknowledgementResult(ReasonCode::SUCCESS, packetId: 65536); // NOSONAR
    }

    public function testAcknowledgementResultRejectsNulReasonString(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new AcknowledgementResult(ReasonCode::SUCCESS, "ok\0"); // NOSONAR
    }

    public function testAcknowledgementResultRejectsInvalidFilterResult(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new AcknowledgementResult(ReasonCode::SUCCESS, filterResults: ['not a filter result']); // NOSONAR
    }

    public function testPendingIncomingPublishExpiryHelpers(): void
    {
        $message = new ReceivedMessage('events/temp', '21.5', QualityOfService::AT_LEAST_ONCE, packetId: 7);
        $pending = new PendingIncomingPublish(7, $message);

        $this->assertNull($pending->expiresAt);
        $this->assertFalse($pending->isExpiredAt(UtcTime::fromUnixTimestamp(10.0)->toDateTimeImmutable()));

        $pending = new PendingIncomingPublish(7, $message, UtcTime::fromUnixTimestamp(10.5)->toDateTimeImmutable());

        $this->assertNotNull($pending->expiresAt);
        $this->assertFalse($pending->isExpiredAt(UtcTime::fromUnixTimestamp(10.4)->toDateTimeImmutable()));
        $this->assertTrue($pending->isExpiredAt(UtcTime::fromUnixTimestamp(10.5)->toDateTimeImmutable()));
        $this->assertTrue($pending->isExpiredAt(UtcTime::fromUnixTimestamp(10.6)->toDateTimeImmutable()));
    }

    public function testAcknowledgementHandleInvokesCallbacksBeforeAndAfterSettlement(): void
    {
        $handle   = new AcknowledgementHandle(7, MessageType::PUBLISH_ACKNOWLEDGEMENT);
        $events   = [];
        $callback = static function (AcknowledgementResult $result) use (&$events): void {
            $events[] = $result->reasonCode->name;
        };

        $this->assertFalse($handle->isSettled());
        $this->assertNull($handle->getResult());

        $handle->onComplete($callback);

        $result = new AcknowledgementResult(ReasonCode::SUCCESS, packetId: 7);
        $handle->settle($result);

        $this->assertTrue($handle->isSettled());
        $this->assertSame($result, $handle->getResult());
        $this->assertSame(['SUCCESS'], $events);

        $handle->onComplete($callback);

        $this->assertSame(['SUCCESS', 'SUCCESS'], $events);
    }

    public function testAcknowledgementHandleRejectsDoubleSettlement(): void
    {
        $handle = new AcknowledgementHandle(1, MessageType::PUBLISH_ACKNOWLEDGEMENT);
        $handle->settle(new AcknowledgementResult(ReasonCode::SUCCESS));

        $this->expectException(\LogicException::class);

        $handle->settle(new AcknowledgementResult(ReasonCode::SUCCESS));
    }

    public function testAcknowledgementHandleRejectsInvalidPacketIdentifier(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new AcknowledgementHandle(0, MessageType::PUBLISH_ACKNOWLEDGEMENT); // NOSONAR
    }
}
