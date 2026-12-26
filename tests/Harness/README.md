# MQTT 5 Test Harness

Deterministic test infrastructure for MQTT 5 protocol tests. Nothing in this directory uses the
production packet codec, the network, or real wall-clock sleeps.

## Components

| Class | Purpose |
| --- | --- |
| `Mqtt5Wire` | Independent MQTT 5 wire encoders/decoders and packet splitter. Use it for golden vectors, scripted peer responses and raw broker tests. |
| `ScriptedPeer` | In-memory broker peer. Consumes client packets and responds from configurable defaults or per-packet handlers. |
| `FakePeerTransport` | `Contracts\Transport` implementation backed by `ScriptedPeer`. Supports fragmentation, coalescing, failed connects and deterministic EOF. |
| `BrokerConnection` | Raw-socket MQTT 5 client for broker feature tests in `tests/Feature/Mqtt5`. |
| `Tests\Fakes\FakeClock` | Controllable `Contracts\Clock` with `advance()`, `advanceMilliseconds()`, `advanceMicroseconds()`, `setNow()` and recorded `sleeps`. |

## Basic usage

```php
use Tests\Fakes\FakeClock;
use Tests\Harness\FakePeerTransport;
use Tests\Harness\Mqtt5Wire;
use Tests\Harness\ScriptedPeer;

$peer = new ScriptedPeer();
$peer->connackSessionPresent = false;
$peer->connackProperties = [
    'receiveMaximum'    => 10,
    'topicAliasMaximum' => 4,
    'maximumPacketSize' => 65535,
];

$transport = new FakePeerTransport($peer);
$clock     = new FakeClock(1_700_000_000.0);

// Inject $transport and $clock into Mqtt5Client (or ClientRuntime).
// The client writes a CONNECT; the peer answers with the configured CONNACK.
$transport->connect($settings);
$transport->write(Mqtt5Wire::connect('client-id'));
$connack = Mqtt5Wire::decodeConnack($transport->read(8192));
```

## Scripted responses

Default responses are controlled through public properties:

```php
$peer->connackReasonCode = 0x87;            // error CONNACK, closes the connection by default
$peer->publishAckReasonCode = 0x10;         // PUBACK "No matching subscribers"
$peer->publishReceiptReasonCode = 0x92;     // PUBREC "Packet Identifier not found"
$peer->subscribeReasonCodes = [0x01, 0x87]; // per-filter SUBACK reason codes
$peer->unsubscribeReasonCodes = [0x11];     // per-filter UNSUBACK reason codes
$peer->autoAckPublish = false;              // send acknowledgements manually
$peer->autoConnack = false;                 // script AUTH before CONNACK yourself
```

Per-packet handlers run before the default response. Returning `false` suppresses the default:

```php
$peer->on(Mqtt5Wire::CONNECT, function ($packet, ScriptedPeer $peer): bool {
    $peer->sendAuth(0x18, ['authenticationMethod' => 'TEST', 'authenticationData' => 'challenge']);

    return false;
});

$peer->on(Mqtt5Wire::PUBLISH, function ($packet, ScriptedPeer $peer): bool {
    $peer->sendDisconnect(0x8E, ['serverReference' => 'other:1883']);

    return false;
});
```

Server-initiated packets can also be queued directly: `sendConnack()`, `sendPublish()`,
`sendPublishWithAlias()`, `sendPubAck()`, `sendPubRec()`, `sendPubRel()`, `sendPubComp()`,
`sendSubAck()`, `sendUnsubAck()`, `sendPingResp()`, `sendDisconnect()`, `sendAuth()`.

## Fragmentation and coalescing

```php
// Deliver the next response in 1, 2 and 1 byte chunks.
$transport->queueReadChunks(1, 2, 1);

// Or cap every read at one byte.
$transport->setMaxReadSize(1);

// Multiple queued responses are coalesced into a single read by default.
$peer->sendPingResp();
$peer->sendPingResp();
$buffer = $transport->read(8192); // contains both PINGRESP packets
```

Client writes are reassembled before dispatch, so tests can write a CONNECT packet one byte at a time.

## Reconnects and connection drops

```php
$peer->failNextConnects(2); // next two connect() calls throw ConnectingToBrokerFailedException

$peer->onConnection(1, static function (ScriptedPeer $peer): void {
    $peer->connackSessionPresent = false;
});
$peer->onConnection(2, static function (ScriptedPeer $peer): void {
    $peer->connackSessionPresent = true;
});

$peer->dropConnectionAfter(3); // drop the connection after three client packets
$peer->dropConnection();       // drop immediately
```

Connection-scoped state (topic aliases, inbound/outbound buffers, packet counters) is reset on every
new connection. `connectionCount()` reports how many connections were opened.

## Topic aliases

Client-to-server aliases are tracked automatically while decoding PUBLISH packets:

```php
$transport->write(Mqtt5Wire::publish('sensor/temp', '21.5', properties: ['topicAlias' => 1]));
$transport->write(Mqtt5Wire::publish('', '22.0', properties: ['topicAlias' => 1]));

$publishes = $peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);
$publishes[1]->decoded['resolvedTopic']; // 'sensor/temp'
$peer->resolveClientTopicAlias(1);       // 'sensor/temp'
```

Server-to-client aliases can be scripted with `sendPublishWithAlias()`; the topic is sent on first use
and an empty topic name on subsequent publishes.

## Inspecting received packets

```php
$peer->receivedPackets();                 // ReceivedPacket[]
$peer->receivedTypes();                   // int[]
$peer->receivedPacketsOfType(Mqtt5Wire::PUBLISH);
$peer->lastReceivedPacket(Mqtt5Wire::SUBSCRIBE);
$peer->sentPackets();                     // [['type' => int, 'raw' => string], ...]
$peer->clearReceivedPackets();
```

Each `ReceivedPacket` exposes `type`, `flags`, `body`, `raw`, `connectionIndex` and `decoded` (the
result of the matching `Mqtt5Wire::decode*()` call).

## Time

`FakeClock` never sleeps for real. Use `advance()`, `advanceMilliseconds()` or `advanceMicroseconds()`
to move time for retry, keep-alive, message-expiry and will-delay tests, and inspect `$clock->sleeps` or
`$clock->totalSleptMicroseconds()` to assert requested delays.
