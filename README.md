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
The current implementation supports all QoS levels ([with limitations](#limitations)).

## Installation

The package is available on [packagist.org](https://packagist.org/packages/php-mqtt/client) and can be installed using `composer`:

```bash
composer require php-mqtt/client
```

The package requires PHP version 8.1 or higher.

## Migrating from `MqttClient` to `Mqtt3Client`

The MQTT 3 client class has been renamed from `MqttClient` to `Mqtt3Client`, and the shared client
contract is now `PhpMqtt\Client\Contracts\Client`.

- Replace `new \PhpMqtt\Client\MqttClient(...)` with `new \PhpMqtt\Client\Mqtt3Client(...)`.
- The protocol constructor parameter now requires the native `Mqtt3ProtocolVersion` enum instead of
  string constants: use `Mqtt3ProtocolVersion::MQTT_3_1` or `Mqtt3ProtocolVersion::MQTT_3_1_1`.
  Passing a raw string such as `'3.1'` or `'5'` now throws a `TypeError`. MQTT 5 has its own
  separate version enum and client class.
- Type-hint the shared `PhpMqtt\Client\Contracts\Client` contract where only common client
  operations and hooks are needed, or `Mqtt3Client` when MQTT 3 specific APIs are required.
- Optional `Transport` and `Clock` constructor arguments allow deterministic tests with fake
  transports and clocks. The protocol-neutral runtime lives in `Runtime\ClientRuntime`.

- `\PhpMqtt\Client\MessageType` is now a native enum. Replace `MessageType::PUBLISH()` with
  `MessageType::PUBLISH` and `$type->equals(...)` with `$type === ...`. The `myclabs/php-enum` dependency
  has been removed. The enum covers the MQTT control packet types used by both protocol families.

No MQTT 5 packet behavior is included in this rename.

## MQTT 5 Public API and Protocol Seams

The MQTT 5 client implements the MQTT 5.0 connection lifecycle, publishing and acknowledgement flows,
subscriptions and inbound delivery, flow control and connection-lifecycle hardening. Both the MQTT 3
and MQTT 5 clients share protocol-neutral transport, runtime, hook and reconnect infrastructure.

### Versioning

- `Mqtt5Client` accepts the distinct `Mqtt5ProtocolVersion` enum (`Mqtt5ProtocolVersion::MQTT_5_0`).
- `Mqtt3Client` keeps `Mqtt3ProtocolVersion` (`MQTT_3_1`, `MQTT_3_1_1`). The version enums are separate
  by protocol family; there is intentionally no shared public `ProtocolVersion` enum.

### Public value objects

All option and message types are immutable with `readonly` properties and validate their inputs on
construction (throwing `InvalidArgumentException` for invalid ranges, topic syntax, wildcard use or
invalid user property entries).

- `PublishOptions`: payload format indicator, message expiry interval, content type, response topic,
  correlation data, user properties and topic alias.
- `PublishProperties`: typed properties of a received PUBLISH packet, including subscription identifiers.
- `SubscribeOptions` / `SubscriptionOptions`: a subscribe request is a list of per-subscription options;
  each subscription carries its topic filter, callback, QoS, no local, retain as published, retain
  handling, subscription identifier and user properties.
- `Mqtt5ConnectionOptions`: clean start, session expiry interval, receive maximum, maximum packet size,
  topic alias maximum, request response/problem information, user properties, authentication method/data
  and optional will options. It is composed into shared `ConnectionSettings` with `setMqtt5Options()`;
  `Mqtt3Client` rejects MQTT 5 options as invalid configuration.
- `WillOptions`: will topic, binary payload, QoS, retain, will delay interval and typed will properties.
  The payload is encoded as binary data and is never UTF-8 validated by the client.
- `DisconnectOptions`: reason code, optional session expiry override, reason string and user properties.
  The reason code is validated against the client-to-server DISCONNECT codes defined by MQTT 5.0.
- `ServerDisconnect`: reason code, session expiry interval, reason string, user properties and server
  reference of a DISCONNECT packet received from the broker. Server references are exposed but never
  followed automatically.
- `AuthenticationChallenge`: enhanced authentication context passed to the authentication handler
  (method, binary authentication data, reason code, re-authentication flag, round, reason string and
  user properties).
- `ReceivedMessage` / `MessageContext`: received topic, payload, QoS, DUP, retain, packet identifier,
  typed `PublishProperties`, and the subscription identifiers and matched wildcards of the matching
  subscription.
- `ConnectionInfo`: negotiated CONNACK capabilities and effective defaults (session present, reason code,
  assigned client identifier, server keep alive, receive maximum, maximum packet size/QoS, retain,
  topic alias maximum, wildcard/shared/subscription identifier availability, session expiry, server
  reference, authentication data, reason string and user properties).
- `ReasonCode`, `PayloadFormatIndicator`, `RetainHandling`: native MQTT 5 enums. `ReasonCode` exposes
  `isSuccess()`, `isError()`, `isValidForClientDisconnect()` and `isValidForServerDisconnect()`.
- `AcknowledgementResult` / `AcknowledgementHandle`: asynchronous broker acknowledgements are reported
  through a handle settled by the protocol driver. `onComplete()` callbacks run exactly once with the
  final result, including negative acknowledgements; callbacks registered after settlement run immediately.
- `UserProperty`: name/value pair preserving multiple entries with the same name.

### Internal protocol seams (for implementation tasks)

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

### MQTT 5 connection lifecycle, authentication and reconnect policy

#### Enhanced authentication (AUTH)

`Mqtt5Client` supports MQTT 5 enhanced authentication and re-authentication through an authentication
handler. Pass it to the constructor (`authenticationHandler:`) or set it with
`setAuthenticationHandler(callable $handler)`. The handler receives an `AuthenticationChallenge` and
returns binary authentication data (`string`) for the next AUTH packet, or `null` to omit the
authentication data property.

```php
$mqtt = new \PhpMqtt\Client\Mqtt5Client('broker.example.com', 1883, 'client-id', authenticationHandler: function (
    \PhpMqtt\Client\AuthenticationChallenge $challenge
): ?string {
    // Compute the next binary authentication data for $challenge->authenticationMethod.
    return $nextProof;
});

$mqtt->connect((new \PhpMqtt\Client\ConnectionSettings())->setMqtt5Options(
    new \PhpMqtt\Client\Mqtt5ConnectionOptions(
        cleanStart: true,
        authenticationMethod: 'SCRAM-SHA-1',
        authenticationData: $initialData
    )
));

// Re-authenticate an established connection later.
$mqtt->reauthenticate();
```

- Authentication data is treated as binary data and is never UTF-8 validated.
- AUTH exchanges are bounded to 8 broker challenges during both the handshake and re-authentication.
  Exceeding the bound, a mismatched method, a missing handler or a handler exception aborts
  authentication with `Exceptions\EnhancedAuthenticationException`.
- Re-authentication requires an authentication method configured in `Mqtt5ConnectionOptions`. The
  initial re-authentication request invokes the handler with reason code `REAUTHENTICATE` and round 0;
  broker challenges use round 1 and above.
- Failed re-authentication closes the connection. A missing authentication method is reported as
  `Exceptions\ConfigurationInvalidException` without closing the connection.
- Authentication data, passwords and raw MQTT packet bytes are never written to logs. The runtime logs
  byte counts only. Use a PSR-3 logger without packet-level debug capture if you proxy logs elsewhere.

#### Client and server DISCONNECT

- `disconnectWithOptions(new DisconnectOptions(...))` sends an MQTT 5 DISCONNECT with a client-valid
  reason code, optional session expiry override, reason string and user properties.
- `disconnect()` sends reason code `0x00` (Normal disconnection), which discards any configured will.
- `DISCONNECT_WITH_WILL_MESSAGE` (`0x04`) requests immediate will publication and requires a will
  configured in CONNECT (either `WillOptions` or the legacy last-will settings); otherwise the client
  raises `ProtocolViolationException` instead of sending an invalid DISCONNECT.
- A DISCONNECT received from the broker closes the transport, marks the client disconnected and is
  exposed through `getLastServerDisconnect()` and `registerServerDisconnectEventHandler()`. The
  `ServerDisconnect` value object carries the reason code, session expiry interval, reason string,
  user properties and server reference.
- Protocol violations in broker DISCONNECT packets (for example `DISCONNECT_WITH_WILL_MESSAGE`, a
  session expiry greater than the one requested in CONNECT, or a redirect reason without a server
  reference) close the connection and raise `ProtocolViolationException`.
- Server redirect codes (`USE_ANOTHER_SERVER`, `SERVER_MOVED`) and server references in CONNACK are
  exposed and logged as a warning. **Automatic redirection is intentionally not supported**: the client
  never connects to a server reference on its own. Applications decide manually whether and where to
  reconnect.

#### Will properties and will delay

`WillOptions` maps to the MQTT 5 Will Properties section of CONNECT, including Will Delay Interval,
Payload Format Indicator, Message Expiry Interval, Content Type, Response Topic, Correlation Data and
user properties. The will payload is binary and is not UTF-8 validated.

- A normal DISCONNECT discards the will, including a delayed one.
- `DISCONNECT_WITH_WILL_MESSAGE` publishes the will immediately and overrides the will delay.
- A reconnect with the same client identifier before the will delay elapses causes the broker to
  cancel the delayed will; automatic reconnects always resume the session with Clean Start 0.
- A will delay longer than the session expiry interval is cut short by session expiry, and a zero
  session expiry interval causes the broker to ignore the will delay. `WillOptions::getEffectiveWillDelayInterval()`
  computes this effective delay for callers (`min(willDelayInterval, sessionExpiryInterval)`, or 0 when
  the session expiry interval is zero).

#### Reconnect policy

- **Manual `connect()`**: uses the configured `Clean Start` value. Clean Start 1 resets local repository
  state (pending messages, subscriptions and in-flight state) before connecting.
- **Automatic reconnect**: always sends Clean Start 0 so a non-expired broker session can be resumed.
  If the broker overrode the Session Expiry Interval in CONNACK, that negotiated value is sent on the
  automatic reconnect instead of the original requested value.
- **Session Present**: `getConnectionInfo()->sessionPresent` reports whether the broker resumed a
  session. Pending outgoing publishes and subscribe/unsubscribe requests are replayed from logical state
  on every reconnect. When a reconnect reports `sessionPresent = false`, local subscriptions are
  re-subscribed automatically.
- **Server Reference**: never followed automatically. Redirecting requires an explicit manual
  `connect()` to the desired host/port, optionally using `getLastServerDisconnect()->serverReference` or
  `getConnectionInfo()->serverReference`.

#### Malformed or protocol-violating broker behavior

Malformed packets, invalid properties or reason codes, broker-sent client-only control packets
(CONNECT, SUBSCRIBE, UNSUBSCRIBE, PINGREQ, additional CONNACK, unsolicited AUTH) and other protocol
violations raise `Exceptions\ProtocolViolationException` (or `Exceptions\InvalidMessageException`) and
close the transport before the exception is rethrown. The client never continues operating on corrupted
protocol state; a subsequent operation requires an explicit reconnect or auto-reconnect triggered by a
new operation where configured.

## Usage

In the following, only a few very basic examples are given. For more elaborate examples, have a look at the
[`php-mqtt/client-examples` repository](https://github.com/php-mqtt/client-examples).

### Publish

A very basic publish example using QoS 0 requires only three steps: connect, publish and disconnect

```php
$server   = 'some-broker.example.com';
$port     = 1883;
$clientId = 'test-publisher';

$mqtt = new \PhpMqtt\Client\Mqtt3Client($server, $port, $clientId);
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

$mqtt = new \PhpMqtt\Client\Mqtt3Client($server, $port, $clientId);
$mqtt->connect();
$mqtt->publish('php-mqtt/client/test', 'Hello Exactly Once World!', 2);
// You can set a third optional parameter as a timeout
$mqtt->loop(true, true);
$mqtt->disconnect();
```

### Subscribe

Subscribing is a little more complex than publishing as it requires to run an event loop which reads, parses and handles messages from the broker:

```php
$server   = 'some-broker.example.com';
$port     = 1883;
$clientId = 'test-subscriber';

$mqtt = new \PhpMqtt\Client\Mqtt3Client($server, $port, $clientId);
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

$mqtt = new \PhpMqtt\Client\Mqtt3Client($server, $port, $clientId);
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

### Client Settings

As shown in the examples above, the `Mqtt3Client` takes the server, port and client id as first, second and third parameter.
As fourth parameter, the MQTT 3 protocol version can be passed as `Mqtt3ProtocolVersion` enum:
`Mqtt3ProtocolVersion::MQTT_3_1` (default) or `Mqtt3ProtocolVersion::MQTT_3_1_1`.
A fifth parameter allows passing a repository (currently, only a `MemoryRepository` is available by default).
Lastly, a logger can be passed as sixth parameter. If none is given, a null logger is used instead.
For deterministic tests, optional `Transport` and `Clock` implementations can be passed as seventh and eighth parameter.

Example:

```php
$mqtt = new \PhpMqtt\Client\Mqtt3Client(
    $server, 
    $port, 
    $clientId,
    \PhpMqtt\Client\Mqtt3ProtocolVersion::MQTT_3_1_1,
    new \PhpMqtt\Client\Repositories\MemoryRepository(),
    new Logger()
);
```

The `Logger` must implement the `Psr\Log\LoggerInterface`.

### Connection Settings

The `connect()` method of the `Mqtt3Client` takes two optional parameters:

1. A `ConnectionSettings` instance
2. A `boolean` flag indicating whether a clean session should be requested (a random client id does this implicitly)

Example:

```php
$mqtt = new \PhpMqtt\Client\Mqtt3Client($server, $port, $clientId);

$connectionSettings = (new \PhpMqtt\Client\ConnectionSettings)
    ->setConnectTimeout(3)
    ->setUseTls(true)
    ->setTlsSelfSignedAllowed(true);
    
$mqtt->connect($connectionSettings, true);
```

The `ConnectionSettings` class provides a few settings through a fluent interface. The type itself is immutable,
and a new `ConnectionSettings` instance will be created for each added option.
This also prevents changes to the connection settings after a connection has been established.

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
    
    // This flag determines if TLS should be used for the connection. The port which is used to
    // connect to the broker must support TLS connections.
    ->setUseTls(false)
    
    // This flag determines if the peer certificate is verified, if TLS is used.
    ->setTlsVerifyPeer(true)
    
    // This flag determines if the peer name is verified, if TLS is used.
    ->setTlsVerifyPeerName(true)
    
    // This flag determines if self signed certificates of the peer should be accepted.
    // Setting this to TRUE implies a security risk and should be avoided for production
    // scenarios and public services.
    ->setTlsSelfSignedAllowed(false)
    
    // The path to a Certificate Authority certificate which is used to verify the peer
    // certificate, if TLS is used.
    ->setTlsCertificateAuthorityFile(null)
    
    // The path to a directory containing Certificate Authority certificates which are
    // used to verify the peer certificate, if TLS is used.
    ->setTlsCertificateAuthorityPath(null)
    
    // The path to a client certificate file used for authentication, if TLS is used.
    //
    // The client certificate must be PEM encoded. It may optionally contain the
    // certificate chain of issuers.
    ->setTlsClientCertificateFile(null)
    
    // The path to a client certificate key file used for authentication, if TLS is used.
    //
    // This option requires ConnectionSettings::setTlsClientCertificateFile() to be used as well.
    ->setTlsClientCertificateKeyFile(null)
    
    // The passphrase used to decrypt the private key of the client certificate,
    // which in return is used for authentication, if TLS is used.
    //
    // This option requires ConnectionSettings::setTlsClientCertificateFile() and
    // ConnectionSettings::setTlsClientCertificateKeyFile() to be used as well.
    ->setTlsClientCertificateKeyPassphrase(null);

     // The TLS ALPN is used to establish a TLS encrypted mqtt connection on port 443,
     // which usually is reserved for TLS encrypted HTTP traffic.
     ->setTlsAlpn(null);
```

### Hooks

The client includes a flexible and powerful hook system to allow custom behaviors during different stages of the MQTT lifecycle. Hooks are registered using closures and can be added or removed dynamically at runtime.

> 💡 All hooks receive the MQTT client instance (`Mqtt3Client`) as their first argument, allowing full access to the client's capabilities from within the hook.

> 💡 Each hook is executed in a `try-catch` block to ensure no individual exception can crash the loop or hook processing.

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

## Features

- Supported MQTT Versions
  - [x] v3 (just don't use v3.1 features like username & password)
  - [x] v3.1
  - [x] v3.1.1
  - [ ] v5.0
- Transport
  - [x] TCP (unsecured)
  - [x] TLS (secured, verifies the peer using a certificate authority file)
- Connect
  - [x] Last Will
  - [x] Message Retention
  - [x] Authentication (username & password)
  - [x] TLS encrypted connections
  - [ ] Clean Session (can be set and sent, but the client has no persistence for QoS 2 messages)
- Publish
  - [x] QoS Level 0
  - [x] QoS Level 1 (limitation: no persisted state across sessions)
  - [x] QoS Level 2 (limitation: no persisted state across sessions)
- Subscribe
  - [x] QoS Level 0
  - [x] QoS Level 1
  - [x] QoS Level 2 (limitation: no persisted state across sessions)
- Supported Message Length: unlimited _(no limits enforced, although the MQTT protocol supports only up to 256MB which one shouldn't use even remotely anyway)_
- Logging possible (`Psr\Log\LoggerInterface` can be passed to the client)
- Persistence Drivers
  - [x] In-Memory Driver
  - [ ] Redis Driver
  
## Limitations
  
- Message flows with a QoS level higher than 0 are not persisted as the default implementation uses an in-memory repository for data.
  To avoid issues with broken message flows, use the clean session flag to indicate that you don't care about old data.
  It will not only instruct the broker to consider the connection new (without previous state), but will also reset the registered repository.
  
## Developing & Testing

### Certificates (TLS)

To run the tests (especially the TLS tests), you will need to create certificates. A command has been provided for this:

```sh
sh create-certificates.sh
```

This will create all required certificates in the `.ci/tls/` directory. The same script is used for continuous integration as well.
Make sure the certificates are readable by the broker container (`chmod a+r .ci/tls/*`).

### MQTT Broker for Testing

Running the broker-backed tests expects an MQTT broker to be running. The full suite, including the MQTT 5
feature tests, requires Mosquitto 2.x. The easiest way to run it is through Docker:

```sh
docker run --detach --rm --name mqtt-broker \
  -p 1883:1883 \
  -p 1884:1884 \
  -p 8883:8883 \
  -p 8884:8884 \
  -v "$(pwd)/.ci/tls:/mosquitto-certs:ro" \
  -v "$(pwd)/.ci/mosquitto.conf:/mosquitto/config/mosquitto.conf:ro" \
  -v "$(pwd)/.ci/mosquitto.passwd:/mosquitto/config/mosquitto.passwd:ro" \
  eclipse-mosquitto:2.1.2-alpine
```

For legacy MQTT 3 coverage you can run the same configuration with `eclipse-mosquitto:1.6-openssl`
instead. Mosquitto 1.6 does not support MQTT 5, so only the MQTT 3 suites can run against it.

When run from the project directory, this will spawn a Mosquitto MQTT broker configured with the generated TLS certificates and a custom configuration.

### Test Suites

Tests are split into explicit PHPUnit test suites so MQTT 5 coverage is selected rather than silently skipped:

| Command | Test suites | Broker requirement |
| --- | --- | --- |
| `composer test:unit` | `Unit` | None (no broker, no network) |
| `composer test:feature` | `Feature` (MQTT 3 broker tests) | Mosquitto 1.6 or 2.x |
| `composer test:mqtt5` | `Mqtt5Feature` (MQTT 5 broker tests) | Mosquitto 2.x |
| `composer test:mqtt3` | `Unit` + `Feature` | Mosquitto 1.6 or 2.x |
| `composer test:all` | `Unit` + `Feature` + `Mqtt5Feature` | Mosquitto 2.x |
| `composer test:cs` | PHPCS code style | None |
| `composer test` | `test:cs` + `test:all` | Mosquitto 2.x |

MQTT 5 feature tests live in `tests/Feature/Mqtt5` and are excluded from the `Feature` suite. They are
selected through the `Mqtt5Feature` suite instead of being skipped at runtime, so a missing broker or a
broker without MQTT 5 support fails the run loudly. The `Unit` suite never needs a broker and is the
fastest way to verify protocol logic and the test harness.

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
  `sleeps` records every requested sleep. Retry, keep-alive, message-expiry and will-delay tests should
  use this clock instead of real `usleep()` calls.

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

The GitHub Actions workflow runs PHP 8.1 through 8.6 against Mosquitto 1.6 and 2.1:

- PHPCS runs for every matrix entry.
- Mosquitto 1.6 jobs run the MQTT 3 suites (`Unit` + `Feature`).
- Mosquitto 2.1 jobs run the MQTT 3 suites plus the MQTT 5 suite (`Unit` + `Feature` + `Mqtt5Feature`).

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
the default CI matrix.

## License

`php-mqtt/client` is open-sourced software licensed under the [MIT license](LICENSE.md).
