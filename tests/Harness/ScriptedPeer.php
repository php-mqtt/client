<?php

declare(strict_types=1);

namespace Tests\Harness;

/**
 * A scripted, in-memory MQTT 5 broker peer for deterministic protocol tests.
 *
 * The peer consumes complete packets written by a client through a
 * {@see FakePeerTransport} and responds according to configurable defaults or
 * per-packet handlers. It can simulate CONNACK capabilities, negative
 * acknowledgements, AUTH and DISCONNECT packets, topic aliases, connection
 * drops and reconnects without any real network or wall-clock time.
 *
 * @package Tests\Harness
 */
final class ScriptedPeer // NOSONAR
{
    public bool $autoConnack = true;
    public bool $connackSessionPresent = false;
    public int $connackReasonCode = 0;

    /** @var array<string, mixed> */
    public array $connackProperties = [];

    public bool $closeAfterErrorConnack = true;

    public bool $autoAckPublish = true;
    public int $publishAckReasonCode = 0;

    /** @var array<string, mixed> */
    public array $publishAckProperties = [];

    public int $publishReceiptReasonCode = 0;

    /** @var array<string, mixed> */
    public array $publishReceiptProperties = [];

    public int $publishCompleteReasonCode = 0;

    /** @var array<string, mixed> */
    public array $publishCompleteProperties = [];

    public bool $autoAckSubscribe = true;

    /** @var int[]|null */
    public ?array $subscribeReasonCodes = null;

    /** @var array<string, mixed> */
    public array $subackProperties = [];

    public bool $autoAckUnsubscribe = true;

    /** @var int[]|null */
    public ?array $unsubscribeReasonCodes = null;

    /** @var array<string, mixed> */
    public array $unsubackProperties = [];

    public bool $autoPingResponse = true;
    public bool $closeOnDisconnect = true;

    private int $failNextConnects = 0;
    private ?int $dropConnectionAfterPackets = null;
    private int $packetsOnCurrentConnection = 0;
    private int $connectionCount = 0;
    private bool $connectionOpen = false;
    private string $inboundBuffer = '';
    private string $outboundBuffer = '';
    private int $nextServerPacketId = 1;
    private ?FakePeerTransport $transport = null;

    /** @var ReceivedPacket[] */
    private array $receivedPackets = [];

    /** @var array<int, array<int, callable>> */
    private array $packetHandlers = [];

    /** @var array<int, callable> */
    private array $connectionHandlers = [];

    /** @var array<int, int> */
    private array $clientTopicAliases = [];

    /** @var array<int, string> */
    private array $serverTopicAliases = [];

    /** @var array<int, array{type: int, raw: string}> */
    private array $sentPackets = [];

    /**
     * Links the peer to the client-side transport that feeds it.
     */
    public function attachTransport(FakePeerTransport $transport): void
    {
        $this->transport = $transport;
    }

    /**
     * Makes the next N connection attempts fail before a connection is opened.
     */
    public function failNextConnects(int $count): void
    {
        $this->failNextConnects = $count;
    }

    /**
     * Registers a handler for packets of the given control packet type.
     *
     * Handlers run before the default automatic response. Returning false from a
     * handler suppresses the default response for that packet.
     *
     * @param callable(ReceivedPacket, ScriptedPeer): (bool|void) $handler
     */
    public function on(int $type, callable $handler): void
    {
        $this->packetHandlers[$type][] = $handler;
    }

    /**
     * Registers a callback invoked when the given connection (1-based) is opened.
     *
     * @param callable(ScriptedPeer, int): void $handler
     */
    public function onConnection(int $connectionIndex, callable $handler): void
    {
        $this->connectionHandlers[$connectionIndex] = $handler;
    }

    /**
     * Drops the connection from the peer side after the given number of packets per connection.
     */
    public function dropConnectionAfter(?int $packetCount): void
    {
        $this->dropConnectionAfterPackets = $packetCount;
    }

    /**
     * Opens a new connection from the peer side and resets connection-scoped state.
     */
    public function openConnection(): int
    {
        $this->connectionCount++;
        $this->connectionOpen          = true;
        $this->inboundBuffer           = '';
        $this->outboundBuffer          = '';
        $this->packetsOnCurrentConnection = 0;
        $this->clientTopicAliases      = [];
        $this->serverTopicAliases      = [];
        $this->nextServerPacketId      = 1;

        $index = $this->connectionCount;

        if (isset($this->connectionHandlers[$index])) {
            ($this->connectionHandlers[$index])($this, $index);
        }

        return $index;
    }

    /**
     * Closes the current connection from the peer side.
     */
    public function closeConnection(bool $discardOutbound = false): void
    {
        $this->connectionOpen = false;

        if ($discardOutbound) {
            $this->inboundBuffer  = '';
            $this->outboundBuffer = '';
        }
    }

    /**
     * Consumes bytes written by the client and dispatches all complete packets.
     */
    public function writeFromClient(string $data): void
    {
        if (!$this->connectionOpen) {
            return;
        }

        $this->inboundBuffer .= $data;

        $result = Mqtt5Wire::parsePackets($this->inboundBuffer);

        $this->inboundBuffer = $result['remainder'];

        foreach ($result['packets'] as $packet) {
            $this->dispatch($packet);
        }
    }

    /**
     * Reads up to the given number of response bytes for delivery to the client.
     */
    public function readOutbound(int $maxBytes): string
    {
        if ($maxBytes <= 0 || $this->outboundBuffer === '') {
            return '';
        }

        $data                 = substr($this->outboundBuffer, 0, $maxBytes);
        $this->outboundBuffer = substr($this->outboundBuffer, $maxBytes);

        return $data;
    }

    /**
     * Returns the number of response bytes waiting to be read by the client.
     */
    public function outboundLength(): int
    {
        return strlen($this->outboundBuffer);
    }

    /**
     * Returns all packets received from the client so far, across connections.
     *
     * @return ReceivedPacket[]
     */
    public function receivedPackets(): array
    {
        return $this->receivedPackets;
    }

    /**
     * Returns the control packet types received from the client so far.
     *
     * @return int[]
     */
    public function receivedTypes(): array
    {
        return array_map(static fn (ReceivedPacket $packet): int => $packet->type, $this->receivedPackets);
    }

    /**
     * Returns all received packets of the given control packet type.
     *
     * @return ReceivedPacket[]
     */
    public function receivedPacketsOfType(int $type): array
    {
        return array_values(array_filter(
            $this->receivedPackets,
            static fn (ReceivedPacket $packet): bool => $packet->type === $type
        ));
    }

    /**
     * Returns the most recently received packet, optionally of a given type.
     */
    public function lastReceivedPacket(?int $type = null): ?ReceivedPacket
    {
        for ($i = count($this->receivedPackets) - 1; $i >= 0; $i--) {
            $packet = $this->receivedPackets[$i];

            if ($type === null || $packet->type === $type) {
                return $packet;
            }
        }

        return null;
    }

    /**
     * Clears the recorded received packets without touching connection state.
     */
    public function clearReceivedPackets(): void
    {
        $this->receivedPackets = [];
    }

    /**
     * Returns all packets sent by the peer so far.
     *
     * @return array<int, array{type: int, raw: string}>
     */
    public function sentPackets(): array
    {
        return $this->sentPackets;
    }

    /**
     * Returns the control packet types sent by the peer so far.
     *
     * @return int[]
     */
    public function sentTypes(): array
    {
        return array_map(static fn (array $packet): int => $packet['type'], $this->sentPackets);
    }

    /**
     * Returns the number of connections opened so far.
     */
    public function connectionCount(): int
    {
        return $this->connectionCount;
    }

    /**
     * Determines whether the peer currently considers the connection open.
     */
    public function isConnectionOpen(): bool
    {
        return $this->connectionOpen;
    }

    /**
     * Returns the topic aliases currently mapped for client-to-server publishes.
     *
     * @return array<int, int>
     */
    public function clientTopicAliases(): array
    {
        return $this->clientTopicAliases;
    }

    /**
     * Resolves a client topic alias to the topic established on this connection.
     */
    public function resolveClientTopicAlias(int $alias): ?string
    {
        return $this->clientTopicAliases[$alias] ?? null;
    }

    /**
     * Returns the topic aliases currently mapped for server-to-client publishes.
     *
     * @return array<int, string>
     */
    public function serverTopicAliases(): array
    {
        return $this->serverTopicAliases;
    }

    /**
     * Determines whether the next connection attempt should fail.
     */
    public function shouldFailConnect(): bool
    {
        if ($this->failNextConnects <= 0) {
            return false;
        }

        $this->failNextConnects--;

        return true;
    }

    /**
     * Sends a CONNACK packet to the client.
     *
     * @param array<string, mixed> $properties
     */
    public function sendConnack(bool $sessionPresent = false, int $reasonCode = 0, array $properties = []): void
    {
        $this->enqueue(Mqtt5Wire::CONNACK, Mqtt5Wire::connack($sessionPresent, $reasonCode, $properties));
    }

    /**
     * Sends a PUBLISH packet to the client.
     *
     * @param array<string, mixed> $properties
     */
    public function sendPublish(
        string $topic,
        string $payload,
        int $qos = 0,
        bool $retain = false,
        bool $dup = false,
        ?int $packetId = null,
        array $properties = [],
    ): void {
        if ($qos > 0 && $packetId === null) {
            $packetId = $this->nextServerPacketId++;
        }

        $this->enqueue(
            Mqtt5Wire::PUBLISH,
            Mqtt5Wire::publish($topic, $payload, $qos, $retain, $dup, $packetId, $properties)
        );
    }

    /**
     * Sends a PUBLISH packet using a server-to-client topic alias.
     *
     * The first publish for an alias carries the topic; subsequent publishes for
     * the same alias send an empty topic name.
     *
     * @param array<string, mixed> $properties
     */
    public function sendPublishWithAlias(
        int $alias,
        string $topic,
        string $payload,
        int $qos = 0,
        bool $retain = false,
        ?int $packetId = null,
        array $properties = [],
    ): void {
        $properties['topicAlias'] = $alias;

        if (!isset($this->serverTopicAliases[$alias]) || $this->serverTopicAliases[$alias] !== $topic) {
            $this->serverTopicAliases[$alias] = $topic;
            $this->sendPublish($topic, $payload, $qos, $retain, false, $packetId, $properties);

            return;
        }

        $this->sendPublish('', $payload, $qos, $retain, false, $packetId, $properties);
    }

    /**
     * Sends a PUBACK packet to the client.
     *
     * @param array<string, mixed> $properties
     */
    public function sendPubAck(int $packetId, int $reasonCode = 0, array $properties = []): void
    {
        $this->enqueue(Mqtt5Wire::PUBACK, Mqtt5Wire::puback($packetId, $reasonCode, $properties));
    }

    /**
     * Sends a PUBREC packet to the client.
     *
     * @param array<string, mixed> $properties
     */
    public function sendPubRec(int $packetId, int $reasonCode = 0, array $properties = []): void
    {
        $this->enqueue(Mqtt5Wire::PUBREC, Mqtt5Wire::pubrec($packetId, $reasonCode, $properties));
    }

    /**
     * Sends a PUBREL packet to the client.
     *
     * @param array<string, mixed> $properties
     */
    public function sendPubRel(int $packetId, int $reasonCode = 0, array $properties = []): void
    {
        $this->enqueue(Mqtt5Wire::PUBREL, Mqtt5Wire::pubrel($packetId, $reasonCode, $properties));
    }

    /**
     * Sends a PUBCOMP packet to the client.
     *
     * @param array<string, mixed> $properties
     */
    public function sendPubComp(int $packetId, int $reasonCode = 0, array $properties = []): void
    {
        $this->enqueue(Mqtt5Wire::PUBCOMP, Mqtt5Wire::pubcomp($packetId, $reasonCode, $properties));
    }

    /**
     * Sends a SUBACK packet to the client.
     *
     * @param int[]                $reasonCodes
     * @param array<string, mixed> $properties
     */
    public function sendSubAck(int $packetId, array $reasonCodes, array $properties = []): void
    {
        $this->enqueue(Mqtt5Wire::SUBACK, Mqtt5Wire::suback($packetId, $reasonCodes, $properties));
    }

    /**
     * Sends an UNSUBACK packet to the client.
     *
     * @param int[]                $reasonCodes
     * @param array<string, mixed> $properties
     */
    public function sendUnsubAck(int $packetId, array $reasonCodes, array $properties = []): void
    {
        $this->enqueue(Mqtt5Wire::UNSUBACK, Mqtt5Wire::unsuback($packetId, $reasonCodes, $properties));
    }

    /**
     * Sends a PINGRESP packet to the client.
     */
    public function sendPingResp(): void
    {
        $this->enqueue(Mqtt5Wire::PINGRESP, Mqtt5Wire::pingresp());
    }

    /**
     * Sends a server-initiated DISCONNECT packet and optionally closes the connection.
     *
     * @param array<string, mixed> $properties
     */
    public function sendDisconnect(int $reasonCode = 0, array $properties = [], bool $close = true): void
    {
        $this->enqueue(Mqtt5Wire::DISCONNECT, Mqtt5Wire::disconnect($reasonCode, $properties));

        if ($close) {
            $this->closeFromPeer();
        }
    }

    /**
     * Sends an AUTH packet to the client.
     *
     * @param array<string, mixed> $properties
     */
    public function sendAuth(int $reasonCode = 0, array $properties = []): void
    {
        $this->enqueue(Mqtt5Wire::AUTH, Mqtt5Wire::auth($reasonCode, $properties));
    }

    /**
     * Queues raw bytes for delivery to the client without recording a logical packet.
     */
    public function sendRaw(string $bytes): void
    {
        $this->outboundBuffer .= $bytes;
    }

    /**
     * Closes the connection from the peer side, keeping already queued bytes readable.
     */
    public function closeFromPeer(): void
    {
        $this->connectionOpen = false;

        if ($this->transport !== null) {
            $this->transport->closeFromPeer();
        }
    }

    /**
     * Drops the connection abruptly from the peer side.
     */
    public function dropConnection(): void
    {
        $this->closeFromPeer();
    }

    /**
     * Records and queues a packet sent to the client.
     */
    private function enqueue(int $type, string $raw): void
    {
        $this->outboundBuffer .= $raw;
        $this->sentPackets[]   = ['type' => $type, 'raw' => $raw];
    }

    /**
     * Dispatches one complete client packet to handlers and default responses.
     *
     * @param array{type: int, flags: int, body: string, raw: string, remainingLength: int} $packet
     */
    private function dispatch(array $packet): void
    {
        $this->packetsOnCurrentConnection++;

        $received = new ReceivedPacket(
            $packet['type'],
            $packet['flags'],
            $packet['body'],
            $packet['raw'],
            $this->connectionCount,
            $this->decodeForPeer($packet)
        );

        $this->receivedPackets[] = $received;

        $suppressDefault = false;

        foreach ($this->packetHandlers[$packet['type']] ?? [] as $handler) {
            if ($handler($received, $this) === false) {
                $suppressDefault = true;
            }
        }

        if (!$suppressDefault) {
            $this->applyDefaultResponse($received);
        }

        if ($this->dropConnectionAfterPackets !== null
            && $this->packetsOnCurrentConnection >= $this->dropConnectionAfterPackets
        ) {
            $this->dropConnection();
        }
    }

    /**
     * Decodes a client packet and updates connection-scoped alias state.
     *
     * @param array{type: int, flags: int, body: string, raw: string, remainingLength: int} $packet
     * @return array<string, mixed>
     */
    private function decodeForPeer(array $packet): array
    {
        switch ($packet['type']) {
            case Mqtt5Wire::CONNECT:
                return Mqtt5Wire::decodeConnect($packet['raw']);
            case Mqtt5Wire::PUBLISH:
                $decoded = Mqtt5Wire::decodePublish($packet['raw']);
                $alias   = $decoded['properties']['topicAlias'] ?? null;

                if ($alias !== null) {
                    if ($decoded['topic'] !== '') {
                        $this->clientTopicAliases[$alias] = $decoded['topic'];
                    } else {
                        $decoded['resolvedTopic'] = $this->clientTopicAliases[$alias] ?? null;
                    }
                }

                return $decoded;
            case Mqtt5Wire::PUBACK:
            case Mqtt5Wire::PUBREC:
            case Mqtt5Wire::PUBREL:
            case Mqtt5Wire::PUBCOMP:
                return Mqtt5Wire::decodeAck($packet['raw']);
            case Mqtt5Wire::SUBSCRIBE:
                return Mqtt5Wire::decodeSubscribe($packet['raw']);
            case Mqtt5Wire::UNSUBSCRIBE:
                return Mqtt5Wire::decodeUnsubscribe($packet['raw']);
            case Mqtt5Wire::DISCONNECT:
                return Mqtt5Wire::decodeDisconnect($packet['raw']);
            case Mqtt5Wire::AUTH:
                return Mqtt5Wire::decodeAuth($packet['raw']);
            default:
                return [];
        }
    }

    /**
     * Applies the default automatic response for a received client packet.
     */
    private function applyDefaultResponse(ReceivedPacket $packet): void // NOSONAR
    {
        switch ($packet->type) {
            case Mqtt5Wire::CONNECT:
                if (!$this->autoConnack) {
                    return;
                }

                $this->sendConnack($this->connackSessionPresent, $this->connackReasonCode, $this->connackProperties);

                if ($this->connackReasonCode >= 0x80 && $this->closeAfterErrorConnack) {
                    $this->closeFromPeer();
                }

                return;

            case Mqtt5Wire::PUBLISH:
                if (!$this->autoAckPublish) {
                    return;
                }

                $qos      = $packet->decoded['qos'] ?? 0;
                $packetId = $packet->decoded['packetId'] ?? null;

                if ($qos === 1 && $packetId !== null) {
                    $this->sendPubAck($packetId, $this->publishAckReasonCode, $this->publishAckProperties);
                } elseif ($qos === 2 && $packetId !== null) {
                    $this->sendPubRec($packetId, $this->publishReceiptReasonCode, $this->publishReceiptProperties);
                }

                return;

            case Mqtt5Wire::PUBREL:
                if ($this->autoAckPublish && isset($packet->decoded['packetId'])) {
                    $this->sendPubComp(
                        $packet->decoded['packetId'],
                        $this->publishCompleteReasonCode,
                        $this->publishCompleteProperties
                    );
                }

                return;

            case Mqtt5Wire::SUBSCRIBE:
                if (!$this->autoAckSubscribe || !isset($packet->decoded['packetId'])) {
                    return;
                }

                $reasonCodes = $this->subscribeReasonCodes;

                if ($reasonCodes === null) {
                    $reasonCodes = [];

                    foreach ($packet->decoded['subscriptions'] as $subscription) {
                        $reasonCodes[] = $subscription['qos'];
                    }
                }

                $this->sendSubAck($packet->decoded['packetId'], $reasonCodes, $this->subackProperties);

                return;

            case Mqtt5Wire::UNSUBSCRIBE:
                if (!$this->autoAckUnsubscribe || !isset($packet->decoded['packetId'])) {
                    return;
                }

                $reasonCodes = $this->unsubscribeReasonCodes
                    ?? array_fill(0, count($packet->decoded['filters']), 0x00);

                $this->sendUnsubAck($packet->decoded['packetId'], $reasonCodes, $this->unsubackProperties);

                return;

            case Mqtt5Wire::PINGREQ:
                if ($this->autoPingResponse) {
                    $this->sendPingResp();
                }

                return;

            case Mqtt5Wire::DISCONNECT:
                if ($this->closeOnDisconnect) {
                    $this->closeConnection(true);
                    $this->closeFromPeer();
                }

                return;

            case Mqtt5Wire::PUBACK:
            case Mqtt5Wire::PUBREC:
            case Mqtt5Wire::PUBCOMP:
            case Mqtt5Wire::SUBACK:
            case Mqtt5Wire::UNSUBACK:
            case Mqtt5Wire::PINGRESP:
            case Mqtt5Wire::AUTH:
                return;

            default:
                throw new \LogicException(sprintf(
                    'Unsupported packet type [%d] for automatic response.',
                    $packet->type
                ));
        }
    }
}
