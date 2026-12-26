# Changelog

## Unreleased: planned `v3.0.0` (MQTT 5 support)

This is the next major release after the 2.x line (latest 2.x release: `2.4.0`). It adds the MQTT 5.0
client, renames the MQTT 3 client, replaces the protocol version string constants with native enums,
and removes the `myclabs/php-enum` dependency. `v3.0.0` is the recommended semantic version target;
see [Release and versioning guidance](#release-and-versioning-guidance) and the README sections
[Migrating from `php-mqtt/client` 2.x to 3.x](MIGRATE_2.x_to_3.x.md),
[MQTT 5 support matrix](README.md#mqtt-5-support-matrix) and
[Unsupported and deferred MQTT 5 features](README.md#unsupported-and-deferred-mqtt-5-features).

### Release highlights

- Added the MQTT 5.0 client `PhpMqtt\Client\Mqtt5Client`: connection and session negotiation, QoS 0/1/2
  publishing with reason codes and properties, subscriptions with MQTT 5 subscription options and
  identifiers, typed inbound `MessageContext` delivery, flow control, packet-size limits, topic aliases,
  message expiry, wills and will delay, enhanced authentication and re-authentication, client/server
  DISCONNECT handling, and session recovery on reconnect.
- Renamed `PhpMqtt\Client\MqttClient` to `PhpMqtt\Client\Mqtt3Client`. Both `Mqtt3Client` and
  `Mqtt5Client` implement the shared `PhpMqtt\Client\Contracts\MqttClient` contract. MQTT 3 wire
  behavior is unchanged.
- MQTT 3 and MQTT 5 are separate protocol families with distinct `Mqtt3ProtocolVersion` and
  `Mqtt5ProtocolVersion` enums and separate client classes. Both share protocol-neutral transport,
  runtime, hook and reconnect infrastructure.
- MQTT 5 usage, options, value objects, session/flow-control/property examples, limitations and test
  instructions are documented in the README. The supported-feature boundary is summarized in the
  [MQTT 5 support matrix](README.md#mqtt-5-support-matrix).

### Breaking Changes

- The public `\PhpMqtt\Client\MqttClient` class has been renamed to `\PhpMqtt\Client\Mqtt3Client`.
  No compatibility alias is provided.
- The shared contract `\PhpMqtt\Client\Contracts\MqttClient` keeps its name and is now implemented by
  both protocol clients, but adds connected event handler methods and changes fluent hook return types
  to `static`. Custom implementations must be updated accordingly.
- The MQTT 3 protocol version is now passed as the native `\PhpMqtt\Client\Mqtt3ProtocolVersion` enum
  (`MQTT_3_1` or `MQTT_3_1_1`) instead of the string constants `MqttClient::MQTT_3_1` /
  `MqttClient::MQTT_3_1_1`. Passing strings is no longer supported and results in a `TypeError`.
- The minimum PHP version is now `8.3`; PHP 8.1 and 8.2 are no longer supported.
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

#### Testing

- Added a deterministic MQTT 5 test harness in `tests/Harness`: independent wire helpers (`Mqtt5Wire`),
  a scripted in-memory broker peer (`ScriptedPeer`), a fragmenting/coalescing `FakePeerTransport` and a
  raw-socket `BrokerConnection`. The peer supports CONNACK capability matrices, negative acknowledgements,
  AUTH and server DISCONNECT packets, topic aliases, connection drops and reconnect scripts.
- Extended `Tests\Fakes\FakeClock` with `setNow()`, `advanceMilliseconds()`, `advanceMicroseconds()` and
  `totalSleptMicroseconds()` so retry, keep-alive, message-expiry and will-delay tests never sleep for real.
- Added deterministic fake-peer tests for Receive Maximum quotas and credit release, packet-size boundaries
  in both directions (including early Remaining-Length rejection), topic alias lifecycle including
  reconnect resets, and message expiry for queued, replayed and pending inbound messages, plus Mosquitto
  integration coverage for topic aliases, receive-maximum bursts, message expiry and outbound packet limits.
- Added deterministic fake-peer tests for client/server DISCONNECT options and properties, protocol
  violation handling, multi-round binary AUTH handshakes and re-authentication (including bounded rounds,
  handler failures and log redaction), binary will payloads, will delay interactions, reconnect Clean Start
  and negotiated session expiry policy, session loss subscription restoration and server reference
  non-redirection, plus Mosquitto integration tests for delayed wills and reconnect cancellation.
- Added MQTT 5 broker feature tests against Mosquitto 2.x and split test suite selection into `Unit`,
  `Feature` (MQTT 3) and `Mqtt5Feature` (MQTT 5) so MQTT 5 coverage is selected explicitly instead of
  being skipped. Updated the GitHub Actions matrix to run MQTT 3 suites on Mosquitto 1.6 and 2.1 and the
  MQTT 5 suite on Mosquitto 2.1 for PHP 8.3 through 8.6.

### Changed

- The internal socket read buffer size is no longer exposed as a public constant on `Mqtt5Client`.
- Protocol-neutral transport and runtime behavior (stream/TLS transport, partial writes, buffer management,
  timers, hooks, byte counters, reconnect scheduling and common errors) has been extracted into
  `Transport\StreamTransport` and `Runtime\ClientRuntime` with injectable `Contracts\Transport` and
  `Contracts\Clock` seams.
- MQTT 5 pending publishes are replayed from logical repository state on reconnect instead of using the
  MQTT 3 active-connection resend timer. MQTT 3 behavior is unchanged.

### Documentation

- Expanded `README.md` with `Mqtt3Client` / `Mqtt5Client` usage, distinct version enums, options and value
  objects, session/flow-control/property/auth/will/disconnect examples, the MQTT 5 support matrix,
  unsupported/deferred feature boundaries, the `MqttClient` to `Mqtt3Client` migration path including
  dual-protocol usage, Laravel wrapper impact, release/versioning guidance, and local Docker/broker plus
  GitHub Actions test instructions.
- Updated PHPDoc for the public client contract and `Mqtt5Client` to describe the implemented MQTT 5
  behavior, extended callback arguments and public methods.

### Not included / known limits

- Automatic server redirection (server references are exposed and logged, never followed).
- Built-in enhanced authentication mechanisms (an application handler is required).
- Payload Format Indicator payload validation (the property is pass-through only).
- Inbound Receive Maximum enforcement (the client advertises the limit; the broker must respect it).
- Durable session/QoS state across process restarts (only `MemoryRepository` ships; no Redis driver).
- Outbound topic-alias compression (topic names are always sent with the alias).
- Request/response convenience helpers (Response Topic and Correlation Data are pass-through properties).

### Upgrade and migration notes

- MQTT 3 applications: rename `MqttClient` to `Mqtt3Client`, pass `Mqtt3ProtocolVersion` enum cases
  instead of string constants, replace `MessageType` method calls with enum cases/strict comparisons,
  and replace `QOS_*` constants with `QualityOfService` constants. `Contracts\MqttClient` keeps its
  name and is the shared MQTT 3 / MQTT 5 contract. See [MIGRATE_2.x_to_3.x.md](MIGRATE_2.x_to_3.x.md).
- MQTT 5 applications: create an `Mqtt5Client` and pass `Mqtt5ConnectionOptions` through
  `ConnectionSettings::setMqtt5Options()`. When running both protocol families, use separate client
  instances and separate repositories; never share a repository between clients.
- Laravel wrapper: `php-mqtt/laravel-client` currently requires `php-mqtt/client: ^2.1` and uses the 2.x
  `MqttClient` / `Contracts\MqttClient` API. It is not modified by this release; wrapper users should stay
  on `php-mqtt/client` 2.x until a compatible wrapper release is published.

### Release and versioning guidance

- Target `v3.0.0`. The latest 2.x release is `2.4.0`; the class rename, interface updates, enum
  changes, native `MessageType` enum and PHP 8.3 minimum are breaking changes and require a major
  version. Do not publish this as a 2.x minor or patch release.
- Before tagging, require PHPCS and the `Unit`, `Feature` and `Mqtt5Feature` suites to pass in CI (PHP
  8.3–8.6, Mosquitto 1.6 and 2.1). On release, rename this section to `v3.0.0` with the release date, merge
  the `feature/mqtt-5` pull request into `master`, and tag `v3.0.0`. If early feedback is wanted, publish a
  `3.0.0-alpha`/`3.0.0-beta` pre-release from the branch rather than a 2.x version.
- MQTT 5 is opt-in through the separate `Mqtt5Client`; MQTT 3 users only need the rename and enum
  migration. Coordinate a compatible `php-mqtt/laravel-client` major release (with its `php-mqtt/client`
  constraint moved from `^2.1` to the new major) before advertising this release to Laravel users.
- Keep the README [MQTT 5 support matrix](README.md#mqtt-5-support-matrix) and
  [Unsupported and deferred MQTT 5 features](README.md#unsupported-and-deferred-mqtt-5-features) in sync
  with tested behavior when follow-up changes land.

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
