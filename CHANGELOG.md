# Changelog

## Unreleased (MQTT 5 foundation)

### Breaking Changes

- The public `\PhpMqtt\Client\MqttClient` class has been renamed to `\PhpMqtt\Client\Mqtt3Client`.
- The shared contract `\PhpMqtt\Client\Contracts\MqttClient` has been replaced by `\PhpMqtt\Client\Contracts\Client`.
- The MQTT 3 protocol version is now passed as the native `\PhpMqtt\Client\Mqtt3ProtocolVersion` enum
  (`MQTT_3_1` or `MQTT_3_1_1`) instead of the string constants `MqttClient::MQTT_3_1` / `MqttClient::MQTT_3_1_1`.
  Passing strings is no longer supported and results in a `TypeError`.
- The minimum PHP version is now `8.1` to support native enums.
- `\PhpMqtt\Client\MessageType` is now a native backed enum and the `myclabs/php-enum` dependency has been
  removed. Use enum cases such as `MessageType::PUBLISH` and strict comparisons (`===`) instead of
  `MessageType::PUBLISH()` and `equals()`. The enum now also covers all MQTT control packet types used by
  MQTT 5.
- MQTT 5 connection options are composed into `ConnectionSettings` via `setMqtt5Options()` /
  `getMqtt5Options()`. Passing MQTT 5 options to the MQTT 3 client is rejected as invalid configuration.

### Additions (MQTT 5 public API foundation, no packet behavior yet)

- Added the `Mqtt5Client` skeleton implementing `Contracts\Client` together with the distinct
  `Mqtt5ProtocolVersion` enum (`MQTT_5_0`). MQTT 3 and MQTT 5 keep separate version enums.
- Added immutable, typed MQTT 5 value objects and options: `PublishOptions`, `PublishProperties`,
  `SubscribeOptions`, `SubscriptionOptions`, `Mqtt5ConnectionOptions`, `WillOptions`, `DisconnectOptions`,
  `ReceivedMessage`, `MessageContext`, `ConnectionInfo`, `AcknowledgementResult`, `AcknowledgementHandle`,
  `UserProperty`, `PayloadFormatIndicator`, `RetainHandling` and `ReasonCode`.
- Added internal protocol seams for subsequent implementation tasks: `Protocol\Packet`, `Protocol\PacketCodec`,
  `Protocol\ProtocolDriver` and `Protocol\Session`, plus fake packet/codec/driver/session doubles in the test suite.
- Added unit tests covering option defaults and validation, enum coverage, message/context value objects,
  acknowledgement completion handles, client contract delegation and protocol seam fakes.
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

### Testing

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
  MQTT 5 suite on Mosquitto 2.1 for PHP 8.1 through 8.6.

### Internal Changes

- Protocol-neutral transport and runtime behavior (stream/TLS transport, partial writes, buffer management,
  timers, hooks, byte counters, reconnect scheduling and common errors) has been extracted into
  `Transport\StreamTransport` and `Runtime\ClientRuntime` with injectable `Contracts\Transport` and
  `Contracts\Clock` seams.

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
