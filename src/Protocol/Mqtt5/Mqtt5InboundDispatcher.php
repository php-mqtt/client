<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Protocol\Mqtt5;

use PhpMqtt\Client\AcknowledgementResult;
use PhpMqtt\Client\Exceptions\DataTransferException;
use PhpMqtt\Client\Exceptions\ProtocolViolationException;
use PhpMqtt\Client\MessageContext;
use PhpMqtt\Client\Persistence\OutgoingKind;
use PhpMqtt\Client\Persistence\OutgoingState;
use PhpMqtt\Client\Persistence\PendingIncomingPublish;
use PhpMqtt\Client\Persistence\PendingPublish;
use PhpMqtt\Client\Persistence\SubscriptionRecord;
use PhpMqtt\Client\Persistence\UtcTime;
use PhpMqtt\Client\Protocol\Packet;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\ReceivedMessage;
use PhpMqtt\Client\Runtime\ClientRuntime;

/**
 * Inbound packet dispatch and message delivery for MQTT 5.
 *
 * Routes packets received after the connection handshake to the matching
 * acknowledgement, subscription or delivery flow and enforces inbound protocol
 * constraints such as Request Problem Information and Receive Maximum.
 *
 * @internal
 * @package PhpMqtt\Client\Protocol\Mqtt5
 */
final class Mqtt5InboundDispatcher
{
    /**
     * Creates a new inbound dispatcher.
     */
    public function __construct(
        private Mqtt5DriverContext $context,
        private Mqtt5PacketGateway $gateway,
        private Mqtt5OutboundQueue $outbound,
        private Mqtt5SubscriptionManager $subscriptions,
        private Mqtt5ConnectionNegotiator $negotiator,
    )
    {
    }

    /**
     * Handles one packet received after the connection handshake completed.
     *
     * @throws DataTransferException
     * @throws ProtocolViolationException
     */
    public function handleConnectedPacket(Mqtt5Session $session, ClientRuntime $runtime, Packet $packet): void
    {
        $this->assertProblemInformationAllowed($session, $runtime, $packet);

        if ($packet instanceof PublishPacket) {
            $this->handleIncomingPublish($session, $runtime, $packet);

            return;
        }

        if ($packet instanceof PubAckPacket) {
            $this->handlePubAck($session, $runtime, $packet);

            return;
        }

        if ($packet instanceof PubRecPacket) {
            $this->handlePubRec($session, $runtime, $packet);

            return;
        }

        if ($packet instanceof PubRelPacket) {
            $this->handlePubRel($session, $runtime, $packet);

            return;
        }

        if ($packet instanceof PubCompPacket) {
            $this->handlePubComp($session, $runtime, $packet);

            return;
        }

        if ($packet instanceof SubAckPacket) {
            $this->subscriptions->handleSubAck($packet, $runtime);

            return;
        }

        if ($packet instanceof UnsubAckPacket) {
            $this->subscriptions->handleUnsubAck($packet);

            return;
        }

        if ($packet instanceof PingRespPacket) {
            $runtime->getPingTimer()->clearPingResponseExpectation();

            return;
        }

        if ($packet instanceof PingReqPacket) {
            throw new ProtocolViolationException('The broker must not send a PINGREQ packet to a client');
        }

        if ($packet instanceof DisconnectPacket) {
            $this->negotiator->handleServerDisconnect($session, $runtime, $packet);

            return;
        }

        if ($packet instanceof AuthPacket) {
            throw new ProtocolViolationException(
                'The broker must not initiate enhanced authentication after the connection handshake completed'
            );
        }

        if ($packet instanceof ConnAckPacket) {
            throw new ProtocolViolationException('The broker must not send more than one CONNACK packet per connection');
        }

        if ($packet instanceof ConnectPacket) {
            throw new ProtocolViolationException('The broker must not send a CONNECT packet to a client');
        }

        if ($packet instanceof SubscribePacket) {
            throw new ProtocolViolationException('The broker must not send a SUBSCRIBE packet to a client');
        }

        if ($packet instanceof UnsubscribePacket) {
            throw new ProtocolViolationException('The broker must not send an UNSUBSCRIBE packet to a client');
        }

        throw new ProtocolViolationException(sprintf(
            'The broker sent an unexpected %s packet to the client',
            $packet->getType()->value
        ));
    }

    /**
     * Handles an incoming PUBLISH packet including its QoS acknowledgement flow.
     *
     * @throws DataTransferException
     * @throws ProtocolViolationException
     */
    public function handleIncomingPublish(Mqtt5Session $session, ClientRuntime $runtime, PublishPacket $packet): void
    {
        $topic = $this->resolveIncomingTopic($session, $packet);

        if ($packet->qualityOfService > QualityOfService::AT_MOST_ONCE) {
            $repository = $this->context->getRepository();
            $existing   = $repository->getPendingIncoming((int) $packet->packetId);

            if (!$existing instanceof PendingIncomingPublish
                && $repository->countPendingIncoming() >= $session->getInboundReceiveMaximum()
            ) {
                $this->gateway->failWithDisconnect(
                    session: $session,
                    runtime: $runtime,
                    reasonCode: ReasonCode::RECEIVE_MAXIMUM_EXCEEDED,
                    message: 'The broker sent more unacknowledged QoS 1/2 PUBLISH packets than the client Receive Maximum allows.'
                );
            }
        }

        $message = new ReceivedMessage(
            topic: $topic,
            payload: $packet->payload,
            qualityOfService: $packet->qualityOfService,
            duplicate: $packet->duplicate,
            retain: $packet->retain,
            packetId: $packet->packetId,
            properties: $packet->properties
        );

        if ($packet->qualityOfService === QualityOfService::EXACTLY_ONCE) {
            // Validate subscription identifiers before storing state or sending PUBREC, so a
            // malformed QoS 2 delivery is never acknowledged as accepted. Snapshot the resolved
            // subscriptions so later local unsubscribe/resubscribe activity cannot invalidate
            // the already accepted QoS 2 exchange.
            $matchingSubscriptions = $this->subscriptions->matchingSubscriptionsForMessage($message, $session, $runtime);

            $expiresAt = null;
            $expiry    = $packet->properties->messageExpiryInterval;
            $now       = $runtime->currentDateTimeImmutable();

            if ($expiry !== null) {
                $expiresAt = UtcTime::fromDateTimeImmutable($now)->plusSeconds($expiry)->toDateTimeImmutable();
            }

            $encoded = $this->gateway->encodeOutboundPacket($session, new PubRecPacket((int) $packet->packetId, ReasonCode::SUCCESS));

            $this->context->getRepository()->insertPendingIncoming(new PendingIncomingPublish(
                messageId: (int) $packet->packetId,
                message: $message,
                expiresAt: $expiresAt,
                matchingSubscriptions: $matchingSubscriptions,
                receivedAt: $now
            ));

            $runtime->writeToSocket($encoded);

            return;
        }

        $encoded = null;

        if ($packet->qualityOfService === QualityOfService::AT_LEAST_ONCE) {
            $encoded = $this->gateway->encodeOutboundPacket($session, new PubAckPacket((int) $packet->packetId, ReasonCode::SUCCESS));
        }

        $this->deliverIncomingMessage($runtime, $message, null, $session);

        if ($encoded !== null) {
            $runtime->writeToSocket($encoded);
        }
    }

    /**
     * Resolves the effective topic name of an incoming PUBLISH using connection-scoped topic aliases.
     *
     * @throws ProtocolViolationException
     */
    public function resolveIncomingTopic(Mqtt5Session $session, PublishPacket $packet): string
    {
        $topicAlias = $packet->properties->topicAlias;

        if ($topicAlias === null) {
            return $packet->topic;
        }

        if ($topicAlias < 1) {
            throw new ProtocolViolationException('The topic alias must not be zero');
        }

        $maximum = $session->getInboundTopicAliasMaximum();

        if ($topicAlias > $maximum) {
            throw new ProtocolViolationException(sprintf(
                'The topic alias [%d] exceeds the maximum topic alias [%d] accepted by the client',
                $topicAlias,
                $maximum
            ));
        }

        if ($packet->topic !== '') {
            $session->registerInboundTopicAlias($topicAlias, $packet->topic);

            return $packet->topic;
        }

        $resolved = $session->resolveInboundTopicAlias($topicAlias);

        if ($resolved === null) {
            throw new ProtocolViolationException(sprintf(
                'The topic alias [%d] is not established on this connection',
                $topicAlias
            ));
        }

        return $resolved;
    }

    /**
     * Handles an incoming PUBACK for an outgoing QoS 1 PUBLISH.
     */
    public function handlePubAck(Mqtt5Session $session, ClientRuntime $runtime, PubAckPacket $packet): void
    {
        $repository = $this->context->getRepository();
        $removed    = $repository->removePendingOutgoing($packet->packetId, OutgoingKind::PUBLISH, OutgoingState::AWAITING_ACK);

        if (!$removed instanceof PendingPublish || $removed->qualityOfService !== QualityOfService::AT_LEAST_ONCE) {
            return;
        }

        $session->releasePublishCredit($packet->packetId);
        $this->outbound->settlePublishHandle($packet->packetId, $this->buildAcknowledgementResult($packet));
        $this->outbound->flushPendingOutgoingMessages($this->context->getSession($session), $runtime);
    }

    /**
     * Handles an incoming PUBREC for an outgoing QoS 2 PUBLISH.
     *
     * @throws DataTransferException
     */
    public function handlePubRec(Mqtt5Session $session, ClientRuntime $runtime, PubRecPacket $packet): void
    {
        $repository = $this->context->getRepository();
        $pending    = $repository->getPendingOutgoing($packet->packetId);

        if (!$pending instanceof PendingPublish || $pending->qualityOfService !== QualityOfService::EXACTLY_ONCE) {
            return;
        }

        if ($packet->reasonCode->isError()) {
            $removed = $repository->removePendingOutgoing($packet->packetId, OutgoingKind::PUBLISH, OutgoingState::AWAITING_PUBREC)
                ?? $repository->removePendingOutgoing($packet->packetId, OutgoingKind::PUBLISH, OutgoingState::AWAITING_PUBCOMP);

            if ($removed !== null) {
                $session->releasePublishCredit($packet->packetId);
                $this->outbound->settlePublishHandle($packet->packetId, $this->buildAcknowledgementResult($packet));
                $this->outbound->flushPendingOutgoingMessages($this->context->getSession($session), $runtime);
            }

            return;
        }

        $now = $runtime->currentDateTimeImmutable();

        if ($repository->markOutgoingPublishReceived($packet->packetId, $now) === null) {
            return;
        }

        // Commit the transmission attempt before writing PUBREL so a crash replays the PUBREL.
        $repository->recordOutgoingTransmission($packet->packetId, $now);

        $this->gateway->writePubRelPacket($runtime, $packet->packetId);
    }

    /**
     * Handles an incoming PUBCOMP for an outgoing QoS 2 PUBLISH.
     */
    public function handlePubComp(Mqtt5Session $session, ClientRuntime $runtime, PubCompPacket $packet): void
    {
        $repository = $this->context->getRepository();
        $pending    = $repository->getPendingOutgoing($packet->packetId);

        if (!$pending instanceof PendingPublish || $pending->qualityOfService !== QualityOfService::EXACTLY_ONCE) {
            throw new ProtocolViolationException(sprintf(
                'Received PUBCOMP for packet identifier [%d] without a matching pending QoS 2 PUBLISH.',
                $packet->packetId
            ));
        }

        if ($pending->state !== OutgoingState::AWAITING_PUBCOMP) {
            throw new ProtocolViolationException(sprintf(
                'Received PUBCOMP for packet identifier [%d] before PUBREC completed the PUBLISH step.',
                $packet->packetId
            ));
        }

        $removed = $repository->removePendingOutgoing($packet->packetId, OutgoingKind::PUBLISH, OutgoingState::AWAITING_PUBCOMP);

        if ($removed === null) {
            throw new ProtocolViolationException(sprintf(
                'Received PUBCOMP for packet identifier [%d] without a matching pending QoS 2 PUBLISH.',
                $packet->packetId
            ));
        }

        $session->releasePublishCredit($packet->packetId);
        $this->outbound->settlePublishHandle($packet->packetId, $this->buildAcknowledgementResult($packet));
        $this->outbound->flushPendingOutgoingMessages($this->context->getSession($session), $runtime);
    }

    /**
     * Handles an incoming PUBREL packet and completes the inbound QoS 2 flow.
     *
     * @throws DataTransferException
     */
    public function handlePubRel(Mqtt5Session $session, ClientRuntime $runtime, PubRelPacket $packet): void
    {
        $repository = $this->context->getRepository();
        $pending    = $repository->getPendingIncoming($packet->packetId);
        $reasonCode = $pending instanceof PendingIncomingPublish
            ? ReasonCode::SUCCESS
            : ReasonCode::PACKET_IDENTIFIER_NOT_FOUND;

        $encoded = $this->gateway->encodeOutboundPacket($session, new PubCompPacket($packet->packetId, $reasonCode));

        if ($pending instanceof PendingIncomingPublish) {
            if (!$pending->isExpiredAt($runtime->currentDateTimeImmutable())) {
                $this->deliverIncomingMessage($runtime, $pending->message, $pending->matchingSubscriptions);
            }

            $repository->removePendingIncoming($packet->packetId);
        }

        $runtime->writeToSocket($encoded);
    }

    /**
     * Delivers a received message to matching subscriptions and message received hooks.
     *
     * @param SubscriptionRecord[]|null $matching
     */
    public function deliverIncomingMessage(
        ClientRuntime $runtime,
        ReceivedMessage $message,
        ?array $matching = null,
        ?Mqtt5Session $session = null,
    ): void
    {
        $seenFilters = [];
        $registry    = $runtime->getSubscriptionRegistry();
        $matching  ??= $this->subscriptions->matchingSubscriptionsForMessage($message, $session, $runtime);

        foreach ($matching as $subscriber) {
            $filter = $subscriber->topicFilter;

            if (isset($seenFilters[$filter])) {
                continue;
            }

            $seenFilters[$filter] = true;

            $callback = $registry->getCallback($filter);

            if ($callback === null) {
                continue;
            }

            $context = $this->buildMessageContext($message, $subscriber);

            try {
                call_user_func(
                    $callback,
                    $message->topic,
                    $message->payload,
                    $message->retain,
                    $subscriber->getMatchedWildcards($message->topic),
                    $context
                );
            } catch (\Throwable) {
                // Subscriber exceptions must not prevent acknowledgement of an incoming publish.
            }
        }

        if (($client = $runtime->getClient()) !== null) {
            $hookContext = new MessageContext(
                message: $message,
                subscriptionIdentifiers: $message->properties->subscriptionIdentifiers,
                matchedWildcards: [],
                topicFilter: null,
                deliveredRetained: $message->retain
            );

            $runtime->getHooks()->runMessageReceivedEventHandlers(
                client: $client,
                topic: $message->topic,
                message: $message->payload,
                qualityOfService: $message->qualityOfService,
                retained: $message->retain,
                context: $hookContext
            );
        }
    }

    /**
     * Builds the typed delivery context for one matching subscription.
     *
     * Subscription identifiers are attributed to a delivery only when the subscription has
     * an identifier and the PUBLISH either carries that identifier or carries none. This
     * prevents identifiers belonging to overlapping subscriptions from being misattributed.
     */
    public function buildMessageContext(ReceivedMessage $message, SubscriptionRecord $subscription): MessageContext
    {
        $subscriptionIdentifier = $subscription->subscriptionIdentifier;
        $wireIdentifiers        = $message->properties->subscriptionIdentifiers;
        $identifiers            = [];

        if ($subscriptionIdentifier !== null
            && ($wireIdentifiers === [] || in_array($subscriptionIdentifier, $wireIdentifiers, true))
        ) {
            $identifiers = [$subscriptionIdentifier];
        }

        $retainAsPublished = $subscription->retainAsPublished;

        return new MessageContext(
            message: $message,
            subscriptionIdentifiers: $identifiers,
            matchedWildcards: $subscription->getMatchedWildcards($message->topic),
            topicFilter: $subscription->topicFilter,
            deliveredRetained: $message->retain && !$retainAsPublished,
            retainAsPublished: $retainAsPublished,
            retainHandling: $subscription->retainHandling,
            subscriptionIdentifier: $subscriptionIdentifier
        );
    }

    /**
     * Builds the public acknowledgement result from an acknowledgement packet.
     */
    public function buildAcknowledgementResult(AcknowledgementPacket $packet): AcknowledgementResult
    {
        return new AcknowledgementResult(
            reasonCode: $packet->reasonCode,
            reasonString: $packet->reasonString,
            userProperties: $packet->userProperties,
            packetId: $packet->packetId
        );
    }

    /**
     * Processes all complete packets in the runtime receive buffer.
     *
     * @throws DataTransferException
     * @throws ProtocolViolationException
     */
    public function processBuffer(Mqtt5Session $session, ClientRuntime $runtime): void
    {
        $maximumInboundPacketSize = $this->gateway->maximumInboundPacketSize($runtime);

        while (true) {
            $packet        = null;
            $requiredBytes = -1;
            $buffer        = $runtime->getReceiveBuffer()->raw();
            $offset        = $runtime->getReceiveBuffer()->offset();

            $decoded = $this->context->codec->tryDecode($buffer, $packet, $requiredBytes, $offset);

            $this->gateway->assertInboundPacketSizeWithinLimit($requiredBytes, $maximumInboundPacketSize, $session, $runtime);

            if (!$decoded) {
                return;
            }

            $runtime->getReceiveBuffer()->consume($requiredBytes);

            /** @var Packet $packet */
            $session = $this->context->getSession($session);
            $this->handleConnectedPacket($session, $runtime, $packet);
        }
    }

    /**
     * Enforces the negotiated Request Problem Information flag on inbound packets.
     *
     * @throws ProtocolViolationException
     */
    public function assertProblemInformationAllowed(
        Mqtt5Session $session,
        ClientRuntime $runtime,
        Packet $packet,
    ): void
    {
        if ($this->context->connectOptions?->requestProblemInformation !== false) {
            return;
        }

        $hasForbiddenProperties = false;

        if ($packet instanceof AcknowledgementPacket
            || $packet instanceof SubAckPacket
            || $packet instanceof UnsubAckPacket
            || $packet instanceof AuthPacket
        ) {
            $hasForbiddenProperties = $packet->reasonString !== null || $packet->userProperties !== [];
        }

        if ($hasForbiddenProperties) {
            $this->gateway->failWithDisconnect(
                session: $session,
                runtime: $runtime,
                reasonCode: ReasonCode::PROTOCOL_ERROR,
                message: 'The broker sent Reason String or User Properties although Request Problem Information was zero.'
            );
        }
    }
}
