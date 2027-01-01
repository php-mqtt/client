<?php

declare(strict_types=1);

namespace Tests\Unit\Mqtt5;

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\AuthenticationChallenge;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\DisconnectOptions;
use PhpMqtt\Client\Exceptions\ConfigurationInvalidException;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\OutboundTopicAliasPolicy;
use PhpMqtt\Client\PayloadFormatIndicator;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\RetainHandling;
use PhpMqtt\Client\ServerDisconnect;
use PhpMqtt\Client\SubscribeOptions;
use PhpMqtt\Client\SubscriptionOptions;
use PhpMqtt\Client\UnsubscribeOptions;
use PhpMqtt\Client\UserProperty;
use PhpMqtt\Client\WillOptions;
use PHPUnit\Framework\TestCase;

/**
 * Tests defaults and validation of the MQTT 5 options value objects.
 *
 * @package Tests\Unit\Mqtt5
 */
class OptionsTest extends TestCase
{
    public function testUserPropertyStoresNameAndValue(): void
    {
        $property = new UserProperty('trace-id', 'abc-123');

        $this->assertSame('trace-id', $property->name);
        $this->assertSame('abc-123', $property->value);
    }

    public function testUserPropertyRejectsNulCharacters(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new UserProperty("name\0", 'value'); // NOSONAR
    }

    public function testUserPropertyRejectsNulCharactersInValue(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new UserProperty('name', "value\0"); // NOSONAR
    }

    public function testPublishOptionsDefaults(): void
    {
        $options = new PublishOptions();

        $this->assertNull($options->payloadFormatIndicator);
        $this->assertNull($options->messageExpiryInterval);
        $this->assertNull($options->contentType);
        $this->assertNull($options->responseTopic);
        $this->assertNull($options->correlationData);
        $this->assertSame([], $options->userProperties);
        $this->assertNull($options->topicAlias);
        $this->assertEquals($options, PublishOptions::none());
    }

    public function testPublishOptionsAcceptAllProperties(): void
    {
        $property = new UserProperty('key', 'value');
        $options  = new PublishOptions(
            PayloadFormatIndicator::UTF8,
            30,
            'application/json',
            'responses/topic',
            "\x01\x02binary",
            [$property],
            7
        );

        $this->assertSame(PayloadFormatIndicator::UTF8, $options->payloadFormatIndicator);
        $this->assertSame(30, $options->messageExpiryInterval);
        $this->assertSame('application/json', $options->contentType);
        $this->assertSame('responses/topic', $options->responseTopic);
        $this->assertSame("\x01\x02binary", $options->correlationData);
        $this->assertSame([$property], $options->userProperties);
        $this->assertSame(7, $options->topicAlias);
    }

    public function testPublishOptionsRejectInvalidMessageExpiry(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PublishOptions(messageExpiryInterval: -1); // NOSONAR
    }

    public function testPublishOptionsRejectTooLargeMessageExpiry(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PublishOptions(messageExpiryInterval: 4_294_967_296); // NOSONAR
    }

    public function testPublishOptionsRejectInvalidTopicAlias(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PublishOptions(topicAlias: 0); // NOSONAR
    }

    public function testOutboundTopicAliasPolicyDefaultsAndValidatesMaximumAliases(): void
    {
        $policy = new OutboundTopicAliasPolicy();

        $this->assertSame(65535, $policy->maximumAliases);

        $limited = new OutboundTopicAliasPolicy(maximumAliases: 4);

        $this->assertSame(4, $limited->maximumAliases);

        $this->expectException(\InvalidArgumentException::class);

        new OutboundTopicAliasPolicy(maximumAliases: 0); // NOSONAR
    }

    public function testMqtt5ConnectionOptionsPreserveOutboundTopicAliasPolicyAcrossConnectionModes(): void
    {
        $policy  = new OutboundTopicAliasPolicy(maximumAliases: 8);
        $options = new Mqtt5ConnectionOptions(outboundTopicAliasPolicy: $policy);

        $this->assertSame($policy, $options->outboundTopicAliasPolicy);
        $this->assertSame($policy, $options->withCleanStart(true)->outboundTopicAliasPolicy);
        $this->assertSame($policy, $options->forReconnect(120)->outboundTopicAliasPolicy);
        $this->assertNull((new Mqtt5ConnectionOptions())->outboundTopicAliasPolicy);
    }

    public function testPublishOptionsRejectTooLargeTopicAlias(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PublishOptions(topicAlias: 65536); // NOSONAR
    }

    public function testPublishOptionsRejectWildcardResponseTopic(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PublishOptions(responseTopic: 'responses/+'); // NOSONAR
    }

    public function testPublishOptionsRejectInvalidUserPropertyEntry(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PublishOptions(userProperties: [['key', 'value']]); // NOSONAR
    }

    public function testSubscriptionOptionsDefaults(): void
    {
        $options = new SubscriptionOptions('events/+/temperature');

        $this->assertSame('events/+/temperature', $options->topicFilter);
        $this->assertSame(0, $options->qualityOfService);
        $this->assertFalse($options->noLocal);
        $this->assertFalse($options->retainAsPublished);
        $this->assertSame(RetainHandling::SEND_ALWAYS, $options->retainHandling);
        $this->assertNull($options->subscriptionIdentifier);
        $this->assertSame([], $options->userProperties);
        $this->assertNull($options->callback);
    }

    public function testSubscriptionOptionsAcceptAllOptions(): void
    {
        $property = new UserProperty('team', 'core');
        $called   = false;
        $callback = function () use (&$called): void {
            $called = true;
        };

        $options = new SubscriptionOptions(
            'events/#',
            2,
            true,
            true,
            RetainHandling::DO_NOT_SEND,
            42,
            [$property],
            $callback
        );

        $this->assertSame(2, $options->qualityOfService);
        $this->assertTrue($options->noLocal);
        $this->assertTrue($options->retainAsPublished);
        $this->assertSame(RetainHandling::DO_NOT_SEND, $options->retainHandling);
        $this->assertSame(42, $options->subscriptionIdentifier);
        $this->assertSame([$property], $options->userProperties);
        $this->assertInstanceOf(\Closure::class, $options->callback);

        $options->callback->__invoke();

        $this->assertTrue($called);
    }

    public function testSubscriptionOptionsRejectInvalidQos(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SubscriptionOptions('events/#', 3); // NOSONAR
    }

    public function testSubscriptionOptionsRejectInvalidSubscriptionIdentifier(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SubscriptionOptions('events/#', subscriptionIdentifier: 0); // NOSONAR
    }

    public function testSubscriptionOptionsRejectTooLargeSubscriptionIdentifier(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SubscriptionOptions('events/#', subscriptionIdentifier: 268_435_456); // NOSONAR
    }

    public function testSubscriptionOptionsRejectEmptyTopicFilter(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SubscriptionOptions(''); // NOSONAR
    }

    public function testSubscriptionOptionsRejectInvalidMultiLevelWildcard(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SubscriptionOptions('events/#/temperature'); // NOSONAR
    }

    public function testSubscriptionOptionsRejectInvalidSingleLevelWildcard(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SubscriptionOptions('events/temp+'); // NOSONAR
    }

    public function testSubscriptionOptionsRejectNoLocalOnSharedSubscription(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SubscriptionOptions('$share/group/events/#', noLocal: true); // NOSONAR
    }

    public function testSubscribeOptionsWrapSubscriptions(): void
    {
        $first  = new SubscriptionOptions('events/a');
        $second = new SubscriptionOptions('events/b', 1);

        $options = new SubscribeOptions([$first, $second]);

        $this->assertSame([$first, $second], $options->subscriptions);
        $this->assertSame(2, $options->count());
        $this->assertSame([$first], SubscribeOptions::single($first)->subscriptions);
    }

    public function testSubscribeOptionsReindexSubscriptions(): void
    {
        $first  = new SubscriptionOptions('events/a');
        $second = new SubscriptionOptions('events/b');

        $options = new SubscribeOptions([5 => $first, 9 => $second]);

        $this->assertSame([$first, $second], $options->subscriptions);
    }

    public function testSubscribeOptionsRequireAtLeastOneSubscription(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SubscribeOptions([]); // NOSONAR
    }

    public function testSubscribeOptionsRejectInvalidEntries(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SubscribeOptions(['events/#']); // NOSONAR
    }

    public function testWillOptionsDefaults(): void
    {
        $options = new WillOptions('clients/offline', 'offline');

        $this->assertSame('clients/offline', $options->topic);
        $this->assertSame('offline', $options->payload);
        $this->assertSame(0, $options->qualityOfService);
        $this->assertFalse($options->retain);
        $this->assertSame(0, $options->willDelayInterval);
        $this->assertNull($options->payloadFormatIndicator);
        $this->assertNull($options->messageExpiryInterval);
        $this->assertNull($options->contentType);
        $this->assertNull($options->responseTopic);
        $this->assertNull($options->correlationData);
        $this->assertSame([], $options->userProperties);
    }

    public function testWillOptionsValidateTopicAndRanges(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new WillOptions('clients/+/offline', 'offline'); // NOSONAR
    }

    public function testWillOptionsRejectInvalidQos(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new WillOptions('clients/offline', 'offline', qualityOfService: 3); // NOSONAR
    }

    public function testWillOptionsRejectInvalidWillDelay(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new WillOptions('clients/offline', 'offline', willDelayInterval: -1); // NOSONAR
    }

    public function testWillOptionsEffectiveDelayHonorsSessionExpiry(): void
    {
        $will = new WillOptions('clients/offline', 'offline', willDelayInterval: 30);

        $this->assertSame(0, $will->getEffectiveWillDelayInterval(0));
        $this->assertSame(10, $will->getEffectiveWillDelayInterval(10));
        $this->assertSame(30, $will->getEffectiveWillDelayInterval(30));
        $this->assertSame(30, $will->getEffectiveWillDelayInterval(120));
    }

    public function testWillOptionsEffectiveDelayRejectsInvalidSessionExpiry(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new WillOptions('clients/offline', 'offline'))->getEffectiveWillDelayInterval(-1);
    }

    public function testMqtt5ConnectionOptionsForReconnectDisablesCleanStartAndPreservesSessionExpiry(): void
    {
        $will    = new WillOptions('clients/offline', 'offline', willDelayInterval: 15);
        $options = new Mqtt5ConnectionOptions(
            true,
            120,
            20,
            1024,
            10,
            true,
            false,
            [new UserProperty('region', 'eu')],
            'SCRAM-SHA-1',
            "\x00\x01auth",
            $will
        );

        $resumed = $options->forReconnect();

        $this->assertFalse($resumed->cleanStart);
        $this->assertSame(120, $resumed->sessionExpiryInterval);
        $this->assertSame(20, $resumed->receiveMaximum);
        $this->assertSame(1024, $resumed->maximumPacketSize);
        $this->assertSame(10, $resumed->topicAliasMaximum);
        $this->assertTrue($resumed->requestResponseInformation);
        $this->assertFalse($resumed->requestProblemInformation);
        $this->assertSame($options->userProperties, $resumed->userProperties);
        $this->assertSame('SCRAM-SHA-1', $resumed->authenticationMethod);
        $this->assertSame("\x00\x01auth", $resumed->authenticationData);
        $this->assertSame($will, $resumed->will);

        $negotiated = $options->forReconnect(300);

        $this->assertFalse($negotiated->cleanStart);
        $this->assertSame(300, $negotiated->sessionExpiryInterval);
    }

    public function testMqtt5ConnectionOptionsDefaults(): void
    {
        $options = new Mqtt5ConnectionOptions();

        $this->assertFalse($options->cleanStart);
        $this->assertSame(0, $options->sessionExpiryInterval);
        $this->assertSame(65535, $options->receiveMaximum);
        $this->assertSame(268_435_455, $options->maximumPacketSize);
        $this->assertSame(0, $options->topicAliasMaximum);
        $this->assertFalse($options->requestResponseInformation);
        $this->assertTrue($options->requestProblemInformation);
        $this->assertSame([], $options->userProperties);
        $this->assertNull($options->authenticationMethod);
        $this->assertNull($options->authenticationData);
        $this->assertNull($options->will);
        $this->assertEquals($options, Mqtt5ConnectionOptions::defaults());
    }

    public function testMqtt5ConnectionOptionsAcceptAllOptions(): void
    {
        $will = new WillOptions('clients/offline', 'offline');
        $prop = new UserProperty('region', 'eu');

        $options = new Mqtt5ConnectionOptions(
            true,
            3600,
            20,
            1024,
            10,
            true,
            false,
            [$prop],
            'SCRAM-SHA-1',
            "\x00\x01auth",
            $will
        );

        $this->assertTrue($options->cleanStart);
        $this->assertSame(3600, $options->sessionExpiryInterval);
        $this->assertSame(20, $options->receiveMaximum);
        $this->assertSame(1024, $options->maximumPacketSize);
        $this->assertSame(10, $options->topicAliasMaximum);
        $this->assertTrue($options->requestResponseInformation);
        $this->assertFalse($options->requestProblemInformation);
        $this->assertSame([$prop], $options->userProperties);
        $this->assertSame('SCRAM-SHA-1', $options->authenticationMethod);
        $this->assertSame("\x00\x01auth", $options->authenticationData);
        $this->assertSame($will, $options->will);
    }

    public function testMqtt5ConnectionOptionsRejectZeroReceiveMaximum(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Mqtt5ConnectionOptions(receiveMaximum: 0); // NOSONAR
    }

    public function testMqtt5ConnectionOptionsRejectTooLargeReceiveMaximum(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Mqtt5ConnectionOptions(receiveMaximum: 65536); // NOSONAR
    }

    public function testMqtt5ConnectionOptionsRejectTooLargeMaximumPacketSize(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Mqtt5ConnectionOptions(maximumPacketSize: 4_294_967_296); // NOSONAR
    }

    public function testMqtt5ConnectionOptionsAcceptMaximumFourBytePacketSize(): void
    {
        $options = new Mqtt5ConnectionOptions(maximumPacketSize: 4_294_967_295);

        $this->assertSame(4_294_967_295, $options->maximumPacketSize);
    }

    public function testMqtt5ConnectionOptionsRejectTooLargeTopicAliasMaximum(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Mqtt5ConnectionOptions(topicAliasMaximum: 65536); // NOSONAR
    }

    public function testMqtt5ConnectionOptionsRejectTooLargeSessionExpiry(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Mqtt5ConnectionOptions(sessionExpiryInterval: 4_294_967_296); // NOSONAR
    }

    public function testMqtt5ConnectionOptionsRejectAuthDataWithoutMethod(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Mqtt5ConnectionOptions(authenticationData: 'data'); // NOSONAR
    }

    public function testMqtt5ConnectionOptionsRejectEmptyAuthenticationMethod(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new Mqtt5ConnectionOptions(authenticationMethod: ''); // NOSONAR
    }

    public function testConnectionSettingsComposeMqtt5OptionsImmutably(): void
    {
        $options  = new Mqtt5ConnectionOptions(cleanStart: true);
        $settings = new ConnectionSettings();
        $updated  = $settings->setMqtt5Options($options);

        $this->assertNotSame($settings, $updated);
        $this->assertNull($settings->getMqtt5Options());
        $this->assertSame($options, $updated->getMqtt5Options());
        $this->assertNull($updated->setMqtt5Options(null)->getMqtt5Options());
    }

    public function testMqtt3ClientRejectsMqtt5ConnectionOptions(): void
    {
        $client   = new Mqtt3Client(Endpoint::createTcp('localhost', 1883), 'test-client');
        $settings = (new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions());

        $this->expectException(ConfigurationInvalidException::class);

        $client->connect($settings);
    }

    public function testDisconnectOptionsDefaults(): void
    {
        $options = new DisconnectOptions();

        $this->assertSame(ReasonCode::SUCCESS, $options->reasonCode);
        $this->assertNull($options->sessionExpiryInterval);
        $this->assertNull($options->reasonString);
        $this->assertSame([], $options->userProperties);
    }

    public function testDisconnectOptionsAcceptAllOptions(): void
    {
        $property = new UserProperty('reason', 'maintenance');
        $options  = new DisconnectOptions(
            ReasonCode::DISCONNECT_WITH_WILL_MESSAGE,
            60,
            'shutting down',
            [$property]
        );

        $this->assertSame(ReasonCode::DISCONNECT_WITH_WILL_MESSAGE, $options->reasonCode);
        $this->assertSame(60, $options->sessionExpiryInterval);
        $this->assertSame('shutting down', $options->reasonString);
        $this->assertSame([$property], $options->userProperties);
    }

    public function testDisconnectOptionsRejectNonDisconnectReasonCode(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new DisconnectOptions(ReasonCode::GRANTED_QOS_1); // NOSONAR
    }

    public function testDisconnectOptionsRejectServerOnlyReasonCode(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new DisconnectOptions(ReasonCode::USE_ANOTHER_SERVER); // NOSONAR
    }

    public function testDisconnectOptionsRejectInvalidSessionExpiry(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new DisconnectOptions(sessionExpiryInterval: -1); // NOSONAR
    }

    public function testDisconnectOptionsRejectNulReasonString(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new DisconnectOptions(reasonString: "reason\0"); // NOSONAR
    }

    public function testServerDisconnectValueObjectExposesPropertiesAndRedirection(): void
    {
        $property   = new UserProperty('region', 'eu');
        $disconnect = new ServerDisconnect(
            ReasonCode::USE_ANOTHER_SERVER,
            60,
            'use another server',
            [$property],
            'other.example:1883'
        );

        $this->assertSame(ReasonCode::USE_ANOTHER_SERVER, $disconnect->reasonCode);
        $this->assertSame(60, $disconnect->sessionExpiryInterval);
        $this->assertSame('use another server', $disconnect->reasonString);
        $this->assertSame('other.example:1883', $disconnect->serverReference);
        $this->assertTrue($disconnect->isRedirection());
        $this->assertSame([$property], $disconnect->userProperties);

        $this->assertFalse((new ServerDisconnect(ReasonCode::SERVER_SHUTTING_DOWN))->isRedirection());
    }

    public function testServerDisconnectRejectsClientOnlyReasonCode(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ServerDisconnect(ReasonCode::DISCONNECT_WITH_WILL_MESSAGE); // NOSONAR
    }

    public function testAuthenticationChallengeCarriesBinaryDataAndValidatesFields(): void
    {
        $challenge = new AuthenticationChallenge(
            'SCRAM-SHA-1',
            "\xFFchallenge\x00",
            ReasonCode::CONTINUE_AUTHENTICATION,
            false,
            2,
            'continue',
            [new UserProperty('round', '2')]
        );

        $this->assertSame('SCRAM-SHA-1', $challenge->authenticationMethod);
        $this->assertSame("\xFFchallenge\x00", $challenge->authenticationData);
        $this->assertSame(ReasonCode::CONTINUE_AUTHENTICATION, $challenge->reasonCode);
        $this->assertFalse($challenge->reauthentication);
        $this->assertSame(2, $challenge->round);
        $this->assertSame('continue', $challenge->reasonString);
        $this->assertCount(1, $challenge->userProperties);

        $this->expectException(\InvalidArgumentException::class);

        new AuthenticationChallenge('SCRAM-SHA-1', reasonCode: ReasonCode::SUCCESS); // NOSONAR
    }

    public function testUnsubscribeOptionsExposeFiltersAndCount(): void
    {
        $options = new UnsubscribeOptions(['events/#', 'other/+']);

        $this->assertSame(['events/#', 'other/+'], $options->topicFilters);
        $this->assertSame(2, $options->count());
    }

    public function testUnsubscribeOptionsRejectNonStringFilter(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new UnsubscribeOptions([123]); // NOSONAR
    }
}
