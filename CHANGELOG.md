# Changelog

## Unreleased

### Breaking Changes

- The `Repository` contract was redesigned around immutable `PhpMqtt\Client\Persistence` records, session
  descriptors, UTC microsecond timestamps and explicit atomic state transitions. Custom `Repository`
  implementations must be rewritten. The root-level `PendingMessage`, `PublishedMessage`,
  `PendingIncomingPublish`, `SubscribeRequest` and `UnsubscribeRequest` classes were removed, as were
  `PendingMessageAlreadyExistsException` and `PendingMessageNotFoundException`; see
  `MIGRATE_2.x_to_4.x.md`. Subscription callbacks are process-local runtime state and are never persisted:
  re-bind them through declarative `subscribe()` calls after a process restart. Delivery is at-least-once
  and callbacks must tolerate duplicate deliveries.
- `Mqtt3Client` and `Mqtt5Client` constructors now take a single `Endpoint` instead of `host` and `port`. The endpoint is the
  single source of truth for scheme, host, port, TLS settings and WebSocket path/headers; `getHost()`, `getPort()` and logger
  metadata are derived from it. Use `Endpoint::createTcp()`, `Endpoint::createTls()`, `Endpoint::createWebSocket()` or
  `Endpoint::createSecureWebSocket()`, or construct `new Endpoint(scheme: EndpointScheme::TLS, host: ..., port: ...)` directly.
  Positional calls with `host`/`port` and named `host:`/`port:` arguments must be migrated; the relative order of remaining constructor parameters is unchanged. See `MIGRATE_2.x_to_4.x.md`.
- All TLS configuration moved from `ConnectionSettings` to the immutable `TlsSettings` attached to a TLS or secure WebSocket
  `Endpoint`. `setUseTls()`, `shouldUseTls()`, `setTlsVerifyPeer()`, `setTlsVerifyPeerName()`, `setTlsSelfSignedAllowed()`,
  `setTlsCertificateAuthorityFile()`, `setTlsCertificateAuthorityPath()`, `setTlsClientCertificateFile()`,
  `setTlsClientCertificateKeyFile()`, `setTlsClientCertificateKeyPassphrase()`, `setTlsAlpn()`, `setTlsCryptoMethod()` and their
  getters were removed. TLS is enabled only by `EndpointScheme::TLS` or `EndpointScheme::WSS`.
- `StreamTransport` and `WebSocketTransport` constructors now take `(Endpoint, LoggerInterface, Clock)`. `WebSocketTransport`
  requires a `ws`/`wss` endpoint and `StreamTransport` requires a `tcp`/`tls` endpoint.
- The unreleased `Mqtt3Client::createWithWebSockets()` and `Mqtt5Client::createWithWebSockets()` factories were removed without a
  deprecation cycle in favor of a `ws`/`wss` `Endpoint` and the default transport factory. WebSocket and
  proxy support had not been released in any 3.x version; v4 is the first release that ships them.

### Added

- Added immutable `Endpoint`, `EndpointScheme` (`tcp`, `tls`, `ws`, `wss`) and `TlsSettings` value objects for endpoint/TLS
  configuration, with construction-time validation for scheme/TLS contradictions, WebSocket path/headers, hosts (IPv4, hostnames,
  bracketed/bare/scoped IPv6), ports and structural certificate combinations. TLS certificate and key file existence is validated
  when `connect()` is called. Default ports are 1883/8883 for `tcp`/`tls` and 80/443 for `ws`/`wss`; explicit port overrides are
  supported.
- Added optional `TlsSettings::$peerName` to override the TLS SNI and certificate hostname verification target independently of
  the endpoint host.
- Added the `Contracts\TransportFactory` seam and default `Transport\DefaultTransportFactory` mapping `tcp`/`tls` to
  `StreamTransport` and `ws`/`wss` to `WebSocketTransport`. Clients accept a single `Transport|TransportFactory|null $transport`
  constructor argument (`null` uses the default factory, a `TransportFactory` takes precedence if an object implements both
  interfaces, and a raw `Transport` is used directly). `getEndpoint()` was added to both clients and built-in transports.
- Added opt-in MQTT-over-WebSocket support through `EndpointScheme::WS` and `EndpointScheme::WSS`, including path (default `/`),
  optional validated HTTP Upgrade headers, fragmented binary messages and WebSocket control-frame handling.
- Added opt-in automatic outbound topic-alias compression through the immutable `OutboundTopicAliasPolicy`
  value object and the optional `Mqtt5ConnectionOptions::$outboundTopicAliasPolicy`. When enabled, the MQTT 5 client
  establishes aliases for outbound topics and sends alias-only PUBLISH packets for repeated publishes on the same
  connection, bounded by the smaller of the policy's `maximumAliases` and the broker's CONNACK `topicAliasMaximum`.
  Automatic aliases are reused in least-recently-used order, existing user-supplied `PublishOptions::$topicAlias`
  mappings are never evicted, queued and reconnect-replayed publishes store full topics so mappings are re-established
  on the new connection, and publishes fall back to a full-topic packet without an alias when alias capacity is
  exhausted or adding the alias would exceed the broker's Maximum Packet Size. Default behavior is unchanged unless
  the policy is configured.
- Added HTTP `CONNECT` proxy tunnel support through `ConnectionSettings::setProxy()` and `ProxySettings`, including optional Basic
  authentication, IPv4/IPv6 broker authorities, end-to-end TLS peer verification through the tunnel, and transparent support for
  MQTT over TCP/TLS and WebSocket transports. Proxy protocol and authentication failures use
  `ConnectingToBrokerFailedException::EXCEPTION_CONNECTION_PROXY_ERROR`; socket and TLS failures retain their existing error codes.

- Added `Repositories\RedisRepository` implementing the durable wire-state `Repository` contract on top of Redis (`ext-redis`, optional and listed under `suggest` only). It accepts an injected connected `\Redis` client and an explicit session namespace plus configurable key prefix, stores explicit JSON records in per-collection Redis keys under a shared session hash tag with base64 binary fields and UTC microsecond timestamps, validates schema version 1, uses one small atomic Lua script for packet-ID/sequence allocation and `WATCH`/`MULTI`/`EXEC` optimistic transactions for other transitions with bounded contention retries (`RepositoryLockedException`), and raises `RepositoryException` subclasses for storage, schema and corrupt-data failures. Includes shared contract conformance, restart/crash subprocess, contention, failure-injection, corruption/schema and namespace-isolation tests plus broker-backed MQTT 3 and MQTT 5 persistent-session tests (skipping locally when `ext-redis` or Redis is unavailable; CI runs Redis 8 with the extension installed).
- Added `Repositories\SqliteRepository` implementing the same durable contract on PDO SQLite (`pdo_sqlite`, optional and listed under `suggest` only), with session namespaces, schema v1 forward migrations, `BEGIN IMMEDIATE` write transactions, WAL/busy-timeout/synchronous pragmas, BLOB payloads, UTC microsecond timestamps, atomic packet-ID allocation, guarded state transitions and corrupt-row detection (`RepositorySchemaMismatchException`, `RepositoryLockedException`). Includes contract conformance on in-memory and file databases, restart/crash/subprocess tests, write-ordering and failure-injection tests, and broker-backed MQTT 3/MQTT 5 persistent-session tests.
- Added `tools/migrate-to-v4.php`, a dependency-free deterministic migration script for the `MqttClient` to `Mqtt3Client` rename, native enum/QoS constant rewrites, `MessageType` enum rewrites and opt-in plain-TCP client constructor rewrites. It does not automate TLS setters, repository implementations, factories, server redirects or other semantic changes. The combined migration guide is [MIGRATE_2.x_to_4.x.md](MIGRATE_2.x_to_4.x.md).
- Added the manual MQTT 5 request/response pattern to the README. Request/response helpers were evaluated and deferred beyond the initial v4 release.

### Changed

- Documented and aligned the v4 API across README and examples, removed stale v3 release and upgrade wording, and clarified that WebSocket and HTTP CONNECT proxy support (along with SQLite/Redis durable repositories) first ship in v4 rather than in a 3.x release.

### Performance

- Reduced shared and MQTT 3 hot-path overhead without changing wire output: ASCII fast paths for MQTT string and topic validation, cached compiled subscription topic-filter regexes, offset-based receive-buffer message scanning that avoids copying the remaining buffer for every message, faster UTC timestamp creation/normalization, ordering fast paths in `MemoryRepository`, and reuse of the validated CONNECT packet between pre-connect validation and the connection handshake.

### Fixed

- MQTT 3 CONNECT, topic and filter validation now rejects invalid UTF-8, U+0000, oversized length-prefixed strings, passwords without a user name, wildcard or empty topic names/filters, and invalid last-will/credential fields before any wire bytes are written. MQTT 3.1 keeps its documented legacy limits (1–23 character ClientIds, UTF-8 Passwords, and 7-bit ASCII Will Messages without U+0000), while MQTT 3.1.1 allows zero-length ClientIds with Clean Session set and binary passwords and Will Messages. Empty SUBSCRIBE and UNSUBSCRIBE subscription lists are rejected before encoding. Inbound MQTT 3 PUBLISH topics with forbidden characters are rejected as protocol violations and close the network connection. MQTT 3 application payloads remain binary and may contain NUL and arbitrary bytes; the MQTT 3.1.1 processor no longer rejects U+0000 in the payload.
- Fixed MQTT 5 outbound topic-alias handling so repeated alias-only PUBLISH packets preserve the topic established for the alias on the current connection instead of overwriting it with an empty topic. Queued and replayed QoS 1/2 publishes now keep the full topic for reconnect replay, while empty topics without an established alias are still rejected.

## Version `v3.0.0` (MQTT 5 support)

This is the major release after the 2.x line which was a pure MQTT 3 implementation.
This release adds the MQTT 5.0 client, renames the MQTT 3 client, replaces the protocol version string constants with native enums,
and removes the `myclabs/php-enum` dependency. See the README sections
[Migrating from `php-mqtt/client` 2.x to 3.x](MIGRATE_2.x_to_4.x.md#migrating-from-2x-to-3x),
[MQTT 5 support matrix](README.md#mqtt-5-support-matrix) and
[Unsupported and deferred MQTT 5 features](README.md#unsupported-and-deferred-mqtt-5-features).

### Release highlights

- Added the MQTT 5.0 client `PhpMqtt\Client\Mqtt5Client`: connection and session negotiation, QoS 0/1/2
  publishing with reason codes and properties, subscriptions with MQTT 5 subscription options and
  identifiers, typed inbound `MessageContext` delivery, flow control, packet-size limits, topic aliases,
  message expiry, wills and will delay, enhanced authentication and re-authentication, client/server
  DISCONNECT handling, and session recovery on reconnect.
- Renamed `PhpMqtt\Client\MqttClient` to `PhpMqtt\Client\Mqtt3Client`. Both `Mqtt3Client` and
  `Mqtt5Client` implement the shared `PhpMqtt\Client\Contracts\MqttClient` contract,
  although `Mqtt5Client` has additional functionality when used without the interface.
  MQTT 3 wire behavior is unchanged.
- MQTT 3 and MQTT 5 are separate protocol families with distinct `Mqtt3ProtocolVersion` and
  `Mqtt5ProtocolVersion` enums and separate client classes. Both share protocol-neutral transport,
  runtime, hook and reconnect infrastructure.
- MQTT 5 usage, options, value objects, session/flow-control/property examples, limitations and test
  instructions are documented in the README. The supported-feature boundary is summarized in the
  [MQTT 5 support matrix](README.md#mqtt-5-support-matrix).

### Breaking Changes

- The minimum PHP version is now `8.3`; PHP 8.1 and 8.2 are no longer supported (both end of official support).
- The public `\PhpMqtt\Client\MqttClient` class has been renamed to `\PhpMqtt\Client\Mqtt3Client`.
- The shared contract `\PhpMqtt\Client\Contracts\MqttClient` keeps its name and is now implemented by
  both protocol clients, but adds connected event handler methods and changes fluent hook return types
  to `static`. Custom implementations must be updated accordingly.
- The MQTT 3 protocol version is now passed as the native `\PhpMqtt\Client\Mqtt3ProtocolVersion` enum
  (`MQTT_3_1` or `MQTT_3_1_1`) instead of the string constants `MqttClient::MQTT_3_1` /
  `MqttClient::MQTT_3_1_1`. Passing strings is no longer supported and results in a `TypeError`.
- QoS level constants moved to `\PhpMqtt\Client\QualityOfService` (`AT_MOST_ONCE`, `AT_LEAST_ONCE`,
  `EXACTLY_ONCE`). The old `MqttClient::QOS_*`, `Mqtt3Client::QOS_*`, `Mqtt5Client::QOS_*` and
  `BaseMessageProcessor::QOS_*` constants are removed.
- The public `Mqtt3Client::SOCKET_READ_BUFFER_SIZE` constant has been removed.
- TLS connections now negotiate TLS 1.2 or TLS 1.3 by default. To restore the previous
  `STREAM_CRYPTO_METHOD_ANY_CLIENT` behavior (which also permits older TLS versions), configure
  `ConnectionSettings::setTlsCryptoMethod(STREAM_CRYPTO_METHOD_ANY_CLIENT)`.
- `\PhpMqtt\Client\MessageType` is now a native backed enum and the `myclabs/php-enum` dependency has
  been removed. Use enum cases such as `MessageType::PUBLISH` and strict comparisons (`===`) instead of
  `MessageType::PUBLISH()` and `equals()`. The enum now also covers all MQTT control packet types used by
  MQTT 5.
- MQTT 5 connection options are composed into `ConnectionSettings` via `setMqtt5Options()` /
  `getMqtt5Options()`. Passing MQTT 5 options to the MQTT 3 client is rejected as invalid configuration.
- Custom `Repository` implementations must add `getSubscriptions(): array` to support local subscription
  restoration after a session loss.

### Changed

- The internal socket read buffer size is no longer exposed as a public constant on `Mqtt5Client`.
- Protocol-neutral transport and runtime behavior (stream/TLS transport, partial writes, buffer management,
  timers, hooks, byte counters, reconnect scheduling and common errors) has been extracted into
  `Transport\StreamTransport` and `Runtime\ClientRuntime` with injectable `Contracts\Transport` and
  `Contracts\Clock` seams.
- MQTT 5 pending publishes are replayed from logical repository state on reconnect instead of using the
  MQTT 3 active-connection resend timer. MQTT 3 behavior is unchanged.

### Added

#### MQTT 5 public API

- Added `Mqtt5Client` implementing `Contracts\MqttClient` together with the distinct
  `Mqtt5ProtocolVersion` enum (`MQTT_5_0`). MQTT 3 and MQTT 5 keep separate version enums.
- Added immutable, typed MQTT 5 value objects and options: `PublishOptions`, `PublishProperties`,
  `SubscribeOptions`, `SubscriptionOptions`, `UnsubscribeOptions`, `Mqtt5ConnectionOptions`, `WillOptions`, `DisconnectOptions`,
  `ServerDisconnect`, `AuthenticationChallenge`, `ReceivedMessage`, `MessageContext`, `ConnectionInfo`,
  `AcknowledgementResult`, `AcknowledgementHandle`, `TopicFilterResult`, `UserProperty`,
  `PayloadFormatIndicator`, `RetainHandling` and `ReasonCode`.
- Added MQTT 5 client APIs for publishing with options and acknowledgement handles
  (`publishWithOptions()`), subscribing with subscription options (`subscribeWithOptions()`),
  unsubscribing with options and user properties and per-filter results (`unsubscribeWithOptions(UnsubscribeOptions)`), disconnecting with options
  (`disconnectWithOptions()`), enhanced authentication (`setAuthenticationHandler()`,
  `reauthenticate()`), negotiated capabilities (`getConnectionInfo()`), and server disconnects
  (`getLastServerDisconnect()`, `registerServerDisconnectEventHandler()`,
  `unregisterServerDisconnectEventHandler()`).
- Added internal protocol seams for subsequent implementation tasks: `Protocol\Packet`,
  `Protocol\PacketCodec`, `Protocol\ProtocolDriver` and `Protocol\Session`, plus fake
  packet/codec/driver/session doubles in the test suite.
- Added unit tests covering option defaults and validation, enum coverage, message/context value objects,
  acknowledgement completion handles, client contract delegation and protocol seam fakes.
- MQTT 5 message-received subscription callbacks receive a fifth `MessageContext` argument and
  message-received hooks a sixth. Existing four-argument callbacks and five-argument hooks remain
  compatible.

#### MQTT 5 protocol behavior

- Added the internal stateless MQTT 5.0 wire codec layer under `Protocol\Mqtt5`: typed packet DTOs,
  packet-specific property and reason-code validation, variable-byte integers, UTF-8/binary field checks,
  shortened and full acknowledgement encodings, fixed-header flag validation and framing via `tryDecode()`.
  Golden-byte, malformed/truncated, property/reason-code and round-trip unit tests cover every supported
  packet type without requiring a broker.
- Implemented the MQTT 5 CONNECT/CONNACK connection handshake through the default `Mqtt5Client` driver:
  explicit Clean Start and Session Expiry Interval handling, CONNECT properties, username/password, basic
  wills, CONNACK capability negotiation into immutable `ConnectionInfo`, failed CONNACK/DISCONNECT reason
  code translation, a deterministic handshake state machine for CONNACK/AUTH/DISCONNECT packets, and
  per-connection negotiated keep-alive state on `ClientRuntime` without mutating user settings.
- Implemented MQTT 5 publishing with typed PUBLISH properties and options for QoS 0/1/2:
  asynchronous `AcknowledgementHandle` settlement and completion callbacks for PUBACK, PUBREC,
  PUBREL and PUBCOMP, full and shortened acknowledgement forms, packet-specific reason codes,
  negative acknowledgement handling, inbound QoS acknowledgement flows and QoS 2 pending state.
  MQTT 5 never retransmits pending publishes on active-connection timers; automatic reconnects
  replay logical pending state from the repository by rebuilding PUBLISH/PUBREL packets instead
  of replaying raw bytes. MQTT 3 timer-based retransmission remains unchanged.
- Enforced MQTT 5 negotiated connection limits and connection-scoped state: the server Receive Maximum is
  used as a credit quota for concurrent unacknowledged QoS 1/2 PUBLISH packets (with queued publishes
  drained in order on PUBACK, PUBCOMP and negative acknowledgements; other packets do not consume credits),
  Maximum Packet Size is enforced on the complete control packet including fixed header outbound and as
  soon as the Remaining Length is decoded inbound, topic aliases are validated and resolved against both
  negotiated maxima before topic matching, callbacks and QoS 2 pending storage (and reset on every
  disconnect/reconnect), and absolute message-expiry deadlines drop expired queued or replayed publishes
  and expired pending inbound QoS 2 messages while sending reduced remaining intervals.
- Implemented MQTT 5 subscriptions and inbound message delivery: SUBSCRIBE packets with per-subscription
  No Local, Retain As Published and Retain Handling options, packet-level subscription identifiers and user
  properties (mixed requests are split into packets by identifier/user properties), and UNSUBSCRIBE with
  per-filter UNSUBACK handling. Subscriptions are only recorded after a successful SUBACK with the granted QoS.
  SUBACK/UNSUBACK reason codes are exposed per topic filter through `TopicFilterResult` entries on
  `AcknowledgementResult::$filterResults`; negative acknowledgements are reported without adding (or while
  removing) the affected local subscriptions. Negotiated broker capabilities are enforced explicitly with
  `UnsupportedFeatureException` for Maximum QoS, Retain Available, wildcard/shared subscriptions and
  subscription identifiers. Pending subscribe/unsubscribe requests are replayed from logical state after
  reconnect. Inbound PUBLISH delivery passes a typed `MessageContext` as fifth callback argument and sixth
  message-received hook argument with typed properties, matched wildcards, attributed subscription identifiers
  and raw/delivered retain metadata, while existing four- and five-argument callbacks remain compatible.
  Overlapping filters fan out once per matching local subscription per PUBLISH and the message-received hook
  runs once per PUBLISH. Corrected the SUBSCRIBE subscription options byte layout to match MQTT 5.0 (No Local
  bit 2, Retain As Published bit 3, Retain Handling bits 4-5).
- Hardened the MQTT 5 connection lifecycle and security behavior: client DISCONNECT options are validated
  against client-only reason codes and `DISCONNECT_WITH_WILL_MESSAGE` requires a configured will; broker
  DISCONNECT packets expose reason code, session expiry interval, reason string, user properties and server
  reference through `ServerDisconnect`, `Mqtt5Client::getLastServerDisconnect()` and
  `registerServerDisconnectEventHandler()`, and close the transport. Enhanced authentication and
  re-authentication use a bounded (8 rounds) `AuthenticationChallenge` handler with binary authentication
  data, explicit method/round validation and failure semantics (`EnhancedAuthenticationException`);
  re-authentication is available through `Mqtt5Client::reauthenticate()`. Will properties and will delay
  interactions with session expiry, normal disconnect and reconnect are implemented and documented, and
  binary will payloads are never UTF-8 validated. Automatic reconnects use Clean Start 0, preserve a
  negotiated session expiry override, replay pending state, restore local subscriptions when the broker
  reports `sessionPresent = false`, and never follow server references: `USE_ANOTHER_SERVER`/`SERVER_MOVED`
  and CONNACK server references are exposed and logged as unsupported automatic redirection. Malformed and
  protocol-violating broker packets close the connection before the violation is rethrown. Raw packet bytes
  (including passwords, will payloads and AUTH data) are no longer written to logs; the runtime logs byte
  counts only.

### Tests

The library, both old MQTT 3 as well as new MQTT 5 support, is covered well by tests.
The integration tests are run against Mosquitto 1.6 (MQTT 3 only), Mosquitto 2.1 as well as EMQX 6.
All tests are run against the supported PHP versions 8.3 to 8.6.

### Not included / known limits

- Automatic server redirection (server references are exposed and logged, never followed).
- Built-in enhanced authentication mechanisms (an application handler is required).
- Payload Format Indicator payload validation (the property is pass-through only).
- Inbound Receive Maximum enforcement (the client advertises the limit; the broker must respect it).
- Durable session/QoS state across process restarts (only `MemoryRepository` ships; no Redis driver).
- Outbound topic-alias compression (topic names are always sent with the alias).
- Request/response convenience helpers (Response Topic and Correlation Data are pass-through properties).

## Version `v2.0.0`

See GitHub releases.

## Version `v1.0.0`

Significant improvements to the architecture, API and design of the library have been part of `v1.0.0`.
Upgrading should be rather simple for most users though, since the public API has not changed a lot
and only in places which are not used too frequently.

A lot of effort has been put into this summary to document as many changes as possible.
It is impossible to give a guarantee about the completeness of this list though.
You should cover your uses of the library with tests yourself as well.

The following summary compares `v0.3.0` to `v1.0.0`.

### Breaking Changes

- The library does now require PHP 7.4 and supports PHP 8.0. This move was made with the clear intention to drop support for PHP 7.4 at some point.
- The primary interface and class of the library have been renamed to StudlyCaps to follow PSR-2:
  - `\PhpMqtt\Client\Contracts\MQTTClient` &rarr; `\PhpMqtt\Client\Contracts\MqttClient`
  - `\PhpMqtt\Client\MQTTClient` &rarr; `\PhpMqtt\Client\MqttClient`
  - `\PhpMqtt\Client\Exceptions\MQTTClientException` &rarr; `\PhpMqtt\Client\Exceptions\MqttClientException`
- Protocol specific logic has been extracted from the `MQTTClient` class to a new interface `\PhpMqtt\Client\Contracts\MessageProcessor` and the respective implementation for MQTT 3.1, `\PhpMqtt\Client\MessageProcessors\Mqtt31MessageProcessor`.
  - The `MessageProcessor` is responsible for parsing and building packages on a byte level.
  - Splitting the logic from the main class did not only reduce the overall complexity of the class, it also made testing a lot easier and builds a solid foundation for future development and extension by implementing more protocol versions (like MQTT 5).
- Some `protected` properties have been changed to `private` to ensure they are not manipulated outside the offered scope, which is enforced through getters and setters. This change only affects users which actively inherited their own implementation from the library.
- The QoS 2 message flow is now implemented properly and should just work.
  
#### Connection Settings

- The `$caFile` parameter of the `MQTTClient` constructor as well as the `$username` and `$password` parameters of the `MQTTClient::connect()` method have been moved to the `ConnectionSettings` class.
- The `ConnectionSettings` use fluent setters for configuration now ([see README](README.md)). 
- The `ConnectionSettings`` passed to `MQTTClient::connect()` are now validated and may not contain invalid configuration. In case of invalid configuration, a `\PhpMqtt\Client\Exceptions\ConfigurationInvalidException` is thrown.
- Additional TLS options have been added to the `ConnectionSettings` to support more uses cases with secured connections.

#### Methods

- Most methods can now throw a `\PhpMqtt\Client\Exceptions\RepositoryException` if an interaction with the repository fails. This should happen with the `MemoryRepository` only in exceptional situations, but when implementing persisted repositories, this may happen more frequently and should therefore be considered.
- The `MQTTClient::connect()` method had a parameter called `$sendCleanSessionFlag` while the `MqttClient::connect()` method has the same parameter, but called `$useCleanSession`. The parameters `$username` and `$password` have been removed entirely and are now part of the `ConnectionSettings`.
- The method `MQTTClient::close()` has been renamed to `MqttClient::disconnect()`.
- The parameter `$topic` of `MQTTClient::subscribe()` has been renamed to `$topicFilter` to reflect its meaning (which is a topic, but with wildcards). The `$callback` parameter can be `null` now and has `null` as default.
- The parameter `$topic` of `MQTTClient::unsubscribe()` has been renamed to `$topicFilter` as well.

#### Exceptions

- New exceptions have been introduced and old ones were removed. All exceptions inherit from `\PhpMqtt\Client\Exceptions\MqttClientException` as base. You should ensure your calls to methods of the `MqttClient` handle the exceptions appropriately.
- The exception constants previously defined on the `\PhpMqtt\Client\MQTTClient` class have been moved to the respective exception classes. This change only affects you if you used these constants to render detailed exception information for your users.

#### Repositories

- The `\PhpMqtt\Client\Contracts\Repository` interface has been changed significantly and summarizing all changes would be quite hard anyway. We therefore encourage you to have a look at the interface again and update your own implementation(s) of it, if you have any.

#### Logger

- The `\PhpMqtt\Client\Logger` implementation of `Psr\Log\LoggerInterface` does now decorate the log output with details about the MQTT client (format: `MQTT [{host}:{port}] [{clientId}] {message}`).

### Additions

- It is now possible to register event handlers for received messages. In combination with subscriptions without a callback, this allows to use centralized logic for multiple subscriptions. It also can be used for centralized logging, for example.
- A lot of unit and integration tests have been added which cover most parts of the library, especially the non-exception paths.
- All unit tests, integration tests, and the code style are enforced using a GitHub Actions workflow which runs under Ubuntu against multiple MQTT brokers (currently Mosquitto, HiveMQ and EMQ X). Contributing became easier therefore, but we expect that tests are added for changes and additions.
  - To run the tests locally, an MQTT broker without authorization needs to run at `localhost:1883` (or the configuration in `phpunit.xml` is changed instead).
- The project is now analyzed using [sonarcloud.io](https://sonarcloud.io/dashboard?id=php-mqtt_client) which helps us keep up the high standards of the library.

#### Methods

- `MqttClient::isConnected()`: returns `true` if a connection is established (socket opened), and `false` otherwise.
- `MqttClient::getReceivedBytes()`: returns the number of raw bytes received from the broker (this includes meta information and not only message contents).
- `MqttClient::getSentBytes()`: returns the number of raw bytes sent to the broker (this includes meta information and not only message contents).

### Removals

_No functionality has been removed in this version._
