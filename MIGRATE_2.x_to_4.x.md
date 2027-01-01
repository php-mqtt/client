# Migrating from `php-mqtt/client` 2.x or 3.x to 4.x

Version 4 keeps the MQTT 3 and MQTT 5 clients and their protocol behavior, but replaces host/port and
TLS configuration on `ConnectionSettings` with an immutable `Endpoint` value object, adds a transport
factory seam, and redesigns the durable repository contract. Version 4 also introduces the first
released form of the WebSocket transport (including secure WebSockets) and HTTP `CONNECT` proxy support,
which were present only on unreleased 3.x development branches.

This is the single migration guide for both older major versions:

| Current version | Follow |
| --- | --- |
| 2.x | [2.x to 3.x](#migrating-from-2x-to-3x) first, then [3.x to 4.x](#migrating-from-3x-to-4x) |
| 3.0.x | [3.x to 4.x](#migrating-from-3x-to-4x) |
| Unreleased 3.x master (after `v3.0.2`) | [3.x to 4.x](#migrating-from-3x-to-4x), especially [WebSocket and proxy](#websocket-and-proxy) |

The package requires PHP 8.3 or higher in all supported versions of this guide.

## Quick checklist for 3.x users

1. Replace `new Mqtt3Client($host, $port, ...)` and `new Mqtt5Client($host, $port, ...)` with an
   `Endpoint`, for example `Endpoint::createTcp($host, $port)` or `Endpoint::createTls(...)`.
2. Move every TLS setting from `ConnectionSettings` to `TlsSettings` attached to a `tls` or `wss`
   `Endpoint`. Remove `setUseTls()` and all `setTls*()` calls.
3. If you injected `StreamTransport`/`WebSocketTransport` or a `TransportFactory`, update constructors
   to take `(Endpoint, LoggerInterface, Clock)` and update the factory method to `create(...)`.
4. If you use a custom `Repository`, rewrite it for the immutable `Persistence` records and atomic
   transition contract described in [Repositories](#repositories-and-durable-session-state).
5. If you tracked unreleased 3.x master, replace `createWithWebSockets()` with a `ws`/`wss` `Endpoint`.
   `ConnectionSettings::setProxy()` is unchanged.
6. Run `php tools/migrate-to-v4.php --write --endpoint <paths>` where deterministic rewrites are safe,
   then review the remaining checklist manually. Do not try to auto-migrate persistence or server
   redirect handling; neither has a lossless automated migration.

## Migrating from 2.x to 3.x

The v3 changes below remain necessary before applying the v4 changes. For an existing MQTT 3
application on 2.x, the v3 code changes are the class rename, native enums, `MessageType` changes and
QoS constant extraction; MQTT 3 wire behavior is otherwise compatible with the previous implementation.
Version 3 also added the separate `Mqtt5Client`.

| 2.x | 3.x (and still 4.x) |
| --- | --- |
| `PhpMqtt\Client\MqttClient` | `PhpMqtt\Client\Mqtt3Client` |
| `PhpMqtt\Client\Contracts\MqttClient` | Unchanged name; shared by both protocol clients |
| `MqttClient::MQTT_3_1` / `MqttClient::MQTT_3_1_1` string constants | `Mqtt3ProtocolVersion::MQTT_3_1` / `Mqtt3ProtocolVersion::MQTT_3_1_1` enum cases |
| `MessageType::PUBLISH()` and `$type->equals(...)` | `MessageType::PUBLISH` and `$type === ...` |
| `myclabs/php-enum` dependency | Removed; enums are native PHP enums |
| `MqttClient::QOS_AT_MOST_ONCE` / `QOS_AT_LEAST_ONCE` / `QOS_EXACTLY_ONCE` | `QualityOfService::AT_MOST_ONCE` / `AT_LEAST_ONCE` / `EXACTLY_ONCE` |
| `MqttClient::SOCKET_READ_BUFFER_SIZE` | Removed |
| PHP 8.1/8.2 | Requires PHP 8.3 or higher |
| Default TLS crypto method included older TLS versions | TLS 1.2 or TLS 1.3 by default; configure `TlsSettings::$cryptoMethod` in v4 if older versions are required |

Before (2.x):

```php
<?php

use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\MqttClient;

$mqtt = new MqttClient($server, $port, $clientId, MqttClient::MQTT_3_1_1);

if ($message->getType()->equals(MessageType::PUBLISH())) {
    // handle publish
}
```

After (3.x, before the v4 endpoint changes):

```php
<?php

use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;

$mqtt = new Mqtt3Client($server, $port, $clientId, Mqtt3ProtocolVersion::MQTT_3_1_1);

if ($message->getType() === MessageType::PUBLISH) {
    // handle publish
}
```

Additional v3 changes to account for:

- No compatibility alias for the old `MqttClient` class is provided. The shared
  `Contracts\MqttClient` contract keeps its name. Type-hint the contract when only common client
  operations and hooks are needed, or the concrete client when protocol-specific methods are needed.
- `Contracts\MqttClient` adds connected event handler methods and uses `static` return types for fluent
  hook registration. Custom implementations must match the current interface.
- `MessageType` is now a native backed enum covering all MQTT 3 and MQTT 5 control packet types. Use
  enum cases and strict comparisons (`===`) instead of method calls and `equals()`.
- QoS constants moved to `PhpMqtt\Client\QualityOfService` and `Mqtt3Client::SOCKET_READ_BUFFER_SIZE`
  was removed.
- MQTT 5 connection options are passed through
  `ConnectionSettings::setMqtt5Options(new Mqtt5ConnectionOptions(...))`. Passing MQTT 5 options to
  `Mqtt3Client` is rejected as invalid configuration.
- Custom `Repository` implementations had to add `getSubscriptions(): array` in v3. That intermediate
  interface no longer exists in v4: implement the redesigned v4 repository contract instead (see
  [Repositories and durable session state](#repositories-and-durable-session-state)).
- MQTT 3 and MQTT 5 use separate client classes and separate protocol version enums
  (`Mqtt3ProtocolVersion` and `Mqtt5ProtocolVersion`). There is no shared public protocol version enum
  and no automatic protocol negotiation.

## Migrating from 3.x to 4.x

### Client construction and named arguments

`Mqtt3Client` and `Mqtt5Client` take an `Endpoint` as their first argument instead of `host` and
`port`. The endpoint is the single source of truth for scheme, host, port, TLS settings and WebSocket
path/headers.

```php
<?php

// 3.x
$mqtt = new \PhpMqtt\Client\Mqtt3Client('broker.example.com', 1883, 'client-id');

// 4.x
$mqtt = new \PhpMqtt\Client\Mqtt3Client(
    endpoint: \PhpMqtt\Client\Endpoint::createTcp('broker.example.com', 1883),
    clientId: 'client-id',
);
```

Named arguments other than `host` and `port` keep their names and types. Existing argument types remain
valid and the relative order of all remaining parameters is unchanged. `host` and `port` are no longer
constructor parameters, so calls using `host:`/`port:` fail with an unknown named parameter error.

| Client | 3.x positional order | 4.x positional order |
| --- | --- | --- |
| `Mqtt3Client` | `host`, `port`, `clientId`, `protocol`, `repository`, `logger`, `transport`, `clock` | `endpoint`, `clientId`, `protocol`, `repository`, `logger`, `transport`, `clock` |
| `Mqtt5Client` | `host`, `port`, `clientId`, `protocol`, `repository`, `logger`, `transport`, `clock`, `driver`, `authenticationHandler` | `endpoint`, `clientId`, `protocol`, `repository`, `logger`, `transport`, `clock`, `driver`, `authenticationHandler` |

Positional calls must be updated because `host` and `port` are replaced by the single `endpoint`
argument. Prefer named arguments for clarity.

The `transport` argument now accepts `Transport|TransportFactory|null`:

- `null` (the default) creates a transport through `DefaultTransportFactory` based on the endpoint
  scheme.
- A `TransportFactory` creates the transport once with the endpoint, wrapped logger and clock.
- A raw `Transport` is used directly for tests or advanced wrapping.
- If an object implements both interfaces, `TransportFactory` takes precedence.

These getters and seams are preserved:

- `getHost()`, `getPort()`, `getClientId()`, `getReceivedBytes()`, `getSentBytes()`, `isConnected()`
  and MQTT 5 `getProtocolVersion()` / `getConnectionInfo()` remain available.
- `getHost()` and `getPort()` now return endpoint values; `getPort()` resolves the scheme default port
  when no explicit port was configured. Both clients and both built-in transports add `getEndpoint()`.
- Logger, `Clock`, `Repository`, hook registration, message processors and the MQTT 5 protocol driver /
  authentication handler injection points remain in place. `Contracts\Transport` and
  `Contracts\MqttClient` method signatures are unchanged in v4.

### Endpoint schemes and TLS

TLS is enabled only by the endpoint scheme (`tls` or `wss`). `ConnectionSettings` no longer has any TLS
setters or getters:

- `setUseTls()`, `shouldUseTls()`, `setTlsVerifyPeer()`, `shouldTlsVerifyPeer()`,
  `setTlsVerifyPeerName()`, `shouldTlsVerifyPeerName()`, `setTlsSelfSignedAllowed()`,
  `isTlsSelfSignedAllowed()`
- `setTlsCertificateAuthorityFile()`, `getTlsCertificateAuthorityFile()`,
  `setTlsCertificateAuthorityPath()`, `getTlsCertificateAuthorityPath()`
- `setTlsClientCertificateFile()`, `getTlsClientCertificateFile()`,
  `setTlsClientCertificateKeyFile()`, `getTlsClientCertificateKeyFile()`,
  `setTlsClientCertificateKeyPassphrase()`, `getTlsClientCertificateKeyPassphrase()`
- `setTlsAlpn()`, `getTlsAlpn()`, `setTlsCryptoMethod()`, `getTlsCryptoMethod()`

Use `TlsSettings` attached to the `Endpoint`:

```php
<?php

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\EndpointScheme;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\TlsSettings;

$mqtt = new Mqtt3Client(
    endpoint: new Endpoint(
        scheme: EndpointScheme::TLS,
        host: 'broker.example.com',
        port: 8883,
        tls: new TlsSettings(
            verifyPeer: true,
            verifyPeerName: true,
            allowSelfSigned: false,
            certificateAuthorityFile: '/path/to/ca.crt',
            clientCertificateFile: '/path/to/client.crt',
            clientCertificateKeyFile: '/path/to/client.key',
            clientCertificateKeyPassphrase: 'secret',
        ),
    ),
    clientId: 'client-id',
);
```

| 3.x (`ConnectionSettings`) | 4.x (`Endpoint` / `TlsSettings`) |
| --- | --- |
| `setUseTls(true)` | `EndpointScheme::TLS` or `EndpointScheme::WSS` |
| `setTlsVerifyPeer(false)` | `new TlsSettings(verifyPeer: false)` |
| `setTlsVerifyPeerName(false)` | `new TlsSettings(verifyPeerName: false)` |
| `setTlsSelfSignedAllowed(true)` | `new TlsSettings(allowSelfSigned: true)` |
| `setTlsCertificateAuthorityFile($f)` | `new TlsSettings(certificateAuthorityFile: $f)` |
| `setTlsCertificateAuthorityPath($d)` | `new TlsSettings(certificateAuthorityPath: $d)` |
| `setTlsClientCertificateFile($f)` | `new TlsSettings(clientCertificateFile: $f)` |
| `setTlsClientCertificateKeyFile($f)` | `new TlsSettings(clientCertificateKeyFile: $f)` |
| `setTlsClientCertificateKeyPassphrase($p)` | `new TlsSettings(clientCertificateKeyPassphrase: $p)` |
| `setTlsAlpn($a)` | `new TlsSettings(alpn: $a)` |
| `setTlsCryptoMethod($m)` | `new TlsSettings(cryptoMethod: $m)` |
| `shouldUseTls()` and other TLS getters | `$endpoint->isTls()`, `$endpoint->getTlsSettings()` |

`Endpoint` supports `tcp` (default port 1883), `tls` (8883), `ws` (80) and `wss` (443). Use
`Endpoint::createTcp()`, `Endpoint::createTls()`, `Endpoint::createWebSocket()` and
`Endpoint::createSecureWebSocket()`, or construct `Endpoint` directly. Structural contradictions (TLS
settings on a plaintext scheme, WebSocket path/headers on a TCP scheme, a key file without a
certificate, a passphrase without a key file, invalid hosts, ports, paths or headers) throw
`InvalidArgumentException` when the endpoint or `TlsSettings` is constructed. Certificate and key file
existence is still checked when `connect()` is called and throws `ConfigurationInvalidException`.

TLS peer verification and SNI use the endpoint host by default. `new TlsSettings(peerName: 'cert.example.com')`
overrides the verification and SNI name independently from the host used to open the connection.
`TlsSettings::shouldVerifyPeer()` preserves the existing rule that a configured CA file or path implies
peer verification.

`ConnectionSettings` keeps its non-TLS settings unchanged: timeouts, keepalive, reconnect policy, last
will, username/password, `setProxy()` and `setMqtt5Options()`.

### WebSocket and proxy

The unreleased `Mqtt3Client::createWithWebSockets()` and `Mqtt5Client::createWithWebSockets()` factories
were removed in favor of endpoint schemes. WebSocket support had not been released in any 3.x release,
so no released 3.x API is removed here.

```php
<?php

// 3.x master (unreleased)
$mqtt = \PhpMqtt\Client\Mqtt3Client::createWithWebSockets(
    host: 'broker.example.com',
    port: 8083,
    clientId: 'client-id',
    path: '/mqtt',
);

// 4.x
$mqtt = new \PhpMqtt\Client\Mqtt3Client(
    endpoint: \PhpMqtt\Client\Endpoint::createWebSocket('broker.example.com', 8083, '/mqtt'),
    clientId: 'client-id',
);
```

`ws` and `wss` default to ports 80 and 443; pass broker-specific ports explicitly (for example 8083 or
9001 for plain WebSocket and 8084 or 9002 for secure WebSocket). For secure WebSocket use
`Endpoint::createSecureWebSocket($host, $port, new TlsSettings(...), '/mqtt')`.

`ConnectionSettings::setProxy(new ProxySettings(...))` and `ProxySettings` are unchanged in v4 and tunnel
all four endpoint schemes. TLS to the proxy itself (HTTPS proxies) remains unsupported. Proxy support
was also unreleased on 3.x master and first ships in v4. When migrating an unreleased 3.x master
application, replace the removed factory with a `ws`/`wss` endpoint and move TLS settings from
`ConnectionSettings` to `TlsSettings`.

Custom `WebSocketTransport` construction now takes an endpoint instead of host/port/path/headers:

```php
<?php

use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Transport\WebSocketTransport;

$transport = new WebSocketTransport(
    endpoint: Endpoint::createWebSocket('broker.example.com', 8083, '/mqtt'),
    logger: $logger,
    clock: $clock,
);
```

### Custom transports and transport factories

`StreamTransport` and `WebSocketTransport` constructors take `(Endpoint, LoggerInterface, Clock)`:

```php
<?php

// 3.x
$transport = new \PhpMqtt\Client\Transport\StreamTransport($host, $port, $logger, $clock);

// 4.x
$transport = new \PhpMqtt\Client\Transport\StreamTransport(
    new \PhpMqtt\Client\Endpoint(scheme: \PhpMqtt\Client\EndpointScheme::TCP, host: $host, port: $port),
    $logger,
    $clock,
);
```

`StreamTransport` requires a `tcp` or `tls` endpoint and `WebSocketTransport` requires a `ws` or `wss`
endpoint; a mismatched scheme throws `InvalidArgumentException`. Each built-in transport exposes
`getEndpoint()`.

Instead of constructing transports directly, most applications should use the endpoint scheme and the
default transport factory. Custom factories implement `Contracts\TransportFactory`:

```php
<?php

use PhpMqtt\Client\Contracts\Clock;
use PhpMqtt\Client\Contracts\Transport;
use PhpMqtt\Client\Contracts\TransportFactory;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Transport\DefaultTransportFactory;
use Psr\Log\LoggerInterface;

final class ApplicationTransportFactory implements TransportFactory
{
    public function create(Endpoint $endpoint, LoggerInterface $logger, Clock $clock): Transport
    {
        return (new DefaultTransportFactory())->create($endpoint, $logger, $clock);
    }
}
```

A factory is called once in the client constructor and the resulting transport instance is reused for
reconnects. If you inject a raw custom `Transport`, the endpoint still supplies host/port metadata for
the client and logger, and `connect(ConnectionSettings)` no longer carries TLS flags, so a custom
transport that needs TLS configuration must accept it in its own constructor.

### Repositories and durable session state

The repository contract was redesigned in v4. This is not automated by the migration script because it
is a semantic API change rather than a rename. Custom repositories must implement the new
`Contracts\Repository` methods using immutable records in `PhpMqtt\Client\Persistence`:

- The old root-level classes `PendingMessage`, `PublishedMessage`, `PendingIncomingPublish`,
  `SubscribeRequest` and `UnsubscribeRequest` were removed. Persistence records are now
  `Persistence\PendingOutgoing`, `Persistence\PendingPublish`, `Persistence\PendingSubscribe`,
  `Persistence\PendingUnsubscribe`, `Persistence\PendingIncomingPublish`, `Persistence\SubscriptionRecord`,
  `Persistence\SessionDescriptor`, `Persistence\SessionMetadata`, `Persistence\UtcTime`,
  `Persistence\OutgoingKind`, `Persistence\OutgoingState` and `Persistence\ProtocolFamily`.
- `Exceptions\PendingMessageAlreadyExistsException` and `Exceptions\PendingMessageNotFoundException` were
  removed. New repository exceptions include `RepositorySessionMismatchException`,
  `RepositorySchemaMismatchException` and `RepositoryLockedException`.
- The repository stores only immutable serializable records. Callbacks, acknowledgement handles,
  hooks, protocol queues, topic aliases and receive credits remain runtime-only. After a process
  restart, re-register subscription callbacks through declarative `subscribe()` calls; duplicate
  deliveries are possible, so callbacks must be idempotent.
- Important method changes:

| 3.x `Repository` method | 4.x replacement |
| --- | --- |
| `reset()` | `reset()` (unchanged name) |
| `newMessageId(): int` | No public method; packet identifiers are allocated atomically by `createPendingPublish()`, `createPendingSubscribe()` and `createPendingUnsubscribe()` |
| `countPendingOutgoingMessages(): int` | `countPendingOutgoing(): int` |
| `getPendingOutgoingMessage(int $id): ?PendingMessage` | `getPendingOutgoing(int $id): ?PendingOutgoing` |
| `getPendingOutgoingMessagesLastSentBefore(?DateTime $date)` | `getPendingOutgoingLastSentBefore(DateTimeImmutable $cutoff)` |
| `addPendingOutgoingMessage(PendingMessage $message)` | `createPending*()` followed by `recordOutgoingTransmission()` before writing the packet |
| `markPendingOutgoingPublishedMessageAsReceived(int $id): bool` | `markOutgoingPublishReceived(int $id, DateTimeImmutable $at): ?PendingPublish` |
| `removePendingOutgoingMessage(int $id): bool` | `removePendingOutgoing(int $id, ?OutgoingKind $kind = null, ?OutgoingState $state = null): ?PendingOutgoing` |
| `countPendingIncomingMessages(): int` | `countPendingIncoming(): int` |
| `getPendingIncomingMessage(int $id): ?PendingMessage` | `getPendingIncoming(int $id): ?PendingIncomingPublish` |
| `addPendingIncomingMessage(PendingMessage $message)` | `insertPendingIncoming(PendingIncomingPublish $incoming): bool` |
| `removePendingIncomingMessage(int $id): bool` | `removePendingIncoming(int $id): ?PendingIncomingPublish` |
| `addSubscription(Subscription $subscription)` | `upsertSubscription(SubscriptionRecord $subscription)` |
| `getSubscriptionsMatchingTopic(string $topic): array` | `getSubscriptions()` and filter records with `SubscriptionRecord::matchesTopic()` |
| `removeSubscription(string $topicFilter): bool` | `removeSubscription(string $topicFilter): bool` (unchanged name) |

- New required lifecycle/transition methods include `initializeSession()`, `getSessionMetadata()`,
  `saveSessionMetadata()`, `discardSessionState()`, `clearPendingIncoming()`, `completeSubscribe()`,
  `completeUnsubscribe()`, `getSubscriptionSourceSequence()`, `setSubscriptionProvisional()` and
  `isSubscriptionProvisional()`. Implementations must make each documented transition atomic and must
  reject a different session descriptor until `reset()` is called.
- `MemoryRepository` implements the new contract. For durable state use `Repositories\SqliteRepository`
  (requires `pdo_sqlite`) or `Repositories\RedisRepository` (requires `ext-redis` and an injected
  connected `\Redis` client). Both accept an explicit session namespace and store UTC microsecond
  timestamps.

### Behavior changes to review

- MQTT 3 CONNECT, topic and topic-filter validation now rejects invalid UTF-8, U+0000, oversized
  strings, wildcard/empty topic names or filters, passwords without a user name, and invalid
  last-will/credential fields before writing any wire bytes. MQTT 3.1 keeps its legacy limits
  (1–23 character ClientIds, UTF-8 passwords, 7-bit ASCII will messages); MQTT 3.1.1 allows zero-length
  ClientIds with Clean Session and binary passwords/will messages. Binary application payloads are
  accepted, including U+0000.
- Malformed or protocol-violating inbound MQTT 3 packets (fixed-header flags, CONNACK, packet
  identifiers, Remaining Length, SUBACK, PINGRESP and forbidden PINGREQ) close the transport and raise
  protocol exceptions instead of continuing on corrupted state.
- QoS 0 MQTT 3 PUBLISH packets no longer include a packet identifier in the encoded packet.
- MQTT 5 outbound topic aliases now preserve the topic established for an alias across alias-only
  PUBLISH packets, and queued/replayed QoS 1/2 publishes retain full topics for reconnect replay.
- Automatic outbound topic-alias compression is optional via
  `Mqtt5ConnectionOptions::$outboundTopicAliasPolicy` and `OutboundTopicAliasPolicy`; the default
  remains full-topic publishes.
- Request/response helpers remain outside the client API: `Response Topic` and `Correlation Data` are
  pass-through properties. The README documents a manual request/response pattern.
- Server redirection (`Server Reference`) remains unsupported; no automatic redirect migration exists.

## Automated migration script

`tools/migrate-to-v4.php` performs deterministic source rewrites without external dependencies:

```bash
php tools/migrate-to-v4.php --dry-run src tests
php tools/migrate-to-v4.php --write --endpoint src
php tools/migrate-to-v4.php --check src
```

The default rules cover the lossless renames:

- `PhpMqtt\Client\MqttClient` and its import/type hints to `Mqtt3Client` (the
  `Contracts\MqttClient` import is preserved).
- Protocol version constants to `Mqtt3ProtocolVersion` enum cases.
- QoS constants on `MqttClient`, `Mqtt3Client`, `Mqtt5Client` and `BaseMessageProcessor` to
  `QualityOfService` constants.
- `MessageType::CASE()` method calls to `MessageType::CASE` enum cases and simple
  `$value->equals(MessageType::CASE())` comparisons to strict comparisons.
- Missing imports for `Mqtt3Client`, `Mqtt3ProtocolVersion`, `QualityOfService` and `Endpoint` when
  those symbols are introduced.

The opt-in `--endpoint` rule rewrites `Mqtt3Client`/`Mqtt5Client` construction from `host`/`port`
positional or named arguments to `Endpoint::createTcp(...)`. It assumes plain TCP: applications whose
client used TLS, WebSocket or proxy endpoints must change `createTcp` to the appropriate
`Endpoint::createTls()`, `Endpoint::createWebSocket()` or `Endpoint::createSecureWebSocket()` and move
TLS settings into `TlsSettings` manually.

The script deliberately does not rewrite TLS setter calls on `ConnectionSettings` (no endpoint object
is in scope at those call sites), persistence/repository implementations, server redirect logic,
message processor internals, `createWithWebSockets()` factories or custom transport constructors. Treat
its `--check` output as a starting point and review every change before committing.
