# php-mqtt/client

[![Latest Stable Version](https://poser.pugx.org/php-mqtt/client/v)](https://packagist.org/packages/php-mqtt/client)
[![Total Downloads](https://poser.pugx.org/php-mqtt/client/downloads)](https://packagist.org/packages/php-mqtt/client)
[![Coverage](https://sonarcloud.io/api/project_badges/measure?project=php-mqtt_client&metric=coverage)](https://sonarcloud.io/dashboard?id=php-mqtt_client)
[![Quality Gate Status](https://sonarcloud.io/api/project_badges/measure?project=php-mqtt_client&metric=alert_status)](https://sonarcloud.io/dashboard?id=php-mqtt_client)
[![Maintainability Rating](https://sonarcloud.io/api/project_badges/measure?project=php-mqtt_client&metric=sqale_rating)](https://sonarcloud.io/dashboard?id=php-mqtt_client)
[![Reliability Rating](https://sonarcloud.io/api/project_badges/measure?project=php-mqtt_client&metric=reliability_rating)](https://sonarcloud.io/dashboard?id=php-mqtt_client)
[![Security Rating](https://sonarcloud.io/api/project_badges/measure?project=php-mqtt_client&metric=security_rating)](https://sonarcloud.io/dashboard?id=php-mqtt_client)
[![Vulnerabilities](https://sonarcloud.io/api/project_badges/measure?project=php-mqtt_client&metric=vulnerabilities)](https://sonarcloud.io/dashboard?id=php-mqtt_client)
[![License](https://poser.pugx.org/php-mqtt/client/license)](https://packagist.org/packages/php-mqtt/client)

[`php-mqtt/client`](https://packagist.org/packages/php-mqtt/client) was created by, and is maintained
by [Marvin Mall](https://github.com/namoshek).
It allows you to connect to an MQTT broker where you can publish messages and subscribe to topics.
The package provides two protocol-specific clients: `Mqtt3Client` for MQTT 3.1 and 3.1.1 and
`Mqtt5Client` for MQTT 5.0. Both support all QoS levels ([with limitations](#limitations)). QoS levels are
available as `PhpMqtt\Client\QualityOfService` constants (`AT_MOST_ONCE`, `AT_LEAST_ONCE`,
`EXACTLY_ONCE`).

## Installation

The package is available on [packagist.org](https://packagist.org/packages/php-mqtt/client) and can be installed using `composer`:

```bash
composer require php-mqtt/client
```

The package requires PHP version 8.3 or higher.

## WebSocket transport

MQTT over WebSocket (`ws://` and `wss://`) is available in v4 through `EndpointScheme::WS` and
`EndpointScheme::WSS`. WebSocket support was not part of any 3.x release; v4 is the first release that
ships it, and the unreleased `createWithWebSockets()` factories from 3.x development branches were
replaced by endpoint schemes. Existing TCP and TLS behavior remains the default and proxy support is an
additive `ConnectionSettings` option.

Create a WebSocket endpoint and let the default transport factory construct the matching
`WebSocketTransport`:

```php
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt3Client;

$mqtt = new Mqtt3Client(
    endpoint: Endpoint::createWebSocket(
        host: 'broker.example.com',
        port: 8083,
        path: '/mqtt',
        headers: [
            'Origin' => 'https://app.example.com',
            'X-Tenant' => 'acme',
        ],
    ),
    clientId: 'websocket-client',
);

$mqtt->connect((new ConnectionSettings())->setUsername('user')->setPassword('secret'));
```

The same endpoint factories work with `Mqtt5Client` and its constructor options such as `protocol`,
`repository`, `logger`, `clock`, `driver` and `authenticationHandler`. `ws` and `wss` default to ports
80 and 443; pass a broker-specific port explicitly (for example 8083 or 9001 for plain WebSocket and
8084 or 9002 for secure WebSocket). For `wss://`, attach `TlsSettings` to the endpoint with
`Endpoint::createSecureWebSocket($host, $port, new TlsSettings(...), $path, $headers)` or by constructing
`Endpoint` with `scheme: EndpointScheme::WSS`. The WebSocket path defaults to `/` and must match the
broker's configured WebSocket endpoint; `/mqtt` is a common broker configuration (for example EMQX) but
is not standardized by MQTT.

For advanced transport injection, construct `WebSocketTransport` with the same endpoint and pass it
through the client's `transport:` argument; a custom `Contracts\TransportFactory` can also map endpoints
to application-specific transports.

The transport negotiates the required `mqtt` WebSocket subprotocol and sends MQTT packets in masked binary
frames. Incoming fragmented frames, multiple MQTT packets per frame, partial MQTT packets across frames,
ping/pong control frames and close frames are handled internally. MQTT packet boundaries are independent
of WebSocket frame boundaries. Byte counters count MQTT payload bytes, excluding WebSocket framing overhead.
WebSocket frame payloads and reassembled messages are limited to 16 MiB; larger outbound writes fail with a
`DataTransferException`.

Custom HTTP Upgrade headers are optional and use an `array<string, string>` map. Header names must be valid
HTTP header tokens, values must not contain CR, LF, NUL or other control characters except tab, and header
names must be unique case-insensitively. Handshake-managed headers (`Host`, `Upgrade`, `Connection`,
`Sec-WebSocket-Key`, `Sec-WebSocket-Version`, `Sec-WebSocket-Protocol`, `Sec-WebSocket-Extensions`) and HTTP
framing headers (`Content-Length`, `Transfer-Encoding`, `TE`, `Trailer`, `Expect`) cannot be overridden.
Ordinary headers such as `Authorization`, `Cookie`, `User-Agent`, `Origin` and `X-*` are supported. Header
values may contain credentials and are never logged by the transport.

WebSocket extensions such as `permessage-deflate`, subprotocol lists beyond `mqtt`, and automatic
TCP/WebSocket fallback are not supported.

## HTTP CONNECT proxy

Plain MQTT over TCP/TLS, MQTT over WebSocket and secure WebSocket can be tunneled through an HTTP
`CONNECT` proxy. The proxy is configured through `ConnectionSettings::setProxy(new ProxySettings(...))`,
so it works for both `Mqtt3Client` and `Mqtt5Client` and all four endpoint schemes. Proxy support was not
part of any 3.x release and first ships in v4.

```php
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\ProxySettings;
use PhpMqtt\Client\TlsSettings;

$endpoint = Endpoint::createTls(
    host: 'broker.example.com',
    port: 8883,
    tls: new TlsSettings(certificateAuthorityFile: '/path/to/ca.crt'),
);

$settings = (new ConnectionSettings())->setProxy(new ProxySettings(
    host: 'proxy.example.com',
    port: 3128,
    username: 'proxy-user',
    password: 'proxy-secret',
));

$mqtt = new Mqtt3Client(endpoint: $endpoint, clientId: 'proxy-client');
$mqtt->connect($settings, true);
```

The proxy tunnel is established with `CONNECT broker.example.com:8883 HTTP/1.1` before TLS is
negotiated. TLS therefore runs end-to-end between the client and the broker through the tunnel;
certificate verification uses the broker hostname. Optional proxy credentials use Basic
authentication. The proxy connection itself is plain TCP, so proxy credentials are only as private
as the client-to-proxy network path.

TLS-to-proxy connections (HTTPS proxies) are intentionally not supported. Because broker
connections can use TLS end-to-end through the tunnel (port `8883`) or secure WebSocket (`wss://`),
securing the client-to-proxy hop as well would require TLS inside TLS. PHP's stream layer supports
only one TLS layer per stream, so nested TLS is not viable for this client and a plain TCP HTTP
`CONNECT` proxy is required.

IPv6 zone identifiers use raw socket-host syntax (for example `fe80::1%eth0`). In HTTP `CONNECT`
authorities and WebSocket `Host` headers, the delimiter is encoded once according to RFC 6874
(`fe80::1%25eth0`), while TLS peer verification uses the IPv6 address without the zone. Because the
input is raw, `fe80::1%25eth0` denotes zone `25eth0` and produces `[fe80::1%2525eth0]`.

The test Tinyproxy configuration only allows `CONNECT` to the broker test ports `1883`, `8883`,
`9001` and `9002`; extend `.ci/tinyproxy.conf` if proxy tests target other broker ports.

When `ConnectionSettings::setProxy()` is configured with `ProxySettings`, the WebSocket transport also
uses the tunnel. Supported proxy features are HTTP `CONNECT` and Basic authentication; SOCKS proxies
and Digest/NTLM auth are not supported, and TLS-to-proxy connections are intentionally not supported
for the nested-TLS reason described above.

## Client classes and protocol versions

| Protocol | Client class | Version enum |
| --- | --- | --- |
| MQTT 3.1 | `PhpMqtt\Client\Mqtt3Client` | `Mqtt3ProtocolVersion::MQTT_3_1` (default) |
| MQTT 3.1.1 | `PhpMqtt\Client\Mqtt3Client` | `Mqtt3ProtocolVersion::MQTT_3_1_1` |
| MQTT 5.0 | `PhpMqtt\Client\Mqtt5Client` | `Mqtt5ProtocolVersion::MQTT_5_0` (default) |

Both clients implement the shared `PhpMqtt\Client\Contracts\MqttClient` contract. Protocol versions are
represented by two separate native enums (`Mqtt3ProtocolVersion` and `Mqtt5ProtocolVersion`); there is
intentionally no shared public `ProtocolVersion` enum. Passing a raw string such as `'3.1'` or `'5.0'`
where a version enum is expected throws a `TypeError`.

You choose the client class that matches the protocol your broker connection must speak. The clients
do not negotiate or fall back between MQTT 3 and MQTT 5 automatically.

## Upgrading to 4.x

See [MIGRATE_2.x_to_4.x.md](MIGRATE_2.x_to_4.x.md) for the combined migration guide covering 2.x to
3.x changes and the 3.x/2.x to 4.x changes: the `MqttClient` to `Mqtt3Client` rename, protocol-version
enums, QoS constants, endpoint/TLS/WebSocket/proxy configuration, transport factories, repository
contract changes and the automated migration script.

## Using MQTT 3 and MQTT 5 side by side

Dual-protocol applications use separate client instances:

```php
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\Repositories\MemoryRepository;

$endpoint = Endpoint::createTcp('broker.example.com', 1883);

$mqtt3 = new Mqtt3Client(endpoint: $endpoint, clientId: 'legacy-client', repository: new MemoryRepository());
$mqtt5 = new Mqtt5Client(endpoint: $endpoint, clientId: 'modern-client', repository: new MemoryRepository());

$baseSettings = (new ConnectionSettings())
    ->setUsername('user')
    ->setPassword('secret');

// ConnectionSettings is immutable: setMqtt5Options() returns a new instance for the MQTT 5 client.
$mqtt3->connect($baseSettings);
$mqtt5->connect($baseSettings->setMqtt5Options(new Mqtt5ConnectionOptions(
    cleanStart: true,
    sessionExpiryInterval: 3600,
)));
```

Rules for dual-protocol usage:

- **Separate instances.** Each client owns its connection, protocol state, subscriptions, pending
  messages, hooks and event loop. There is no shared connection or automatic protocol fallback.
- **Separate repositories.** Never pass the same `Repository` instance to an `Mqtt3Client` and an
  `Mqtt5Client`. Pending packets, packet identifiers and subscriptions stored by one protocol are not
  valid for the other. Create one repository per client (or use the default in-memory repository).
- **Shared settings are fine, MQTT 5 options are not.** `ConnectionSettings` is immutable and can be
  reused as a base, but `setMqtt5Options()` produces settings that only `Mqtt5Client` accepts.
  `Mqtt3Client` rejects MQTT 5 connection options with `ConfigurationInvalidException`.
- **Distinct client identifiers.** Use different client ids when both clients connect to the same
  broker, so one connection does not take over the other's session.
- **Separate loops.** `loop()` blocks while it runs and subscription callbacks execute synchronously.
  Run the two clients in separate processes, or interleave `loopOnce()` calls in one process. Do not
  call the other client's loop or change its connection from inside a callback.
- **Shared hook API, per-instance registration.** Hook callbacks are registered on the client
  instance. On `Mqtt5Client`, message-received hooks receive a sixth `MessageContext` argument.

## Durable session storage

`Repositories\SqliteRepository` and `Repositories\RedisRepository` implement the `Contracts\Repository`
contract on top of SQLite and Redis so pending QoS 1/2 flows, subscriptions, packet identifiers and
session metadata survive process exits and crashes. The default `MemoryRepository` remains in-memory
only.

Both durable backends are optional and add no required runtime dependency. SQLite requires the
`pdo_sqlite` PHP extension; Redis requires the `redis` PHP extension (`ext-redis`) and an injected
connected `\Redis` client. Both extensions are listed under `suggest` in `composer.json`. The package
autoloads without them; only constructing `SqliteRepository` or `RedisRepository` checks for the
extension and connection and fails with a clear `RepositoryException` when they are missing or
invalid.

The durable repository contract stores immutable wire-state records only. Subscription callbacks and
other runtime state are process-local and are never persisted; after a process restart, bind callbacks
again through declarative `subscribe()` calls on the reconstructed client. Delivery is at-least-once,
so callbacks must be idempotent and tolerate duplicates.

### SQLite

`SqliteRepository` stores durable state in PDO SQLite so pending QoS 1/2 flows, subscriptions,
packet identifiers and session metadata survive process exits and crashes. Merely autoloading the
class never needs SQLite; constructing `SqliteRepository` (or `SqliteRepository::createForFile()`)
checks for the extension and driver and fails with a clear `RepositoryException` when it is missing.

```php
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Repositories\SqliteRepository;

$clientId = 'orders-worker-1';
$endpoint = Endpoint::createTcp(host: 'broker.example.com', port: 1883);

// One repository instance is bound to exactly one logical session namespace.
$repository = SqliteRepository::createForFile(
    databasePath: '/var/lib/app/mqtt-sessions.sqlite',
    sessionId: $clientId . '@tcp://broker.example.com:1883',
);

$client = new Mqtt5Client(endpoint: $endpoint, clientId: $clientId, repository: $repository);
$client->connect($settings); // stable client id + non-zero session expiry for resumption
```

You can also pass an existing open PDO connection and a session namespace explicitly, or use the
named constructor `SqliteRepository::create(connection: $pdo, sessionId: $sessionId)`:

```php
$pdo        = new PDO(dsn: 'sqlite:/var/lib/app/mqtt-sessions.sqlite');
$repository = SqliteRepository::create(
    connection: $pdo,
    sessionId: 'orders-worker-1@tcp://broker.example.com:1883',
);
```

Constructor options are the busy timeout in milliseconds (default `5000`) and the SQLite
`synchronous` mode (default `FULL`):

```php
$repository = SqliteRepository::createForFile(
    databasePath: '/var/lib/app/mqtt-sessions.sqlite',
    sessionId: 'orders-worker-1@tcp://broker.example.com:1883',
    busyTimeoutMs: 5000,
    synchronous: SqliteRepository::SYNCHRONOUS_FULL,
);
```

Behaviour and operational notes:

- **Session namespaces.** Every row is scoped to the explicit session namespace (for example
  `clientId@scheme://host:port`). Multiple namespaces can share one SQLite database file (WAL allows
  concurrent readers with one writer). Reusing a namespace for a different protocol version, client id
  or broker throws `RepositorySessionMismatchException` until `reset()` is called. Use one repository
  instance per client and never share one PDO connection across concurrent writers.
- **Single writer per logical session.** One client process owns a logical session at a time.
  Concurrent writers to the same namespace are unsupported (transactions protect storage integrity but
  cannot prevent split-brain protocol flows); serialize them with a deployment singleton or external
  lock. When another process holds the write lock longer than the busy timeout, writes fail with
  `RepositoryLockedException`.
- **Transactions and crash ordering.** Every compound operation (`createPending*` packet-id
  allocation, `completeSubscribe`, `completeUnsubscribe`, `discardSessionState`, `reset`) runs in one
  `BEGIN IMMEDIATE` write transaction and commits before returning. Durable transitions are committed
  before the packet relying on them is written; after a crash the client replays the pending state as
  documented in the durable-repository contract (at-least-once delivery, duplicate callbacks possible,
  callbacks must be idempotent).
- **Connection setup.** The repository enables `PRAGMA foreign_keys = ON`, `PRAGMA journal_mode = WAL`
  for file databases, `PRAGMA busy_timeout = <busyTimeoutMs>` and `PRAGMA synchronous = FULL` by
  default. `FULL` fsyncs every commit. `NORMAL`/`OFF`/`EXTRA` can be chosen when a different durability
  or throughput trade-off is acceptable; a lower mode may roll back recently committed transitions on
  power loss. The repository takes ownership of the PDO connection attributes.
- **Encoding.** Payloads and MQTT 5 correlation data are stored verbatim in `BLOB` columns (including
  NUL bytes, invalid UTF-8 and empty payloads). Timestamps are UTC microseconds since the Unix epoch;
  ordering never depends on local time zones or floating point values. No PHP `serialize()` format is
  used.
- **Schema versioning and migrations.** The schema version is recorded in `schema_meta`. Opening a new
  or older database runs forward-only migrations atomically under `BEGIN IMMEDIATE`; a newer schema
  version throws `RepositorySchemaMismatchException` without modifying data. `reset()` only clears the
  session data, not schema metadata. Backups before upgrading are the application's responsibility.
- **Corruption handling.** Invalid enum values, malformed JSON, impossible values or missing schema
  tables throw `RepositoryException` (or a subclass) instead of being silently skipped or coerced.
- **Tests and CI.** Unit tests run the shared repository contract suite against `MemoryRepository`,
  SQLite (`:memory:` and temporary file databases) and Redis, plus file/Redis-backed restart and
  subprocess crash tests, write ordering and failure injection tests, and broker-backed MQTT 3 and
  MQTT 5 persistent-session tests. SQLite tests skip with a clear message only when `pdo_sqlite` is
  unavailable and Redis tests skip when `ext-redis` or a Redis server is unavailable; CI installs the
  extensions on the PHP 8.3–8.6 matrix and runs a local Redis service.

### Redis

`RedisRepository` stores the same durable records in simple per-collection Redis keys beneath a
configurable key prefix and a per-session namespace: one key for session metadata, one small hash for
packet-id/sequence counters, one hash each for pending outgoing, pending incoming and active
subscriptions, and one sorted set for live sequence numbers. All session keys share a hash tag derived from the
session namespace so optimistic transactions stay in one Redis Cluster slot. Multiple independent
sessions can share one Redis server and database by using different session namespaces or key
prefixes. It accepts an injected connected `\Redis` client from the optional `ext-redis` extension;
the repository does not create its own connection.

```php
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\Repositories\RedisRepository;

$clientId = 'orders-worker-1';
$endpoint = Endpoint::createTcp(host: 'broker.example.com', port: 1883);

$redis = new \Redis();
$redis->connect(host: '127.0.0.1', port: 6379, timeout: 1.0);

$repository = RedisRepository::create(
    connection: $redis,
    sessionId: $clientId . '@tcp://broker.example.com:1883',
    keyPrefix: 'orders:mqtt:',
    watchRetries: 50,
    retryDelayMs: 10,
);

$client = new Mqtt5Client(endpoint: $endpoint, clientId: $clientId, repository: $repository);
$settings = (new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(
    cleanStart: false,
    sessionExpiryInterval: 3600,
));
$client->connect($settings); // stable client id + non-zero session expiry for resumption
```

The constructor accepts the same named parameters (`connection`, `sessionId`, `keyPrefix`,
`watchRetries`, `retryDelayMs`) as `RedisRepository::create(...)`.

Behaviour and operational notes:

- **Session namespaces and key prefixes.** Every key for a repository instance combines the
  configured prefix with a hash tag derived from the explicit session namespace (for example
  `clientId@scheme://host:port`). Reusing a namespace for a different protocol version, client id or
  broker throws `RepositorySessionMismatchException` until `reset()` is called. Use one repository
  instance per client; do not enable a client-side Redis key prefix or serializer on the injected
  connection, because the repository already scopes all keys.
- **Atomic writes and contention.** Single-record reads are atomic Redis commands and collection
  reads use one `HGETALL` snapshot. Single-record transitions commit one `HSET`/`HDEL` inside
  `WATCH`/`MULTI`/`EXEC`; compound transitions queue their `HSET`/`HDEL`/`DEL` commands in one
  transaction after validating every involved key type; `reset()` is one atomic `DEL`. Packet
  identifier/sequence allocation uses one small Lua script that validates key types, both counters, the
  live sequence high-water mark and sequence uniqueness, then writes the record, updated
  cursor/sequence and sequence-index entry (not guarded by `WATCH`). Concurrent writers that invalidate a watched
  key are retried up to `watchRetries` times with `retryDelayMs` between attempts and then fail with
  `RepositoryLockedException`. Redis transactions and Lua scripts are atomic with respect to other
  clients, but Redis does not roll back earlier writes if a later command fails at execution time; the
  repository validates key types under `WATCH` before queueing, uses only simple validated commands,
  and relies on Redis rejecting out-of-memory conditions at queue/script entry so commands cannot fail
  partway through. Optimistic locking protects Redis state transitions, not the protocol itself: run
  only one MQTT client per logical session at a time, as with the SQLite repository.
- **Encoding and timestamps.** Records are stored as explicit JSON documents; binary payloads and
  MQTT 5 correlation data are base64 encoded and timestamps are UTC microseconds since the Unix
  epoch. No PHP `serialize()` format is used.
- **Schema versioning.** Schema metadata is stored under `<keyPrefix>schema` with version `1`. Opening
  a newer schema version throws `RepositorySchemaMismatchException` without modifying data; an older
  version `0` is migrated forward. `reset()` clears the session namespace only and leaves schema
  metadata untouched.
- **Server durability.** Redis persistence (AOF/RDB) and backups are the application's responsibility,
  just like SQLite backups. The repository guarantees atomic transitions and recovery of the last
  committed state on the Redis server; it does not configure Redis persistence itself.
- **Corruption handling.** Malformed JSON, invalid enum values, wrong Redis key types, missing or
  invalid counters, stale sequence counters, duplicate outgoing/PUBREC/subscription sequence numbers,
  missing live sequence state, a next-sequence counter below the live high-water mark, impossible values (including sequences above the supported integer
  range) or malformed/missing schema metadata (missing only when session data exists for the exact
  prefix) throw `RepositoryException` (or a subclass) instead of being silently skipped or coerced.
  Prefixes are matched literally and nested prefixes initialize independently. Repository keys are
  owned exclusively by the repository; out-of-band edits are detected when the affected record,
  collection or live sequence state is read or used by a transition. Allocation does not scan all
  records, so arbitrary out-of-band corruption that preserves every counter, sequence-index entry and
  record shape is not guaranteed to be detected on the next allocation.

## MQTT 5 support

`Mqtt5Client` implements MQTT 5.0: the CONNECT/CONNACK handshake with MQTT 5 properties, QoS 0/1/2
publishing with MQTT 5 acknowledgement reason codes, subscriptions with per-subscription options and
subscription identifiers, typed inbound message delivery, flow control and packet-size limits, topic
aliases, message expiry, wills with will delay, enhanced authentication and re-authentication,
client/server DISCONNECT handling, and session recovery on reconnect.

Both the MQTT 3 and MQTT 5 clients share protocol-neutral transport, runtime, hook and reconnect
infrastructure (`Transport\StreamTransport`, `Transport\WebSocketTransport`, `Runtime\ClientRuntime`), use
`Endpoint`/`TlsSettings` for host, port, scheme and TLS configuration, and use the shared
`ConnectionSettings` for common settings such as timeouts, credentials, proxy and MQTT 5 options.

### MQTT 5 support matrix

Legend:

- **Supported**: implemented and covered by unit tests; broker flows are covered by Mosquitto 2.x
  integration tests where noted.
- **Partial**: implemented with the boundary described in the notes.
- **Not supported**: not implemented; see [Unsupported and deferred MQTT 5 features](#unsupported-and-deferred-mqtt-5-features).

| Feature area | Status | Notes |
| --- | --- | --- |
| MQTT 5.0 connect / CONNACK | Supported | Protocol level 5, CONNACK reason codes and all negotiated capabilities; failed CONNACK and server DISCONNECT before CONNACK raise `ConnectingToBrokerFailedException`. |
| Connection and session properties | Supported | Clean Start, Session Expiry Interval, Receive Maximum, Maximum Packet Size, Topic Alias Maximum, Request Response Information, Request Problem Information, User Properties, Authentication Method/Data, Will properties. |
| Publish QoS 0/1/2 and acknowledgements | Supported | PUBACK, PUBREC, PUBREL, PUBCOMP in shortened and full forms with reason codes and properties; negative acknowledgements settle the `AcknowledgementHandle` as errors; QoS 0 publishes have no handle. |
| Publish properties | Partial | Payload Format Indicator, Message Expiry Interval, Content Type, Response Topic, Correlation Data, User Property, Topic Alias and inbound Subscription Identifier are encoded/decoded. Message Expiry and Subscription Identifier have protocol handling (expiry deadlines and identifier attribution), Payload Format Indicator is validated against the payload UTF-8 rules, Topic Alias is validated/resolved, and the remaining properties are passed through. |
| Subscribe and unsubscribe | Supported | Per-subscription QoS, No Local, Retain As Published, Retain Handling, subscription identifier and user properties; per-filter SUBACK/UNSUBACK reason codes in `AcknowledgementResult::$filterResults`; rejected filters are not added; requests with different identifiers/user properties are split into multiple SUBSCRIBE packets. |
| Broker capability enforcement | Supported | `UnsupportedFeatureException` for outbound QoS above Maximum QoS and outbound retained messages when Retain Available is false; wildcard or shared subscriptions when unavailable, subscription identifiers when unavailable. Subscription requests for QoS above Maximum QoS and Retain Handling options remain valid per the specification. |
| Inbound delivery context | Supported | Subscription callbacks receive `MessageContext` as fifth argument (hooks as sixth), with `ReceivedMessage`, typed `PublishProperties`, attributed subscription identifiers, matched wildcards, raw/delivered retain flags and the matching topic filter. Overlapping filters fan out once per matching local subscription; the hook runs once per PUBLISH. |
| Sessions and reconnect | Supported | Session Present, Session Expiry Interval, broker-negotiated session expiry override, automatic reconnect with Clean Start 0, pending publish/subscribe/unsubscribe replay only when the broker resumes the session, state discard and automatic resubscription when the broker reports `sessionPresent = false`. Default repository is in-memory only. |
| Outbound flow control | Supported | The broker's Receive Maximum is a credit quota for concurrent unacknowledged QoS 1/2 PUBLISH packets; queued publishes drain in order as credits are released by PUBACK/PUBCOMP or negative acknowledgements; replay respects the quota. |
| Inbound flow control | Supported | The client advertises its own `receiveMaximum` in CONNECT, tracks unacknowledged inbound QoS 1/2 exchanges, and disconnects with reason code `0x93` when a broker exceeds the limit. |
| Maximum Packet Size | Supported | Outbound packets are checked against the broker's Maximum Packet Size on the complete encoded packet including the fixed header; inbound packets are checked against the client's configured `maximumPacketSize` as soon as the Remaining Length is decoded. |
| Topic aliases | Supported | Outbound aliases are validated against the broker's Topic Alias Maximum and registered on the connection; alias-only publishes reuse an established alias; opt-in automatic outbound compression (`OutboundTopicAliasPolicy`) assigns aliases, reuses least recently used automatic aliases and falls back to full-topic publishes when capacity or packet size does not allow an alias; aliases are re-established by replaying the full topic; inbound aliases are validated and resolved before matching and storage; alias state is reset on every connect/reconnect. |
| Message expiry | Supported | Outbound queued and replayed publishes send reduced remaining intervals; previously sent unacknowledged publishes are preserved across session resumption; pending inbound QoS 2 messages expire before PUBREL delivery; expired never-sent queued publishes are discarded. |
| Wills and will delay | Supported | Will properties, binary payloads, Will Delay Interval, normal-disconnect discard, `DISCONNECT_WITH_WILL_MESSAGE`, reconnect cancellation (broker side) and `WillOptions::getEffectiveWillDelayInterval()`. |
| Enhanced authentication (AUTH) | Supported | Application-supplied handler; bounded to 8 broker challenges in the handshake and client-initiated re-authentication; binary authentication data; `EnhancedAuthenticationException` on failure; `Mqtt5Client::reauthenticate()`. |
| Client and server DISCONNECT | Supported | Client reason codes/properties via `DisconnectOptions`; broker DISCONNECT reason code/properties via `ServerDisconnect`, `getLastServerDisconnect()` and a disconnect hook; transport is closed in both directions. |
| Server redirection (Server Reference) | Not supported | Server references in CONNACK and redirect DISCONNECT packets are exposed and logged as warnings, but never followed automatically. |
| Shared subscriptions | Supported | `$share/<group>/<topic>` filters are subscribed like any other topic filter, with Shared Subscription Available capability validation. The client-side behavior is covered by unit and wire tests; distribution among group members is broker-side. No Local cannot be combined with a shared subscription. |
| Username/password, TLS, keep alive | Supported | `Endpoint`/`TlsSettings` for host, scheme and TLS, shared `ConnectionSettings` for credentials and timeouts, shared transport and keep-alive runtime; a server keep alive assigned in CONNACK overrides the ping interval (0 disables ping requests). |
| Server-assigned client identifier and response information | Supported | Exposed through `ConnectionInfo::$assignedClientIdentifier`; an assigned identifier is adopted as the effective client id for subsequent reconnects and `getClientId()`. Response information is exposed through `ConnectionInfo::$responseInformation`. |
| Payload Format Indicator validation | Partial | The property is carried on publish and will packets and exposed on received messages; payload UTF-8 validation is not performed by the client. |
| Durable session storage across process restarts | Supported (SQLite, Redis) | `SqliteRepository` and `RedisRepository` persist pending QoS 1/2 state, subscriptions, packet identifiers and session metadata in SQLite (`pdo_sqlite`, optional) or Redis (`ext-redis`, optional) across restarts and crashes. `MemoryRepository` remains the in-memory default. |
| Request/response helpers | No helper API | Response Topic and Correlation Data are passed through as properties; no correlation routing or helper API ships. A manual pattern is documented below. |

### Quick start with `Mqtt5Client`

Publish with QoS 1 and wait for the acknowledgement:

```php
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;

$mqtt = new Mqtt5Client(
    endpoint: Endpoint::createTcp('broker.example.com', 1883),
    clientId: 'mqtt5-publisher',
);

$settings = (new ConnectionSettings())
    ->setUsername('user')
    ->setPassword('secret')
    ->setMqtt5Options(new Mqtt5ConnectionOptions(
        cleanStart: true,
        sessionExpiryInterval: 0,
    ));

$mqtt->connect($settings);
$mqtt->publish('php-mqtt/client/test', 'Hello MQTT 5!', 1);
$mqtt->loop(true, true); // process the PUBACK before disconnecting
$mqtt->disconnect();
```

Subscribe with MQTT 5 subscription options and receive the typed message context:

```php
use PhpMqtt\Client\AcknowledgementResult;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\MessageContext;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\RetainHandling;
use PhpMqtt\Client\SubscribeOptions;
use PhpMqtt\Client\SubscriptionOptions;
use PhpMqtt\Client\UserProperty;

$mqtt = new Mqtt5Client(
    endpoint: Endpoint::createTcp('broker.example.com', 1883),
    clientId: 'mqtt5-subscriber',
);
$mqtt->connect((new ConnectionSettings())->setMqtt5Options(
    new Mqtt5ConnectionOptions(cleanStart: true)
));

$mqtt->subscribeWithOptions(
    SubscribeOptions::single(new SubscriptionOptions(
        topicFilter: 'sensors/+/temperature',
        qualityOfService: 1,
        noLocal: true,
        retainAsPublished: false,
        retainHandling: RetainHandling::SEND_IF_NEW,
        subscriptionIdentifier: 7,
        userProperties: [new UserProperty('consumer', 'readme-example')],
        callback: function (
            string $topic,
            string $message,
            bool $retained,
            array $matchedWildcards,
            MessageContext $context
        ): void {
            printf(
                "Received on [%s] (subscription ids: %s, delivered retained: %s): %s\n",
                $topic,
                implode(',', $context->getSubscriptionIdentifiers()),
                $context->isDeliveredRetained() ? 'yes' : 'no',
                $message
            );
        },
    )),
    function (AcknowledgementResult $result): void {
        foreach ($result->filterResults as $filterResult) {
            if ($filterResult->isError()) {
                error_log(sprintf(
                    'SUBACK rejected [%s]: %s',
                    $filterResult->topicFilter,
                    $filterResult->reasonCode->name
                ));
            }
        }
    }
);

$mqtt->loop(true);
```

The simple `subscribe($topicFilter, $callback, $qualityOfService)` and `unsubscribe($topicFilter)`
methods are also available on `Mqtt5Client`. The more detailed `subscribeWithOptions()` and
`unsubscribeWithOptions()` methods return an `AcknowledgementHandle` and accept an optional completion
callback for the SUBACK/UNSUBACK result.

### `Mqtt5Client` method summary

| Method | Purpose |
| --- | --- |
| `__construct(Endpoint $endpoint, ?string $clientId = null, Mqtt5ProtocolVersion $protocol = Mqtt5ProtocolVersion::MQTT_5_0, ?Repository $repository = null, ?LoggerInterface $logger = null, Transport|TransportFactory|null $transport = null, ?Clock $clock = null, ?ProtocolDriver $driver = null, ?callable $authenticationHandler = null)` | Creates a client. A random client id, in-memory repository and null logger are used when omitted. `transport` accepts a raw `Transport`, a `TransportFactory` or `null` for the default factory. |
| `connect(?ConnectionSettings $settings = null, bool $useCleanSession = false)` | Connects and performs the MQTT 5 handshake. Uses `Mqtt5ConnectionOptions` when present, otherwise maps the legacy clean-session flag to Clean Start. |
| `getConnectionInfo(): ?ConnectionInfo` | Negotiated CONNACK capabilities and effective defaults, or `null` while not connected. |
| `publish(string $topic, string $message, int $qualityOfService = 0, bool $retain = false)` | Publishes without MQTT 5 properties; returns `void`. |
| `publishWithOptions(string $topic, string $message, int $qualityOfService = 0, bool $retain = false, ?PublishOptions $options = null, ?callable $onAcknowledged = null): ?AcknowledgementHandle` | Publishes with typed properties and an optional completion callback; returns a handle for QoS 1/2 and `null` for QoS 0. |
| `subscribe(string $topicFilter, ?callable $callback = null, int $qualityOfService = 0)` | Subscribes with a simple topic filter and callback. |
| `subscribeWithOptions(SubscribeOptions $options, ?callable $onAcknowledged = null): ?AcknowledgementHandle` | Subscribes with per-subscription options, identifiers and user properties; reports per-filter SUBACK results. |
| `unsubscribe(string $topicFilter)` | Unsubscribes from one topic filter. |
| `unsubscribeWithOptions(UnsubscribeOptions $options, ?callable $onAcknowledged = null): ?AcknowledgementHandle` | Unsubscribes from one or more filters with optional user properties and reports per-filter UNSUBACK results. |
| `disconnect()` / `disconnectWithOptions(?DisconnectOptions $options = null)` | Sends a DISCONNECT and closes the transport; the options variant allows reason code, session expiry override, reason string and user properties. |
| `loop(bool $allowSleep = true, bool $exitWhenQueuesEmpty = false, ?int $queueWaitLimit = null)` / `loopOnce(...)` / `interrupt()` | Runs the synchronous event loop (same semantics as the MQTT 3 client). Required to receive messages and settle acknowledgement handles. |
| `setAuthenticationHandler(?callable $handler): static` / `reauthenticate()` | Sets the enhanced authentication handler and performs re-authentication on the established connection. |
| `getLastServerDisconnect(): ?ServerDisconnect` / `registerServerDisconnectEventHandler(\Closure $callback)` / `unregisterServerDisconnectEventHandler(?\Closure $callback = null)` | Exposes broker-initiated DISCONNECT packets and manages the disconnect hook. |
| `isConnected()`, `getProtocolVersion()`, `getHost()`, `getPort()`, `getClientId()`, `getReceivedBytes()`, `getSentBytes()` | Common client state and byte counters. |
| `registerLoopEventHandler()`, `registerPublishEventHandler()`, `registerMessageReceivedEventHandler()`, `registerConnectedEventHandler()` (and their `unregister...` counterparts) | Hook registration shared with `Mqtt3Client`; message-received hooks receive a sixth `MessageContext` argument on MQTT 5. |

### Connection options and sessions

MQTT 5 specific options are passed as an immutable `Mqtt5ConnectionOptions` value object through
`ConnectionSettings::setMqtt5Options()`. `Mqtt3Client` rejects settings containing MQTT 5 options.

```php
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\OutboundTopicAliasPolicy;
use PhpMqtt\Client\UserProperty;
use PhpMqtt\Client\WillOptions;

$settings = (new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(
    cleanStart: false,
    sessionExpiryInterval: 3600,
    receiveMaximum: 100,
    maximumPacketSize: 262_144,
    topicAliasMaximum: 16,
    requestResponseInformation: true,
    requestProblemInformation: true,
    userProperties: [new UserProperty('app', 'readme-example')],
    will: new WillOptions(
        topic: 'clients/readme-example/status',
        payload: 'offline',
        qualityOfService: 1,
        retain: true,
        willDelayInterval: 30,
    ),
    outboundTopicAliasPolicy: new OutboundTopicAliasPolicy(maximumAliases: 16),
));

$mqtt = new Mqtt5Client(
    endpoint: Endpoint::createTcp('broker.example.com', 1883),
    clientId: 'readme-example',
);
$mqtt->connect($settings);

$info = $mqtt->getConnectionInfo();
$sessionResumed = $info?->sessionPresent ?? false;
$brokerReceiveMaximum = $info?->receiveMaximum ?? 65535;
```

The options and their MQTT 5 defaults:

| `Mqtt5ConnectionOptions` argument | Default | Meaning |
| --- | --- | --- |
| `cleanStart` | `false` | Resume an existing broker session when available; `true` asks the broker to discard any existing session and start a new one. |
| `sessionExpiryInterval` | `0` | Seconds the broker keeps the session after the connection ends; the maximum is 4,294,967,295. |
| `receiveMaximum` | `65535` | Maximum number of unacknowledged inbound QoS 1/2 PUBLISH packets the client accepts (advertised to the broker). The default is the MQTT 5 specification maximum; the receive buffer uses a cursor so large bursts are processed in linear time without lowering this limit. |
| `maximumPacketSize` | `268_435_455` | Maximum inbound packet size the client accepts; outbound packets are limited by the broker's CONNACK value instead. |
| `topicAliasMaximum` | `0` | Highest topic alias the client accepts from the broker (aliases 1..N). |
| `requestResponseInformation` | `false` | Request Response Information in CONNACK (exposed as `ConnectionInfo::$responseInformation`). |
| `requestProblemInformation` | `true` | Allow the broker to send Reason String and User Property in CONNACK and acknowledgements. |
| `userProperties` | `[]` | List of `UserProperty` objects sent in CONNECT. |
| `authenticationMethod` | `null` | Enhanced authentication method name. |
| `authenticationData` | `null` | Initial binary authentication data; requires an authentication method. |
| `will` | `null` | `WillOptions` describing the will message and its properties. |
| `outboundTopicAliasPolicy` | `null` | Optional `OutboundTopicAliasPolicy` enabling automatic outbound topic-alias assignment and compression. `null` keeps the default behavior of sending the full topic on every PUBLISH. |

When no `Mqtt5ConnectionOptions` are set, the second argument of `Mqtt5Client::connect()` (the legacy
`$useCleanSession` flag) is mapped to Clean Start. When MQTT 5 options are present, the flag is
ignored and `cleanStart` from the options is authoritative.

After a successful CONNACK while connected, `getConnectionInfo()` returns a `ConnectionInfo` with
the negotiated capabilities: `sessionPresent`, `reasonCode`, `assignedClientIdentifier`,
`serverKeepAlive`, `receiveMaximum`, `maximumPacketSize`, `maximumQos`, `retainAvailable`,
`topicAliasMaximum`, `wildcardSubscriptionAvailable`, `subscriptionIdentifiersAvailable`,
`sharedSubscriptionAvailable`, `sessionExpiryInterval`, `responseInformation`, `serverReference`,
`authenticationMethod`, `authenticationData`, `reasonString` and `userProperties`. Properties the
broker did not send are `null` where the protocol distinguishes an absent property from a value
(for example `serverKeepAlive` and `sessionExpiryInterval`), while capability properties expose
their effective MQTT 5 defaults. `getConnectionInfo()` returns `null` while disconnected.

#### Reconnect policy

- **Manual `connect()`**: uses the configured `cleanStart` value. `cleanStart = true` resets the local
  repository state (pending messages, subscriptions and in-flight state) before connecting.
- **Automatic reconnect** (enabled with `ConnectionSettings::setReconnectAutomatically(true)`): always
  sends Clean Start 0 so a non-expired broker session can be resumed. If the broker overrode the
  Session Expiry Interval in CONNACK, that negotiated value is sent on the automatic reconnect instead
  of the originally requested value. Unlike the MQTT 3 client, automatic reconnect is allowed with
  Clean Start, because reconnects always use Clean Start 0.
- **Session Present**: `getConnectionInfo()->sessionPresent` reports whether the broker resumed a
  session. Pending outgoing publishes and subscribe/unsubscribe requests are replayed from logical
  state only when `sessionPresent = true`. When `sessionPresent = false`, all pending session state is
  discarded and pending operation handles are settled with `UNSPECIFIED_ERROR`; remaining local
  subscriptions are re-subscribed automatically, except filters with a pending UNSUBSCRIBE, which are
  not resurrected.
- **Server Reference**: never followed automatically. If a broker asks the client to use another
  server, reconnect explicitly with a manual `connect()` to the desired host/port, optionally using
  `getLastServerDisconnect()->serverReference` or `getConnectionInfo()->serverReference`.

### Publishing: properties, acknowledgements and reason codes

`publish($topic, $message, $qualityOfService, $retain)` keeps the familiar signature.
`publishWithOptions()` adds an immutable `PublishOptions` value object and an optional completion
callback, and returns an `AcknowledgementHandle` for QoS 1 and QoS 2 (`null` for QoS 0):

```php
use PhpMqtt\Client\AcknowledgementResult;
use PhpMqtt\Client\PayloadFormatIndicator;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\UserProperty;

$handle = $mqtt->publishWithOptions(
    'devices/42/telemetry',
    json_encode(['temperature' => 21.5]),
    1,
    false,
    new PublishOptions(
        payloadFormatIndicator: PayloadFormatIndicator::UTF8,
        messageExpiryInterval: 60,
        contentType: 'application/json',
        responseTopic: 'devices/42/commands',
        correlationData: 'request-123',
        userProperties: [new UserProperty('schema', 'v2')],
    ),
    function (AcknowledgementResult $result): void {
        if ($result->isError()) {
            error_log(sprintf('Publish failed with reason code [%s]', $result->reasonCode->name));
        }
    }
);

echo $handle?->packetIdentifier ?? 'QoS 0 publishes have no acknowledgement handle';
$mqtt->loop(true, true); // process the PUBACK and settle the handle
```

- `PublishOptions` carries `payloadFormatIndicator`, `messageExpiryInterval`, `contentType`,
  `responseTopic`, `correlationData`, `userProperties` and `topicAlias`. The corresponding inbound
  values are exposed through `ReceivedMessage::$properties` (`PublishProperties`) and
  `MessageContext::getProperties()`.
- `AcknowledgementResult` exposes `reasonCode`, `reasonString`, `userProperties`, `packetId`,
  `filterResults`, `isSuccess()`, `isError()`, `getFilterResult()` and `hasFilterErrors()`. For publish
  acknowledgements, `filterResults` is empty.
- QoS 1 completes on PUBACK; QoS 2 completes on PUBCOMP after PUBREC/PUBREL. Negative PUBACK or PUBREC
  reason codes settle the handle as an error, remove the pending publish and release its flow-control
  credit.
- Acknowledgement completion callbacks run exactly once, when the matching packet arrives during
  `loop()` / `loopOnce()`. A callback registered after settlement runs immediately.
- MQTT 5 pending publishes are not retransmitted by active-connection timers. On an automatic reconnect
  they are replayed from logical repository state as duplicate PUBLISH (or PUBREL if PUBREC was
  already received), respecting Receive Maximum and message expiry.
- `PayloadFormatIndicator` is carried as a property; the client does not validate the payload against
  it (see [Unsupported and deferred MQTT 5 features](#unsupported-and-deferred-mqtt-5-features)).

#### Request/response without a helper API

MQTT 5 does not mark an exchange as request/response; the client treats Response Topic and
Correlation Data as pass-through properties. A small application-level pattern is enough when you need
correlated replies:

```php
use PhpMqtt\Client\MessageContext;
use PhpMqtt\Client\PublishOptions;

$pendingRequests = [];
$responseTopic   = 'clients/requester/replies';

// Requester: subscribe to replies and match Correlation Data.
$mqtt->subscribe($responseTopic, function (
    string $topic,
    string $message,
    bool $retained,
    array $matchedWildcards,
    MessageContext $context
) use (&$pendingRequests): void {
    $correlationId = $context->getProperties()->correlationData;

    if ($correlationId === null || !isset($pendingRequests[$correlationId])) {
        return; // Unknown, duplicate or missing correlation: ignore.
    }

    $pending = $pendingRequests[$correlationId];
    unset($pendingRequests[$correlationId]);
    $pending($message);
});

$correlationId = bin2hex(random_bytes(16));
$pendingRequests[$correlationId] = function (string $reply): void {
    // Process the correlated reply; handlers must be idempotent.
};

$mqtt->publishWithOptions(
    'services/echo/requests',
    'ping',
    1,
    false,
    new PublishOptions(
        responseTopic: $responseTopic,
        correlationData: $correlationId,
    ),
);
```

The responder reads the request's `MessageContext::getProperties()`, validates that `responseTopic`
is present (it is a concrete topic name, not a wildcard filter), and copies `responseTopic` and
`correlationData` into the response `PublishOptions`. Pending requests and their deadlines stay in
application state (for example a map checked by a loop event handler); the client does not hold or
route them. Because delivery is at-least-once, handlers must be idempotent, duplicate or unknown
correlations should be ignored, and the pattern is not a nested loop or synchronous request helper.
Request/response helpers were evaluated and deferred beyond the initial v4 release.

### Subscribing with options, identifiers and message context

`SubscribeOptions` is a list of `SubscriptionOptions`, one per topic filter. `SubscriptionOptions`
carries `topicFilter`, `qualityOfService`, `noLocal`, `retainAsPublished`, `retainHandling`
(`RetainHandling::SEND_ALWAYS`, `SEND_IF_NEW` or `DO_NOT_SEND`), `subscriptionIdentifier`,
`userProperties` and an optional subscription `callback`.

- SUBSCRIBE packets are grouped by packet-level subscription identifier and user properties. A request
  with mixed identifiers or user properties is split into multiple SUBSCRIBE packets, and the handles
  are aggregated into one result.
- Local subscription metadata is registered before sending SUBSCRIBE so broker PUBLISH packets that
  arrive before SUBACK are not lost. A rejected filter (error reason code) is removed again; successful
  filters use the granted QoS. For UNSUBSCRIBE, a successful or "no subscription existed" result removes
  the local subscription; error results leave it in place.
- `AcknowledgementResult::$filterResults` contains one `TopicFilterResult` per topic filter in request
  order, with `topicFilter`, `reasonCode`, `isSuccess()` and `isError()`. `getFilterResult($topicFilter)`
  looks one up by filter.
- Negotiated broker capabilities are enforced before sending: requesting a QoS above `maximumQos`,
  retained messages when `retainAvailable` is false, wildcard or shared subscriptions when unavailable,
  or a subscription identifier when `subscriptionIdentifiersAvailable` is false raises
  `Exceptions\UnsupportedFeatureException`. Retain handling other than `DO_NOT_SEND` also requires
  `retainAvailable`.
- Inbound deliveries invoke each matching subscription callback with the legacy four arguments (topic,
  payload, raw retain flag, matched wildcards) plus a fifth `MessageContext` argument. The message
  received hook receives the client, topic, payload, QoS, retained flag and a sixth `MessageContext`
  argument.
- `MessageContext` exposes the `ReceivedMessage` (`getTopic()`, `getPayload()`, `getQualityOfService()`,
  `isDuplicate()`, `isRetained()`, `getPacketId()`, `getProperties()`), the subscription identifiers
  attributed to the delivery (`getSubscriptionIdentifiers()`, `getSubscriptionIdentifier()`), the
  matched wildcards (`getMatchedWildcards()`), the topic filter (`getTopicFilter()`), the raw retained
  flag (`isRawRetained()`), the delivered-retained interpretation (`isDeliveredRetained()`), the
  subscription's Retain As Published flag (`isRetainAsPublished()`) and Retain Handling option
  (`getRetainHandling()`).
- Overlapping filters fan out once per matching local subscription per PUBLISH. Subscription identifiers
  are attributed only when the subscription has one and the incoming PUBLISH either carries that
  identifier or carries none, so overlapping subscriptions cannot be misattributed.
- Subscriber callback exceptions are caught (so other subscriptions and the acknowledgement continue);
  the message received hook runs once per PUBLISH. As with MQTT 3, callbacks are synchronous and must
  be short and idempotent; do not call `loop()`, `loopOnce()` or change the connection from a callback.

Example using the context and typed properties:

```php
use PhpMqtt\Client\MessageContext;

$mqtt->subscribe('devices/+/telemetry', function (
    string $topic,
    string $message,
    bool $retained,
    array $matchedWildcards,
    MessageContext $context
): void {
    $properties = $context->getProperties();

    if ($properties->contentType === 'application/json') {
        $data = json_decode($message, true);
    }

    foreach ($properties->userProperties as $property) {
        // UserProperty exposes $property->name and $property->value.
    }
});
```

### Flow control, packet size, topic aliases and message expiry

```php
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\OutboundTopicAliasPolicy;
use PhpMqtt\Client\PublishOptions;

$mqtt = new Mqtt5Client(
    endpoint: Endpoint::createTcp('broker.example.com', 1883),
    clientId: 'mqtt5-limits',
);
$mqtt->connect((new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(
    receiveMaximum: 50,        // broker may keep at most 50 unacknowledged QoS 1/2 PUBLISH packets in flight to us
    maximumPacketSize: 65536,  // reject inbound packets larger than 64 KiB
    topicAliasMaximum: 8,      // accept inbound topic aliases 1..8
    outboundTopicAliasPolicy: new OutboundTopicAliasPolicy(maximumAliases: 8), // compress repeated outbound topics
)));

// The broker's Receive Maximum limits our outbound QoS 1/2 publishes; excess publishes are queued.
$brokerReceiveMaximum = $mqtt->getConnectionInfo()?->receiveMaximum;

for ($i = 0; $i < 200; $i++) {
    $mqtt->publishWithOptions(
        'devices/42/telemetry',
        json_encode(['sequence' => $i]),
        1,
        false,
        new PublishOptions(
            topicAlias: 1,              // requires getConnectionInfo()->topicAliasMaximum >= 1
            messageExpiryInterval: 300, // queued messages expire 300 seconds after publishing
        )
    );
}

$mqtt->loop(true, true); // drain queued publishes as acknowledgements arrive
```

- **Receive Maximum (outbound)**: the broker's CONNACK Receive Maximum is a credit quota for concurrent
  unacknowledged QoS 1 and QoS 2 PUBLISH packets. When no credit is available, additional publishes
  are stored in the repository and sent in order as PUBACK/PUBCOMP or negative acknowledgements release
  credit. Non-publish packets do not consume credits. Reconnect replay respects the quota.
- **Receive Maximum (inbound)**: the client advertises its own `receiveMaximum` in CONNECT, but does not
  enforce that limit on inbound deliveries itself. The broker is responsible for obeying it.
- **Maximum Packet Size**: outbound packets are checked against the broker's CONNACK value on the
  complete encoded packet including the fixed header; a violation raises `ProtocolViolationException`
  before pending state is stored or hooks run. Inbound packets are checked against the client's
  configured `maximumPacketSize` as soon as the Remaining Length is decoded, before the packet body is
  buffered.
- **Topic aliases**: an outbound `PublishOptions::$topicAlias` must be between 1 and the broker's
  CONNACK `topicAliasMaximum`. A PUBLISH with a full topic and a topic alias establishes or replaces
  the mapping on the current connection; a PUBLISH with an empty topic and an established alias reuses
  the mapping and sends an alias-only packet. The client does not automatically send alias-only packets
  unless the connection opts into `OutboundTopicAliasPolicy` through
  `Mqtt5ConnectionOptions::$outboundTopicAliasPolicy`. With a policy enabled, the client assigns aliases
  from `1` up to `min(policy->maximumAliases, CONNACK topicAliasMaximum)`, sends the full topic with the
  alias on first use, and uses alias-only packets for later publishes of that topic on the same
  connection. When the alias capacity is exhausted, the least recently used automatically assigned alias
  is reused; manually assigned aliases from `PublishOptions::$topicAlias` are never evicted, and when no
  automatic alias can be assigned the publish falls back to a full-topic PUBLISH without an alias. If
  adding an alias to an establishing PUBLISH would exceed the broker's Maximum Packet Size, that publish
  also falls back to a full-topic packet without an alias. A publish with an explicit
  `PublishOptions::$topicAlias` always keeps the user-supplied alias behavior and is not automatically
  reassigned; its mapping is still reused by later automatic alias-only publishes for the same topic on
  that connection. Alias mappings are connection-scoped and reset on every connect/reconnect; queued and
  replayed publishes always store the full topic, so replay re-establishes mappings with the full topic and
  respects the newly negotiated `topicAliasMaximum`. Inbound aliases are validated against the client's
  `topicAliasMaximum` and resolved before topic matching, callbacks and QoS 2 pending storage. Alias 0,
  an unknown alias or an alias over the negotiated maximum is a protocol violation. If the broker
  negotiates a smaller maximum on reconnect, replayed publishes omit the no-longer-valid manual alias;
  automatic compression of publishes without a user-supplied alias works with the new capacity.
- **Message expiry**: `PublishOptions::$messageExpiryInterval` starts an absolute deadline when the
  message is first published. Queued publishes that expire are dropped and settled with an error;
  replayed or queued publishes that are still valid send the reduced remaining interval. Pending
  inbound QoS 2 messages also expire before PUBREL delivery.

### Enhanced authentication (AUTH)

`Mqtt5Client` supports MQTT 5 enhanced authentication and re-authentication through an authentication
handler. Pass it to the constructor (`authenticationHandler:`) or set it with
`setAuthenticationHandler(callable $handler)`. The handler receives an `AuthenticationChallenge` and
returns binary authentication data (`string`) for the next AUTH packet, or `null` to omit the
authentication data property.

```php
use PhpMqtt\Client\AuthenticationChallenge;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;

$mqtt = new Mqtt5Client(
    endpoint: Endpoint::createTcp('broker.example.com', 1883),
    clientId: 'client-id',
    authenticationHandler: function (
        AuthenticationChallenge $challenge
    ): ?string {
        // Compute the next binary authentication data for $challenge->authenticationMethod.
        return $nextProof;
    },
);

$mqtt->connect((new ConnectionSettings())->setMqtt5Options(
    new Mqtt5ConnectionOptions(
        cleanStart: true,
        authenticationMethod: 'SCRAM-SHA-1',
        authenticationData: $initialData
    )
));

// Re-authenticate an established connection later.
$mqtt->reauthenticate();
```

- Authentication method and authentication data are sent in CONNECT. Authentication data is treated as
  binary data and is never UTF-8 validated.
- The handler receives the method, binary server data, reason code, a re-authentication flag, the round
  number, reason string and user properties through `AuthenticationChallenge`.
- AUTH exchanges are bounded to 8 broker challenges during both the handshake and re-authentication.
  Exceeding the bound, a mismatched method, a missing handler or a handler exception aborts
  authentication with `Exceptions\EnhancedAuthenticationException`.
- Re-authentication requires an authentication method configured in `Mqtt5ConnectionOptions`. The
  initial re-authentication request invokes the handler with reason code `REAUTHENTICATE` and round 0;
  broker challenges use round 1 and above.
- Failed re-authentication closes the connection. A missing authentication method is reported as
  `Exceptions\ConfigurationInvalidException` without closing the connection.
- The client implements the AUTH exchange only; it does not provide built-in SASL mechanisms such as
  SCRAM or Kerberos. The application handler computes the credentials/proofs.
- Authentication data, passwords and raw MQTT packet bytes are never written to logs. The runtime logs
  byte counts only. Use a PSR-3 logger without packet-level debug capture if you proxy logs elsewhere.

### Client and server DISCONNECT

```php
use PhpMqtt\Client\DisconnectOptions;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\ServerDisconnect;
use PhpMqtt\Client\UserProperty;

$mqtt->registerServerDisconnectEventHandler(function (
    Mqtt5Client $client,
    ServerDisconnect $disconnect
): void {
    // The transport is already closed when this handler runs.
    // Automatic redirection is not supported; inspect the server reference and reconnect manually if desired.
    if ($disconnect->isRedirection()) {
        error_log(sprintf('Broker requested redirect to [%s]', $disconnect->serverReference ?? 'unknown'));
    }
});

$mqtt->disconnectWithOptions(new DisconnectOptions(
    reasonCode: ReasonCode::SUCCESS,
    sessionExpiryInterval: 0,
    reasonString: 'Application shutting down',
    userProperties: [new UserProperty('shutdown', 'graceful')],
));
```

- `disconnectWithOptions(new DisconnectOptions(...))` sends an MQTT 5 DISCONNECT with a client-valid
  reason code, optional session expiry override, reason string and user properties.
- `disconnect()` sends reason code `0x00` (Normal disconnection), which discards any configured will.
- `DISCONNECT_WITH_WILL_MESSAGE` (`0x04`) requests immediate will publication and requires a will
  configured in CONNECT (either `WillOptions` or the legacy last-will settings); otherwise the client
  raises `ProtocolViolationException` instead of sending an invalid DISCONNECT.
- A DISCONNECT received from the broker closes the transport, marks the client disconnected and is
  exposed through `getLastServerDisconnect()` and `registerServerDisconnectEventHandler()`. The
  `ServerDisconnect` value object carries the reason code, session expiry interval, reason string,
  user properties and server reference; `isRedirection()` identifies `USE_ANOTHER_SERVER` and
  `SERVER_MOVED`.
- Protocol violations in broker DISCONNECT packets (for example `DISCONNECT_WITH_WILL_MESSAGE`, a
  session expiry greater than the one requested in CONNECT, or a redirect reason without a server
  reference) close the connection and raise `ProtocolViolationException`.
- Server redirect codes (`USE_ANOTHER_SERVER`, `SERVER_MOVED`) and server references in CONNACK are
  exposed and logged as a warning. **Automatic redirection is intentionally not supported**: the client
  never connects to a server reference on its own. Applications decide manually whether and where to
  reconnect.

### Will properties and will delay

`WillOptions` maps to the MQTT 5 Will Properties section of CONNECT, including Will Delay Interval,
Payload Format Indicator, Message Expiry Interval, Content Type, Response Topic, Correlation Data and
user properties. The will payload is binary and is not UTF-8 validated.

```php
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\UserProperty;
use PhpMqtt\Client\WillOptions;

$settings = (new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(
    cleanStart: true,
    sessionExpiryInterval: 120,
    will: new WillOptions(
        topic: 'clients/42/status',
        payload: 'offline',
        qualityOfService: 1,
        retain: true,
        willDelayInterval: 30,
        contentType: 'text/plain',
        userProperties: [new UserProperty('client', '42')],
    ),
));

$mqtt = new Mqtt5Client(
    endpoint: Endpoint::createTcp('broker.example.com', 1883),
    clientId: 'client-42',
);
$mqtt->connect($settings);
```

- A normal DISCONNECT discards the will, including a delayed one.
- `DISCONNECT_WITH_WILL_MESSAGE` publishes the will immediately and overrides the will delay.
- A reconnect with the same client identifier before the will delay elapses causes the broker to
  cancel the delayed will; automatic reconnects always resume the session with Clean Start 0.
- A will delay longer than the session expiry interval is cut short by session expiry, and a zero
  session expiry interval causes the broker to ignore the will delay.
  `WillOptions::getEffectiveWillDelayInterval($sessionExpiryInterval)` computes this effective delay
  for callers: `min(willDelayInterval, sessionExpiryInterval)`, or 0 when the session expiry interval
  is zero. The broker enforces the delay; the helper makes the interaction explicit.

### Malformed or protocol-violating broker behavior

Malformed packets, invalid properties or reason codes, broker-sent client-only control packets
(CONNECT, SUBSCRIBE, UNSUBSCRIBE, PINGREQ, additional CONNACK, AUTH without a configured
authentication method) and other protocol
violations raise `Exceptions\ProtocolViolationException` (or `Exceptions\InvalidMessageException`) and
close the transport before the exception is rethrown. The client never continues operating on corrupted
protocol state; a subsequent operation requires an explicit `connect()` call.

### Unsupported and deferred MQTT 5 features

The MQTT 5 implementation deliberately stops at the boundary below. Do not rely on these features:

1. **Automatic server redirection.** `USE_ANOTHER_SERVER`, `SERVER_MOVED` and CONNACK server references
   are exposed and logged as warnings, but never followed automatically. Reconnect manually to the
   server reference if your application wants to follow it. A redirect DISCONNECT without a server
   reference is treated as a protocol violation.
2. **Built-in enhanced authentication mechanisms.** The client implements the AUTH exchange, round
   bound and re-authentication flow, but ships no SCRAM, Kerberos or other mechanism. You must provide
   an authentication handler.
3. **Payload Format Indicator payload validation.** The property is sent and received as a property,
   but the client does not validate that payloads marked UTF-8 are valid UTF-8, and it does not reject
   malformed payloads.
4. **Inbound Receive Maximum enforcement.** The client advertises its `receiveMaximum` in CONNECT but
   does not count or throttle inbound QoS 1/2 PUBLISH packets itself. The broker must comply with the
   advertised limit.
5. **Durable session state across process restarts.** `SqliteRepository` and `RedisRepository` (see
   [Durable session storage](#durable-session-storage)) persist pending QoS 1/2 flows, packet
   identifiers, subscriptions and session metadata and need the optional `pdo_sqlite` extension or
   `ext-redis` extension respectively. The default `MemoryRepository` is process-local: with it,
   pending flows and subscriptions do not survive when the PHP process exits.
6. **Outbound topic-alias compression.** Manual alias-only publishes require an alias established on
   the current connection, and automatic compression is opt-in through
   `Mqtt5ConnectionOptions::$outboundTopicAliasPolicy`. Automatic mappings are connection-scoped in
   memory: they are not persisted across reconnects or restarts, and they use the smaller of the
   policy's `maximumAliases` and the broker's CONNACK `topicAliasMaximum`. When the broker advertises no
   alias capacity, when all aliases within the limit are occupied by manual mappings, or when adding an
   alias would exceed the Maximum Packet Size, the client falls back to a full-topic PUBLISH without an
   alias. There is no per-message switch to disable aliases entirely while the policy is enabled;
   supplying `PublishOptions::$topicAlias` bypasses automatic assignment for that publish and keeps the
   user-supplied alias.
7. **Request/response helpers.** Response Topic and Correlation Data are pass-through properties. The
   client provides no helper API or synchronous request/response method; use the manual pattern in
   [Request/response without a helper API](#requestresponse-without-a-helper-api) if needed.
8. **Other MQTT 5 features not listed in the [support matrix](#mqtt-5-support-matrix).** If a feature
   is not explicitly listed there, treat it as unsupported.

### MQTT 5 value objects

MQTT 5 option, property and message value objects are immutable with `readonly` properties and validate
their inputs on construction (throwing `InvalidArgumentException` for invalid ranges, topic syntax,
wildcard use or invalid user property entries). Some checks that require complete packet context
(such as full MQTT UTF-8 validity and shared-subscription syntax) are additionally enforced by the
wire codec when a packet is encoded.

- `PublishOptions`: payload format indicator, message expiry interval, content type, response topic,
  correlation data, user properties and topic alias.
- `OutboundTopicAliasPolicy`: opt-in automatic outbound topic-alias assignment policy with a
  configurable `maximumAliases` (1 to 65535) bounded by the broker's negotiated `topicAliasMaximum`.
- `PublishProperties`: typed properties of a received PUBLISH packet, including subscription identifiers.
- `SubscribeOptions` / `SubscriptionOptions`: a subscribe request is a list of per-subscription options;
  each subscription carries its topic filter, callback, QoS, no local, retain as published, retain
  handling, subscription identifier and user properties.
- `UnsubscribeOptions`: one or more topic filters plus optional UNSUBSCRIBE user properties.
- `Mqtt5ConnectionOptions`: clean start, session expiry interval, receive maximum, maximum packet size,
  topic alias maximum, request response/problem information, user properties, authentication method/data
  and optional will options and outbound topic-alias policy. It is composed into shared `ConnectionSettings` with `setMqtt5Options()`;
  `Mqtt3Client` rejects MQTT 5 options as invalid configuration.
- `WillOptions`: will topic, binary payload, QoS, retain, will delay interval and typed will properties.
  `getEffectiveWillDelayInterval()` reports the delay that is effective for a session expiry interval.
- `DisconnectOptions`: reason code, optional session expiry override, reason string and user properties.
  The reason code is validated against the client-to-server DISCONNECT codes defined by MQTT 5.0.
- `ServerDisconnect`: reason code, session expiry interval, reason string, user properties and server
  reference of a DISCONNECT packet received from the broker. Server references are exposed but never
  followed automatically; `isRedirection()` identifies redirect reason codes.
- `AuthenticationChallenge`: enhanced authentication context passed to the authentication handler
  (method, binary authentication data, reason code, re-authentication flag, round, reason string and
  user properties).
- `ReceivedMessage` / `MessageContext`: received topic, payload, QoS, DUP, retain, packet identifier,
  typed `PublishProperties`, and the subscription identifiers and matched wildcards of the matching
  subscription.
- `ConnectionInfo`: negotiated CONNACK capabilities and effective defaults (session present, reason code,
  assigned client identifier, server keep alive, receive maximum, maximum packet size/QoS, retain,
  topic alias maximum, wildcard/shared/subscription identifier availability, session expiry, server
  reference, authentication data, response information, reason string and user properties).
- `ReasonCode`, `PayloadFormatIndicator`, `RetainHandling`: native MQTT 5 enums. `ReasonCode` exposes
  `isSuccess()`, `isError()`, `isValidForClientDisconnect()` and `isValidForServerDisconnect()`.
- `AcknowledgementResult` / `AcknowledgementHandle`: asynchronous broker acknowledgements are reported
  through a handle settled by the protocol driver. `onComplete()` callbacks run exactly once with the
  final result, including negative acknowledgements; callbacks registered after settlement run immediately.
- `TopicFilterResult`: per-filter SUBACK/UNSUBACK result (`topicFilter`, `reasonCode`, `isSuccess()`,
  `isError()`).
- `UserProperty`: name/value pair preserving multiple entries with the same name.

### Internal protocol seams (not public API)

The following interfaces live in `PhpMqtt\Client\Protocol`, are marked `@internal` and are intentionally
not part of the supported public API:

- `Packet`: typed packet marker exposing `getType(): MessageType`.
- `PacketCodec`: stateless encoder/decoder between typed packets and full wire bytes, including
  `tryDecode()` with required-byte reporting for incomplete buffers. Packet/direction specific property
  and reason code validation belongs here; connection state must not.
- `ProtocolDriver`: MQTT 5 state machine seam called by `Mqtt5Client` for connect handshake,
  disconnect, publish, subscribe, unsubscribe and loop iterations. It returns acknowledgement handles
  instead of blocking the synchronous loop and works on an already opened transport.
- `Session`: per-connection state seam for negotiated `ConnectionInfo`, packet identifier allocation,
  connection state and connection-scoped state such as topic aliases. Sessions are rebuilt on reconnect.

The shared `Contracts\Transport` / `Contracts\Clock` seams remain injectable through the `Mqtt5Client`
constructor. Deterministic test doubles live in `tests/Fakes` (`FakeTransport`, `FakeClock`,
`FakePacket`, `FakePacketCodec`, `FakeProtocolDriver`, `FakeSession`) and unit tests cover both the
public value objects and the seam contracts. The scripted MQTT 5 peer, independent wire helpers and
raw-socket broker connection used by protocol edge-case tests live in `tests/Harness`; see
[Developing & Testing](#developing--testing) for details.

## MQTT 3 client usage

The following examples use `Mqtt3Client` (MQTT 3.1 and 3.1.1). For MQTT 5, see
[MQTT 5 support](#mqtt-5-support). Only a few basic examples are given; for more elaborate examples,
have a look at the [`examples` folder](https://github.com/php-mqtt/client/tree/master/examples) in this repository.

### Publish

A very basic publish example using QoS 0 requires only three steps: connect, publish and disconnect

```php
$server   = 'some-broker.example.com';
$port     = 1883;
$clientId = 'test-publisher';

$mqtt = new \PhpMqtt\Client\Mqtt3Client(\PhpMqtt\Client\Endpoint::createTcp($server, $port), $clientId);
$mqtt->connect();
$mqtt->publish('php-mqtt/client/test', 'Hello World!', 0);
$mqtt->disconnect();
```

If you do not want to pass a `$clientId`, a random one will be generated for you. This will basically force a clean session implicitly.

Be also aware that most of the methods can throw exceptions. The above example does not add any exception handling for brevity.

Be aware that for publications with QoS levels 1 or 2 a later call to `loop` method is required in order for the additional acknowledgement messages from the broker to be correctly processed. Not doing so will avoid QoS 2 from being delivered at all and QoS 1 messages might or might not arrive depending on specific broker implementation details.

An example:

```php
$server   = 'some-broker.example.com';
$port     = 1883;
$clientId = 'test-publisher';

$mqtt = new \PhpMqtt\Client\Mqtt3Client(\PhpMqtt\Client\Endpoint::createTcp($server, $port), $clientId);
$mqtt->connect();
$mqtt->publish('php-mqtt/client/test', 'Hello Exactly Once World!', 2);
// The third optional parameter is a queue wait limit in seconds for loop(true, true).
$mqtt->loop(true, true);
$mqtt->disconnect();
```

### Subscribe

Subscribing is a little more complex than publishing as it requires to run an event loop which reads, parses and handles messages from the broker:

```php
$server   = 'some-broker.example.com';
$port     = 1883;
$clientId = 'test-subscriber';

$mqtt = new \PhpMqtt\Client\Mqtt3Client(\PhpMqtt\Client\Endpoint::createTcp($server, $port), $clientId);
$mqtt->connect();
$mqtt->subscribe('php-mqtt/client/test', function ($topic, $message, $retained, $matchedWildcards) {
    echo sprintf("Received message on topic [%s]: %s\n", $topic, $message);
}, 0);
$mqtt->loop(true);
$mqtt->disconnect();
```

While the loop is active, you can use `$mqtt->interrupt()` to send an interrupt signal to the loop.
This will terminate the loop before it starts its next iteration. You can call this method using `pcntl_signal(SIGINT, $handler)` for example:

```php
pcntl_async_signals(true);

$clientId = 'test-subscriber';

$mqtt = new \PhpMqtt\Client\Mqtt3Client(\PhpMqtt\Client\Endpoint::createTcp($server, $port), $clientId);
pcntl_signal(SIGINT, function (int $signal, $info) use ($mqtt) {
    $mqtt->interrupt();
});
$mqtt->connect();
$mqtt->subscribe('php-mqtt/client/test', function ($topic, $message, $retained, $matchedWildcards) {
    echo sprintf("Received message on topic [%s]: %s\n", $topic, $message);
}, 0);
$mqtt->loop(true);
$mqtt->disconnect();
```

### Subscription Callbacks

Subscription callbacks run synchronously inside the client loop. While a callback is running, the client cannot process other messages, send keep-alive pings, resend pending messages, or handle broker acknowledgements.

Keep callbacks short and non-blocking. Prefer writing the message to a durable queue or database and processing it in a separate worker. Avoid slow network calls, sleeps, long-running CPU work, or database operations without timeouts inside a callback. Do not call `loop()` or `loopOnce()` or change the connection from inside a callback.

Exceptions thrown by a callback are caught and logged so that other subscriptions and the client itself keep running. Callbacks are responsible for their own retries, fallback paths, and durability; a failed callback is not retried by the client.

For QoS 1 messages, the client sends PUBACK only after all matching subscription callbacks and message received hooks have run. Slow callbacks therefore delay the acknowledgement and can cause the broker to resend the message. Because QoS 1 delivery is at-least-once, callbacks must be idempotent and tolerate duplicate deliveries.

These rules apply to both clients. On `Mqtt5Client`, callbacks additionally receive `MessageContext` as fifth argument and message received hooks as sixth argument (see [MQTT 5 support](#mqtt-5-support)).

### Client Settings

The `Mqtt3Client` takes an `Endpoint` as its first parameter and the client id as its second parameter.
Create the endpoint with `Endpoint::createTcp()`, `Endpoint::createTls()`, `Endpoint::createWebSocket()`
or `Endpoint::createSecureWebSocket()` (or by constructing `Endpoint` directly).
As third parameter, the MQTT 3 protocol version can be passed as `Mqtt3ProtocolVersion` enum:
`Mqtt3ProtocolVersion::MQTT_3_1` (default) or `Mqtt3ProtocolVersion::MQTT_3_1_1`.
The `repository` parameter accepts a repository (`MemoryRepository` by default, `SqliteRepository` or
`RedisRepository` for durable session state, or a custom `Contracts\Repository` implementation).
The `logger` parameter accepts any PSR-3 logger; if none is given, a null logger is used instead.
For deterministic tests, `transport` accepts a `Transport` or `TransportFactory` (the default transport
factory is used when omitted), and `clock` accepts a `Clock` implementation.

Example:

```php
$logger = new \Psr\Log\NullLogger(); // any Psr\Log\LoggerInterface implementation

$mqtt = new \PhpMqtt\Client\Mqtt3Client(
    endpoint: \PhpMqtt\Client\Endpoint::createTcp($server, $port),
    clientId: $clientId,
    protocol: \PhpMqtt\Client\Mqtt3ProtocolVersion::MQTT_3_1_1,
    repository: new \PhpMqtt\Client\Repositories\MemoryRepository(),
    logger: $logger,
);
```

The `Mqtt5Client` constructor has the same argument order (with `Mqtt5ProtocolVersion` as `protocol`),
plus an optional `driver` (`ProtocolDriver` test seam) and `authenticationHandler`; see
[MQTT 5 support](#mqtt-5-support). All remaining argument names and positions are shared by both
clients.

### Connection Settings

The `connect()` method of the `Mqtt3Client` takes two optional parameters:

1. A `ConnectionSettings` instance
2. A `boolean` flag indicating whether a clean session should be requested (a random client id does this implicitly)

TLS is configured on the `Endpoint` and its `TlsSettings`, not on `ConnectionSettings`. Example:

```php
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\TlsSettings;

$mqtt = new \PhpMqtt\Client\Mqtt3Client(
    endpoint: Endpoint::createTls(
        host: $server,
        port: 8883,
        tls: new TlsSettings(allowSelfSigned: true),
    ),
    clientId: $clientId,
);

$connectionSettings = (new \PhpMqtt\Client\ConnectionSettings)
    ->setConnectTimeout(3);

$mqtt->connect($connectionSettings, true);
```

The `ConnectionSettings` class provides a few non-TLS settings through a fluent interface. The type itself is immutable,
and a new `ConnectionSettings` instance will be created for each added option.
This also prevents changes to the connection settings after a connection has been established.

For MQTT 5 specific connection options (Clean Start, Session Expiry Interval, Receive Maximum, Maximum
Packet Size, Topic Alias Maximum, authentication and wills) use `setMqtt5Options()` as described in
[Connection options and sessions](#connection-options-and-sessions). `Mqtt3Client` rejects settings
that contain MQTT 5 options.

The following is a complete list of options with their respective default:

```php
$connectionSettings = (new \PhpMqtt\Client\ConnectionSettings)

    // The username used for authentication when connecting to the broker.
    ->setUsername(null)

    // The password used for authentication when connecting to the broker.
    ->setPassword(null)

    // Whether to use a blocking socket when publishing messages or not.
    // Normally, this setting can be ignored. When publishing large messages with multiple kilobytes in size,
    // a blocking socket may be required if the receipt buffer of the broker is not large enough.
    //
    // Note: This setting has no effect on subscriptions, only on the publishing of messages.
    ->useBlockingSocket(false)

    // The connect timeout defines the maximum amount of seconds the client will try to establish
    // a socket connection with the broker. The value cannot be less than 1 second.
    ->setConnectTimeout(60)

    // The socket timeout is the maximum amount of idle time in seconds for the socket connection.
    // If no data is read or sent for the given amount of seconds, the socket will be closed.
    // The value cannot be less than 1 second.
    ->setSocketTimeout(5)

    // The resend timeout is the number of seconds the client will wait before sending a duplicate
    // of pending messages without acknowledgement. The value cannot be less than 1 second.
    ->setResendTimeout(10)

    // This flag determines whether the client will try to reconnect automatically
    // if it notices a disconnect while sending data.
    // The setting cannot be used together with the clean session flag.
    ->setReconnectAutomatically(false)

    // Defines the maximum number of reconnect attempts until the client gives up.
    // This setting is only relevant if setReconnectAutomatically() is set to true.
    ->setMaxReconnectAttempts(3)

    // Defines the delay between reconnect attempts in milliseconds.
    // This setting is only relevant if setReconnectAutomatically() is set to true.
    ->setDelayBetweenReconnectAttempts(0)

    // The keep alive interval is the number of seconds the client will wait without sending a message
    // until it sends a keep alive signal (ping) to the broker. The value cannot be less than 1 second
    // and may not be higher than 65535 seconds. A reasonable value is 10 seconds (the default).
    ->setKeepAliveInterval(10)

    // If the broker should publish a last will message in the name of the client when the client
    // disconnects abruptly, this setting defines the topic on which the message will be published.
    //
    // A last will message will only be published if both this setting as well as the last will
    // message are configured.
    ->setLastWillTopic(null)

    // If the broker should publish a last will message in the name of the client when the client
    // disconnects abruptly, this setting defines the message which will be published.
    //
    // A last will message will only be published if both this setting as well as the last will
    // topic are configured.
    ->setLastWillMessage(null)

    // The quality of service level the last will message of the client will be published with,
    // if it gets triggered.
    ->setLastWillQualityOfService(0)

    // This flag determines if the last will message of the client will be retained, if it gets
    // triggered. Using this setting can be handy to signal that a client is offline by publishing
    // a retained offline state in the last will and an online state as first message on connect.
    ->setRetainLastWill(false)

    // TLS is not configured through ConnectionSettings. Use Endpoint::createTls() or
    // Endpoint::createSecureWebSocket() with a TlsSettings instance instead.

    // Optional HTTP CONNECT proxy used to tunnel the broker connection.
    // Supports plain TCP proxies with optional HTTP Basic authentication.
    ->setProxy(null);
```

### Hooks

The client includes a flexible and powerful hook system to allow custom behaviors during different stages of the MQTT lifecycle. Hooks are registered using closures and can be added or removed dynamically at runtime.

> 💡 All hooks receive the concrete MQTT client instance (`Mqtt3Client` or `Mqtt5Client`) as their first argument, allowing full access to the client's capabilities from within the hook.

> 💡 Each hook is executed in a `try-catch` block to ensure no individual exception can crash the loop or hook processing.

> 💡 `Mqtt5Client` exposes the same hook registration methods plus `registerServerDisconnectEventHandler()` / `unregisterServerDisconnectEventHandler()`. On MQTT 5, message received hooks receive a sixth `MessageContext` argument.

#### Loop Event Hooks

Called on each iteration of the MQTT client's loop. This hook is especially useful to implement timeouts or other deadlock-prevention logic.

##### Register

```php
$callback = function (Mqtt3Client $mqtt, float $elapsedTime) {
    echo "Running for {$elapsedTime} seconds already.";
};

$mqtt->registerLoopEventHandler($callback);
```

##### Unregister

```php
$mqtt->unregisterLoopEventHandler($callback); // Unregister specific event handler
$mqtt->unregisterLoopEventHandler(); // Unregister all event handlers
```

#### Publish Event Hooks

Triggered every time a message is published to the broker. This hook is useful to implement centralized logging or metrics.

##### Register

```php
$callback = function (
    Mqtt3Client $mqtt,
    string $topic,
    string $message,
    ?int $messageId,
    int $qualityOfService,
    bool $retain
) {
    echo "Published to [{$topic}]: {$message}";
};

$mqtt->registerPublishEventHandler($callback);
```

##### Unregister

```php
$mqtt->unregisterPublishEventHandler($callback); // Unregister specific event handler
$mqtt->unregisterPublishEventHandler(); // Unregister all event handlers
```

#### Message Received Hooks

Executed when a message is received from the broker as part of a subscription. This hook is useful to implement centralized logging or metrics.

##### Register

```php
$callback = function (
    Mqtt3Client $mqtt,
    string $topic,
    string $message,
    int $qualityOfService,
    bool $retained
) {
    echo "Message on [{$topic}]: {$message}";
};

$mqtt->registerMessageReceivedEventHandler($callback);
```

##### Unregister

```php
$mqtt->unregisterMessageReceivedEventHandler($callback); // Unregister specific event handler
$mqtt->unregisterMessageReceivedEventHandler(); // Unregister all event handlers
```

#### Connected Hooks

Invoked when the client connects to the broker (initial or auto-reconnect).

##### Register

```php
$callback = function (Mqtt3Client $mqtt, bool $isAutoReconnect) {
    echo $isAutoReconnect ? "Auto-reconnected!" : "Connected!";
};

$mqtt->registerConnectedEventHandler($callback);
```

##### Unregister

```php
$mqtt->unregisterConnectedEventHandler($callback); // Unregister specific event handler
$mqtt->unregisterConnectedEventHandler(); // Unregister all event handlers
```

## Limitations

### MQTT 3 and MQTT 5 (both clients)

- Message flows with a QoS level higher than 0 are not persisted with the default in-memory repository.
  Use `SqliteRepository` (requires `pdo_sqlite`) or `RedisRepository` (requires `ext-redis` and an
  injected `\Redis` client) for durable session state across restarts, or use the clean session flag
  when old data can be discarded. The clean session flag tells the broker to treat the connection as
  new and also resets the registered repository.
- Subscription callbacks and hooks run synchronously inside the client loop. While a callback is running, the client cannot process other messages, send keep-alive pings, resend pending messages, or handle acknowledgements. Keep callbacks short, idempotent and non-blocking; QoS 1 delivery is at-least-once.
- Pending QoS 1/2 flows, subscriptions and packet identifiers live in the repository. With the default
  `MemoryRepository` they are lost when the PHP process exits.
- HTTP `CONNECT` proxy connections are plain TCP only. TLS-to-proxy connections (HTTPS proxies) are
  intentionally not supported because combining them with end-to-end broker TLS would require nested
  TLS, which PHP's stream layer does not support.

### MQTT 3

- Clean session is sent to the broker, but the client has no persistence for QoS 2 messages; the default
  in-memory repository resets with the clean session flag.
- Automatic reconnect cannot be combined with the clean session flag on `Mqtt3Client`; this restriction
  does not apply to `Mqtt5Client`, whose automatic reconnects always use Clean Start 0.
- "Resend timeout" applies to the client's own unacknowledged outgoing PUBLISH/SUBSCRIBE/UNSUBSCRIBE
  packets; it is not a server-side retry timeout.

### MQTT 5

See [Unsupported and deferred MQTT 5 features](#unsupported-and-deferred-mqtt-5-features) for the full
boundary. In addition:

- The default `Mqtt5ConnectionOptions` use Clean Start `false` and Session Expiry Interval `0`. With
  session expiry `0` the broker discards the session on disconnect, so no session state survives a
  reconnect unless you configure a non-zero `sessionExpiryInterval`. A random generated client id also
  makes session resumption impossible; pass a stable client id if you rely on sessions.
- `receiveMaximum`, `maximumPacketSize` and `topicAliasMaximum` in `Mqtt5ConnectionOptions` describe
  what the client accepts from the broker. They do not limit the client's outbound traffic; outbound
  limits come from the broker's CONNACK (and message expiry from `PublishOptions`).
- Topic aliases are validated and sent. By default the client includes the topic name in outbound
  PUBLISH packets; automatic alias assignment and alias-only compression are opt-in through
  `Mqtt5ConnectionOptions::$outboundTopicAliasPolicy` (`OutboundTopicAliasPolicy`).
- Enhanced authentication requires an application-supplied handler; no SASL mechanisms are bundled.
- Automatic server redirection is not supported. Reconnect manually if you decide to follow a server
  reference.
- Payload Format Indicator is passed through as a property and is not validated against the payload.
- Only `MemoryRepository`, `SqliteRepository` and `RedisRepository` ship with the package; other durable
  backends need a custom `Repository` implementation. `SqliteRepository` requires `pdo_sqlite`;
  `RedisRepository` requires `ext-redis`.

## Laravel wrapper and 4.x release notes

### Laravel wrapper impact

The Laravel integration [`php-mqtt/laravel-client`](https://github.com/php-mqtt/laravel-client) is a
separate package. A wrapper release compatible with v4 must update its bindings and configuration to
the v4 API:

- Bind `PhpMqtt\Client\Mqtt3Client` (and optionally `Mqtt5Client`) instead of the removed 2.x
  `MqttClient` class, while keeping the shared `Contracts\MqttClient` type where appropriate.
- Build an `Endpoint` from connection config. A `tls`/`use_tls` flag maps to `EndpointScheme::TLS`
  (or `EndpointScheme::WSS` for WebSocket connections), and the existing certificate, peer
  verification, ALPN and crypto-method settings map to `TlsSettings` named arguments.
- Map a WebSocket connection URL/scheme to `EndpointScheme::WS`/`WSS` with `webSocketPath` and
  `webSocketHeaders`. Proxy configuration stays on `ConnectionSettings::setProxy(new ProxySettings(...))`.
- A custom wrapper repository must implement the redesigned v4 `Contracts\Repository` contract.

Laravel applications using an older wrapper release that still requires `php-mqtt/client: ^2.1` should
stay on that 2.x constraint until a v4-compatible wrapper release is published; do not force v4
underneath a wrapper that still instantiates `PhpMqtt\Client\MqttClient` or configures TLS through
`ConnectionSettings`. Laravel applications can also use `Mqtt3Client`/`Mqtt5Client` directly without the
wrapper.

### Release notes for v4.0.0 (unreleased)

- **Breaking version.** Version 4 replaces host/port constructor arguments with an immutable `Endpoint`,
  moves all TLS configuration from `ConnectionSettings` to `TlsSettings`, changes built-in transport
  constructors to `(Endpoint, LoggerInterface, Clock)`, adds the `TransportFactory` seam, removes the
  never-released `createWithWebSockets()` factories, and redesigns the `Repository` contract around
  immutable persistence records and explicit atomic transitions. See
  [MIGRATE_2.x_to_4.x.md](MIGRATE_2.x_to_4.x.md).
- **First release with WebSocket and proxy support.** `ws`/`wss` endpoints, `WebSocketTransport` and
  HTTP `CONNECT` proxy support were present only on unreleased 3.x development branches before v4.
  They ship in their endpoint-based form; there was no released `createWithWebSockets()` API to
  deprecate.
- **Durable repositories.** `Repositories\SqliteRepository` and `Repositories\RedisRepository` join the
  default `MemoryRepository` and implement the v4 repository contract.
- **Additive MQTT 5 changes.** Automatic outbound topic aliases via `OutboundTopicAliasPolicy`,
  corrected alias-only publishing, and specification validation fixes. Request/response helpers were
  evaluated and deferred beyond the initial v4 release; the README documents the manual pattern.
- **Release after CI is green.** Require PHPCS plus the `Unit`, `Feature` and `Mqtt5Feature` suites on
  PHP 8.3–8.6 (see [Continuous Integration](#continuous-integration)), then move the `Unreleased`
  section of [CHANGELOG.md](CHANGELOG.md) to `v4.0.0` with the release date and tag the release. Keep
  the changelog heading `Unreleased` until the final tag.

## Developing & Testing

### Certificates (TLS)

To run the tests (especially the TLS tests), you will need to create certificates. A command has been provided for this:

```sh
sh create-certificates.sh
```

This will create all required certificates in the `.ci/tls/` directory. The same script is used for continuous integration as well.
Make sure the certificates are readable by the broker container (`chmod a+r .ci/tls/*`).

### MQTT Broker, Redis and Proxy for Testing

Running the broker-backed tests expects an MQTT broker and HTTP CONNECT proxy to be running; Redis
repository and persistent-session tests also expect a Redis server on `127.0.0.1:6379`. The full
suite, including the MQTT 5 feature tests, requires an MQTT 5-capable broker such as Mosquitto 2.x or
EMQX 6.x. The repository provides a `docker-compose.yml` that starts Mosquitto, Redis 8 and Tinyproxy:

```sh
sh create-certificates.sh
chmod a+r .ci/tls/*

docker compose up --detach --wait
```

When run from the project directory, this spawns a Mosquitto MQTT broker configured with the generated
TLS certificates and a custom configuration, Redis 8 (`redis:8.12.2-alpine`) with persistence disabled
for test isolation and latency-sensitive contract tests, and a Tinyproxy HTTP CONNECT proxy on
`127.0.0.1:3128` with Basic auth. Ports `9001` and `9002` expose the WebSocket and secure WebSocket
listeners used by the WebSocket feature tests. The proxy and Redis listen on the host network so its
`CONNECT` target `localhost` reaches the broker's published ports and tests reach Redis without a
port-proxy hop. Wait for the health checks before running tests. To stop and remove all containers when
finished, run `docker compose down`.

For legacy MQTT 3 coverage, select the older image through the compose image override:

```sh
MQTT_BROKER_IMAGE=eclipse-mosquitto:1.6-openssl docker compose up --detach --wait
```

Mosquitto 1.6 does not support MQTT 5, so only the MQTT 3 suites can run against it.

### Test Suites

Tests are split into explicit PHPUnit test suites so MQTT 5 coverage is selected rather than silently skipped:

| Command | Test suites | Broker requirement |
| --- | --- | --- |
| `composer test:unit` | `Unit` | None (no broker or external network; proxy tests bind loopback peers) |
| `composer test:feature` | `Feature` (MQTT 3 broker tests) | Mosquitto 1.6 or 2.x |
| `composer test:mqtt5` | `Mqtt5Feature` (MQTT 5 broker tests) | Mosquitto 2.x or EMQX 6.x |
| `composer test:mqtt3` | `Unit` + `Feature` | Mosquitto 1.6 or 2.x |
| `composer test:all` | `Unit` + `Feature` + `Mqtt5Feature` | Mosquitto 2.x or EMQX 6.x |
| `composer test:cs` | PHPCS code style | None |
| `composer test` | `test:cs` + `test:all` | Mosquitto 2.x or EMQX 6.x |

MQTT 5 feature tests live in `tests/Feature/Mqtt5` and are excluded from the `Feature` suite. They are
selected through the `Mqtt5Feature` suite instead of being skipped at runtime, so a missing broker or a
broker without MQTT 5 support fails the run loudly. The `Unit` suite never needs a broker and is the
fastest way to verify protocol logic and the test harness.

A typical local verification against Mosquitto 2.1.2 is:

```sh
composer test:cs
composer test:unit
composer test:mqtt3
composer test:mqtt5
```

### Deterministic MQTT 5 Test Harness

`tests/Harness` contains infrastructure for deterministic MQTT 5 protocol edge-case tests:

- `Mqtt5Wire`: independent MQTT 5 wire encoders/decoders (variable byte integers, properties, CONNECT,
  CONNACK, PUBLISH, acknowledgements, SUBSCRIBE/SUBACK, UNSUBSCRIBE/UNSUBACK, PING, DISCONNECT, AUTH).
  It does not use the production codec, so golden vectors and scripted peer responses stay independent
  of the implementation under test.
- `ScriptedPeer`: an in-memory broker peer with configurable CONNACK capabilities (session present,
  receive maximum, maximum packet size, topic alias maximum, maximum QoS, retain/wildcard/shared
  availability, server keep-alive, assigned client identifier, server reference), negative
  acknowledgements, AUTH and server DISCONNECT packets, client- and server-side topic aliases,
  connection drops, failed reconnect attempts and per-connection scripts.
- `FakePeerTransport`: a `Contracts\Transport` implementation backed by `ScriptedPeer`. It can fragment
  responses into arbitrary chunk sizes (`queueReadChunks()`, `setMaxReadSize()`), coalesce multiple
  packets into one read, reassemble fragmented client writes and fail blocking reads deterministically
  instead of waiting on wall-clock time.
- `BrokerConnection`: a minimal raw-socket MQTT 5 connection used by the broker feature tests.
- `tests/Fakes/FakeClock`: a controllable `Contracts\Clock` implementation. `advance()`,
  `advanceMilliseconds()`, `advanceMicroseconds()` and `setNow()` move time without sleeping, while
  `sleeps` records every requested sleep and `totalSleptMicroseconds()` returns the total. Retry,
  keep-alive, message-expiry and will-delay tests should use this clock instead of real `usleep()` calls.

Example scripted peer setup:

```php
$peer = new \Tests\Harness\ScriptedPeer();
$peer->connackProperties = ['receiveMaximum' => 10, 'topicAliasMaximum' => 4];
$peer->publishAckReasonCode = 0x10; // No matching subscribers

$transport = new \Tests\Harness\FakePeerTransport($peer);
$transport->queueReadChunks(1, 2, 1); // deliver the next response fragmented

$clock = new \Tests\Fakes\FakeClock(1_700_000_000.0);
// Pass $transport and $clock to Mqtt5Client or ClientRuntime, then drive the loop.
```

### Continuous Integration

The GitHub Actions workflow runs on pushes to `master` and on pull requests. Its matrix covers PHP 8.3
through 8.6 against Mosquitto 1.6 and 2.1, and a separate PHP 8.4 job covers MQTT 5 against EMQX 6.3.4:

- PHPCS runs for every matrix entry.
- Mosquitto 1.6 jobs run the MQTT 3 suites (`Unit` + `Feature`) via `composer test:ci:mqtt3`.
- Mosquitto 2.1 jobs run the MQTT 3 suites plus the MQTT 5 suite (`Unit` + `Feature` + `Mqtt5Feature`)
  via `composer test:ci:mqtt5`.
- The EMQX 6.3.4 job runs the MQTT 3 suites plus the MQTT 5 suite (`Unit` + `Feature` + `Mqtt5Feature`)
  via `composer test:ci:mqtt5`, including both TLS listeners configured in `.ci/emqx.conf`.
- MQTT 5 tests are not expected to pass against Mosquitto 1.6, which is why they are selected only in
  the Mosquitto 2.1 jobs and the separate EMQX job. A missing broker or an MQTT 3-only broker fails the
  MQTT 5 suite loudly; it is never silently skipped.
- The workflow generates TLS certificates with `create-certificates.sh`, starts the compose-managed
  Mosquitto broker and Tinyproxy HTTP CONNECT proxy for the Mosquitto matrix (and starts Tinyproxy
  alongside EMQX), waits for their health checks/listeners, and has a 20-minute job timeout. Fail-fast
  is disabled for the Mosquitto matrix.

### Optional External Broker Tests

The broker-backed suites read their endpoints from the environment variables defined in `phpunit.xml`.
To run against an external or remote MQTT 5-capable broker instead of the local Docker container, override
the variables on the command line, for example:

```sh
MQTT_BROKER_HOST=broker.example.com \
MQTT_BROKER_PORT=1883 \
MQTT_BROKER_PORT_WITH_AUTHENTICATION=1884 \
composer test:mqtt5
```

TLS and authenticated tests require matching endpoints and credentials; set `SKIP_TLS_TESTS=true` if the
external broker does not expose the TLS listeners. External broker runs are opt-in and are not part of
the default CI matrix. Proxy feature tests use the `MQTT_BROKER_PROXY_*` variables defined in
`phpunit.xml`; set `MQTT_BROKER_PROXY_HOST=` and `MQTT_BROKER_PROXY_PORT=0` when testing an external
broker without a proxy to skip them.

## License

`php-mqtt/client` is open-sourced software licensed under the [MIT license](LICENSE.md).
