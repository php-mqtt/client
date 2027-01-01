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

[`php-mqtt/client`](https://packagist.org/packages/php-mqtt/client) is a PHP client for MQTT brokers.
It was created by and is maintained by [Marvin Mall](https://github.com/namoshek).

The package provides two clients. `Mqtt3Client` speaks MQTT 3.1 and 3.1.1. `Mqtt5Client` speaks MQTT 5.0.
Both support QoS 0, QoS 1 and QoS 2, TLS, WebSockets, HTTP CONNECT proxies, automatic reconnects,
PSR-3 logging and optional durable session storage.

## Installation

Install the package with Composer:

```bash
composer require php-mqtt/client
```

The package requires PHP 8.3 or newer.

## Upgrading from an older version

Version 4 changes client construction, TLS configuration, transports and the repository contract.
See [MIGRATE_2.x_to_4.x.md](MIGRATE_2.x_to_4.x.md) for the combined migration guide from 2.x and 3.x.

## Client classes and protocol versions

| Protocol | Client class | Protocol version enum |
| --- | --- | --- |
| MQTT 3.1 | `PhpMqtt\Client\Mqtt3Client` | `Mqtt3ProtocolVersion::MQTT_3_1` (default) |
| MQTT 3.1.1 | `PhpMqtt\Client\Mqtt3Client` | `Mqtt3ProtocolVersion::MQTT_3_1_1` |
| MQTT 5.0 | `PhpMqtt\Client\Mqtt5Client` | `Mqtt5ProtocolVersion::MQTT_5_0` (default) |

Both clients implement the shared `PhpMqtt\Client\Contracts\MqttClient` contract. Choose the client
that matches the protocol spoken by your broker. The clients do not negotiate or fall back between
MQTT 3 and MQTT 5.

Protocol versions use native PHP enums. MQTT 3 and MQTT 5 have separate version enums
(`Mqtt3ProtocolVersion` and `Mqtt5ProtocolVersion`). Passing a string such as `'3.1'` where an enum
is expected throws a `TypeError`.

QoS levels are available through the `PhpMqtt\Client\QualityOfService` constants:
`QualityOfService::AT_MOST_ONCE`, `QualityOfService::AT_LEAST_ONCE` and
`QualityOfService::EXACTLY_ONCE`.

## Connecting to a broker

Every client receives an `Endpoint` object in its constructor. The endpoint describes how to reach
the broker: TCP or TLS, plain WebSocket or secure WebSocket, host, port, and TLS settings.

### TCP and TLS

```php
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\TlsSettings;

$endpoint = Endpoint::createTcp(host: 'broker.example.com', port: 1883);

// Or use TLS:
$endpoint = Endpoint::createTls(
    host: 'broker.example.com',
    port: 8883,
    tls: new TlsSettings(certificateAuthorityFile: '/path/to/ca.crt'),
);

$mqtt = new Mqtt3Client(
    endpoint: $endpoint,
    clientId: 'example-client',
);

$settings = (new ConnectionSettings())
    ->setUsername('user')
    ->setPassword('secret');

$mqtt->connect(settings: $settings, useCleanSession: true);
$mqtt->disconnect();
```

TLS settings live in `TlsSettings`, not in `ConnectionSettings`. The main TLS options are peer
verification, hostname verification, certificate authority files, client certificates and keys,
ALPN, the TLS crypto method and an optional peer name override. TLS is enabled only when the endpoint
scheme is TLS or secure WebSocket.

### WebSockets

MQTT over WebSocket is supported for both `ws://` and `wss://`. The default transport factory creates
the matching `WebSocketTransport` automatically.

```php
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

$mqtt->connect();
```

The WebSocket path defaults to `/`. Check your broker configuration because paths such as `/mqtt` are
common but not standardized. Plain WebSocket defaults to port 80 and secure WebSocket defaults to port
443. Pass the broker port explicitly when it differs.

For secure WebSockets, attach a `TlsSettings` object to
`Endpoint::createSecureWebSocket(...)`. Custom HTTP upgrade headers are optional. Header names must be
valid HTTP header names, values must not contain control characters and automatically managed
handshake headers cannot be overridden. WebSocket compression extensions and subprotocols other than
`mqtt` are not supported.

### HTTP CONNECT proxy

MQTT over TCP, TLS, WebSocket and secure WebSocket can be tunneled through an HTTP `CONNECT` proxy.
Configure the proxy with `ProxySettings` on `ConnectionSettings`.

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
$mqtt->connect(settings: $settings, useCleanSession: true);
```

The client opens the tunnel before MQTT traffic or TLS negotiation starts. When the endpoint uses
TLS, TLS runs end to end between the client and the broker through the tunnel.

The proxy connection itself is plain TCP. HTTPS proxies and TLS-to-proxy connections are not
supported. SOCKS proxies, Digest authentication and NTLM authentication are not supported either.
Optional proxy credentials use HTTP Basic authentication.

### Connection settings

`ConnectionSettings` holds shared MQTT 3 and MQTT 5 connection options. The object is immutable and
every setter returns a new instance.

```php
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\QualityOfService;

$settings = (new ConnectionSettings())
    ->setUsername('user')
    ->setPassword('secret')
    ->setConnectTimeout(10)
    ->setKeepAliveInterval(30)
    ->setReconnectAutomatically(true)
    ->setMaxReconnectAttempts(5)
    ->setDelayBetweenReconnectAttempts(1000)
    ->setLastWillTopic('clients/example/status')
    ->setLastWillMessage('offline')
    ->setLastWillQualityOfService(QualityOfService::AT_LEAST_ONCE)
    ->setRetainLastWill(true);
```

| Setting | Default | Purpose |
| --- | --- | --- |
| `setUsername` / `setPassword` | `null` | Broker credentials |
| `useBlockingSocket` | `false` | Use a blocking socket when publishing large messages |
| `setConnectTimeout` | `60` | Connection timeout in seconds |
| `setSocketTimeout` | `5` | Idle socket timeout in seconds |
| `setResendTimeout` | `10` | Seconds before pending outgoing packets are resent |
| `setReconnectAutomatically` | `false` | Reconnect automatically after a connection loss |
| `setMaxReconnectAttempts` | `3` | Maximum reconnect attempts |
| `setDelayBetweenReconnectAttempts` | `0` | Delay between reconnect attempts in milliseconds |
| `setKeepAliveInterval` | `10` | Keep-alive interval in seconds |
| `setLastWillTopic` / `setLastWillMessage` | `null` | Last will topic and message |
| `setLastWillQualityOfService` | `0` | Last will QoS level |
| `setRetainLastWill` | `false` | Retain the last will message |
| `setProxy` | `null` | Optional `ProxySettings` instance |
| `setMqtt5Options` | `null` | Optional `Mqtt5ConnectionOptions` instance |

TLS settings belong to the endpoint. MQTT 5 specific settings belong to `Mqtt5ConnectionOptions`.
`Mqtt3Client` rejects settings that contain MQTT 5 options.

## Publishing and subscribing with MQTT 3

The following examples use `Mqtt3Client`. More runnable examples are available in the
[`examples` folder](https://github.com/php-mqtt/client/tree/master/examples).

### Publish

```php
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\QualityOfService;

$mqtt = new Mqtt3Client(
    endpoint: Endpoint::createTcp(host: 'broker.example.com', port: 1883),
    clientId: 'test-publisher',
);

$mqtt->connect(useCleanSession: true);
$mqtt->publish(
    topic: 'php-mqtt/client/test',
    message: 'Hello World!',
    qualityOfService: QualityOfService::AT_MOST_ONCE,
);
$mqtt->disconnect();
```

If no client id is passed, the client generates a random id. A random client id cannot resume an
existing session.

QoS 1 and QoS 2 publishes need the event loop to process broker acknowledgements. Without a loop
call, QoS 2 messages are not completed and QoS 1 delivery depends on the broker implementation.

```php
$mqtt->connect();
$mqtt->publish(
    topic: 'php-mqtt/client/test',
    message: 'Hello Exactly Once World!',
    qualityOfService: QualityOfService::EXACTLY_ONCE,
);

// Run the loop until all queues are empty.
$mqtt->loop(allowSleep: true, exitWhenQueuesEmpty: true);
$mqtt->disconnect();
```

### Subscribe

Subscribing requires the event loop. The loop reads packets from the socket and invokes your
callbacks.

```php
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\QualityOfService;

$mqtt = new Mqtt3Client(
    endpoint: Endpoint::createTcp(host: 'broker.example.com', port: 1883),
    clientId: 'test-subscriber',
);

$mqtt->connect(useCleanSession: true);
$mqtt->subscribe(
    topicFilter: 'php-mqtt/client/test',
    callback: function (string $topic, string $message, bool $retained, array $matchedWildcards): void {
        echo sprintf("Received message on topic [%s]: %s\n", $topic, $message);
    },
    qualityOfService: QualityOfService::AT_MOST_ONCE,
);
$mqtt->loop(allowSleep: true);
$mqtt->disconnect();
```

Call `$mqtt->interrupt()` to stop the loop before its next iteration. This is useful for graceful
shutdowns, for example from a `pcntl_signal` handler.

```php
pcntl_async_signals(true);

$mqtt = new Mqtt3Client(
    endpoint: Endpoint::createTcp(host: 'broker.example.com', port: 1883),
    clientId: 'test-subscriber',
);

pcntl_signal(SIGINT, function () use ($mqtt): void {
    $mqtt->interrupt();
});

$mqtt->connect(useCleanSession: true);
$mqtt->loop(allowSleep: true);
$mqtt->disconnect();
```

### Subscription callbacks

Subscription callbacks run synchronously inside the event loop. While a callback runs, the client
cannot process other messages, send keep-alive packets or handle broker acknowledgements.

Keep callbacks short and non-blocking. Write messages to a queue or database and process them in a
separate worker when the work is slow. Do not call `loop()` or `loopOnce()` from a callback and do not
change the connection from inside a callback.

Exceptions thrown by a callback are caught and logged. Other subscriptions and the client keep
running. A failed callback is not retried by the client.

For QoS 1 messages, the client sends PUBACK after all matching callbacks and message received hooks
have run. Slow callbacks delay the acknowledgement and can cause the broker to resend the message.
Delivery is at least once, so callbacks must be idempotent and tolerate duplicates.

### Client constructor

`Mqtt3Client` takes an `Endpoint` as its first argument. The remaining arguments are optional.

```php
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\Repositories\MemoryRepository;

$mqtt = new Mqtt3Client(
    endpoint: Endpoint::createTcp(host: 'broker.example.com', port: 1883),
    clientId: 'test-publisher',
    protocol: Mqtt3ProtocolVersion::MQTT_3_1_1,
    repository: new MemoryRepository(),
    logger: $logger,
);
```

The `repository` defaults to `MemoryRepository`. Use `SqliteRepository` or `RedisRepository` when
session state must survive process restarts. The `logger` accepts any PSR-3 logger. The `transport`
and `clock` arguments are available for custom transports and deterministic tests.

## Hooks

Hooks let you add behavior at different points in the client lifecycle. Register them with a closure
and unregister them with the same closure or with no arguments to remove all handlers for that hook.
Every hook receives the client instance as its first argument. Exceptions from hooks are caught and
do not stop the event loop.

### Loop event hook

Runs on every loop iteration. It is useful for timeouts and periodic work.

```php
$callback = function (Mqtt3Client $mqtt, float $elapsedTime): void {
    echo "Running for {$elapsedTime} seconds already.";
};

$mqtt->registerLoopEventHandler($callback);
$mqtt->unregisterLoopEventHandler($callback);
$mqtt->unregisterLoopEventHandler();
```

### Publish event hook

Runs whenever the client publishes a message.

```php
$callback = function (
    Mqtt3Client $mqtt,
    string $topic,
    string $message,
    ?int $messageId,
    int $qualityOfService,
    bool $retain
): void {
    echo "Published to [{$topic}]: {$message}";
};

$mqtt->registerPublishEventHandler($callback);
$mqtt->unregisterPublishEventHandler($callback);
```

### Message received event hook

Runs when a subscribed message is received.

```php
$callback = function (
    Mqtt3Client $mqtt,
    string $topic,
    string $message,
    int $qualityOfService,
    bool $retained
): void {
    echo "Message on [{$topic}]: {$message}";
};

$mqtt->registerMessageReceivedEventHandler($callback);
$mqtt->unregisterMessageReceivedEventHandler($callback);
```

### Connected event hook

Runs when the client connects, including automatic reconnects.

```php
$callback = function (Mqtt3Client $mqtt, bool $isAutoReconnect): void {
    echo $isAutoReconnect ? 'Auto-reconnected.' : 'Connected.';
};

$mqtt->registerConnectedEventHandler($callback);
$mqtt->unregisterConnectedEventHandler($callback);
```

`Mqtt5Client` supports the same hooks and adds `registerServerDisconnectEventHandler()` and
`unregisterServerDisconnectEventHandler()`. Message received hooks receive `MessageContext` as an
extra argument on MQTT 5.

## MQTT 5 support

`Mqtt5Client` implements MQTT 5.0 with connection and session properties, publish properties,
reason codes, subscription options and identifiers, typed message contexts, flow control, packet size
limits, topic aliases, message expiry, will properties and delay, enhanced authentication,
client and server DISCONNECT handling, and session recovery.

### Quick start

Publish with QoS 1 and wait for the acknowledgement:

```php
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\QualityOfService;

$mqtt = new Mqtt5Client(
    endpoint: Endpoint::createTcp(host: 'broker.example.com', port: 1883),
    clientId: 'mqtt5-publisher',
);

$settings = (new ConnectionSettings())
    ->setUsername('user')
    ->setPassword('secret')
    ->setMqtt5Options(new Mqtt5ConnectionOptions(
        cleanStart: true,
        sessionExpiryInterval: 0,
    ));

$mqtt->connect(settings: $settings);
$mqtt->publish(
    topic: 'php-mqtt/client/test',
    message: 'Hello MQTT 5!',
    qualityOfService: QualityOfService::AT_LEAST_ONCE,
);
$mqtt->loop(allowSleep: true, exitWhenQueuesEmpty: true);
$mqtt->disconnect();
```

Subscribe with MQTT 5 subscription options and read the message context:

```php
use PhpMqtt\Client\AcknowledgementResult;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\MessageContext;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\RetainHandling;
use PhpMqtt\Client\SubscribeOptions;
use PhpMqtt\Client\SubscriptionOptions;
use PhpMqtt\Client\UserProperty;

$mqtt = new Mqtt5Client(
    endpoint: Endpoint::createTcp(host: 'broker.example.com', port: 1883),
    clientId: 'mqtt5-subscriber',
);

$mqtt->connect(settings: (new ConnectionSettings())->setMqtt5Options(
    new Mqtt5ConnectionOptions(cleanStart: true),
));

$mqtt->subscribeWithOptions(
    SubscribeOptions::single(subscription: new SubscriptionOptions(
        topicFilter: 'sensors/+/temperature',
        qualityOfService: QualityOfService::AT_LEAST_ONCE,
        noLocal: true,
        retainAsPublished: false,
        retainHandling: RetainHandling::SEND_IF_NEW,
        subscriptionIdentifier: 7,
        userProperties: [new UserProperty(name: 'consumer', value: 'readme-example')],
        callback: function (
            string $topic,
            string $message,
            bool $retained,
            array $matchedWildcards,
            MessageContext $context,
        ): void {
            echo sprintf(
                "Received on [%s] with subscription ids [%s]: %s\n",
                $topic,
                implode(',', $context->getSubscriptionIdentifiers()),
                $message,
            );
        },
    )),
    onAcknowledged: function (AcknowledgementResult $result): void {
        foreach ($result->filterResults as $filterResult) {
            if ($filterResult->isError()) {
                error_log(sprintf(
                    'Subscription [%s] rejected with [%s]',
                    $filterResult->topicFilter,
                    $filterResult->reasonCode->name,
                ));
            }
        }
    },
);

$mqtt->loop(allowSleep: true);
```

The simpler `subscribe()` and `unsubscribe()` methods are also available on `Mqtt5Client`.
`subscribeWithOptions()` and `unsubscribeWithOptions()` return an `AcknowledgementHandle` and accept an
optional completion callback for the SUBACK or UNSUBACK result.

### Connection options and sessions

MQTT 5 connection options are passed through `ConnectionSettings::setMqtt5Options()`.

```php
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\OutboundTopicAliasPolicy;
use PhpMqtt\Client\QualityOfService;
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
    userProperties: [new UserProperty(name: 'app', value: 'readme-example')],
    will: new WillOptions(
        topic: 'clients/readme-example/status',
        payload: 'offline',
        qualityOfService: QualityOfService::AT_LEAST_ONCE,
        retain: true,
        willDelayInterval: 30,
    ),
    outboundTopicAliasPolicy: new OutboundTopicAliasPolicy(maximumAliases: 16),
));

$mqtt = new Mqtt5Client(
    endpoint: Endpoint::createTcp(host: 'broker.example.com', port: 1883),
    clientId: 'readme-example',
);
$mqtt->connect(settings: $settings);

$info = $mqtt->getConnectionInfo();
```

| Option | Default | Meaning |
| --- | --- | --- |
| `cleanStart` | `false` | Start a fresh broker session instead of resuming one |
| `sessionExpiryInterval` | `0` | Seconds the broker keeps the session after disconnect |
| `receiveMaximum` | `65535` | Maximum unacknowledged inbound QoS 1 or QoS 2 packets |
| `maximumPacketSize` | `268_435_455` | Maximum inbound packet size accepted by the client |
| `topicAliasMaximum` | `0` | Highest inbound topic alias accepted by the client |
| `requestResponseInformation` | `false` | Ask the broker for response information |
| `requestProblemInformation` | `true` | Allow the broker to send reason strings and user properties |
| `userProperties` | `[]` | User properties sent in CONNECT |
| `authenticationMethod` / `authenticationData` | `null` | Enhanced authentication settings |
| `will` | `null` | `WillOptions` for the last will message |
| `outboundTopicAliasPolicy` | `null` | Optional automatic outbound topic alias policy |

When no `Mqtt5ConnectionOptions` are configured, the second argument of `connect()` is mapped to Clean
Start. When MQTT 5 options are present, `cleanStart` from the options takes precedence.

`getConnectionInfo()` returns the negotiated `ConnectionInfo` while connected and `null` otherwise.
It exposes the session present flag, reason code, assigned client identifier, server keep alive,
receive maximum, maximum packet size, maximum QoS, retain availability, topic alias maximum,
wildcard, shared and subscription identifier availability, session expiry interval, response
information, server reference, authentication details, reason string and user properties.

#### Reconnect behavior

- Manual `connect()` uses the configured `cleanStart` value. `cleanStart: true` resets local repository
  state before connecting.
- Automatic reconnect always uses Clean Start 0 so a non-expired broker session can be resumed. If the
  broker overrode the session expiry interval in CONNACK, the negotiated value is used on reconnect.
- When `sessionPresent` is `true`, pending publishes and subscribe or unsubscribe requests are replayed.
- When `sessionPresent` is `false`, pending session state is discarded and pending operation handles are
  settled with an error. Local subscriptions are subscribed again automatically, except filters with a
  pending unsubscribe.
- Server references are never followed automatically. Reconnect manually if you want to follow a
  redirect.

### Publishing with properties and acknowledgements

`publishWithOptions()` accepts an immutable `PublishOptions` object and an optional completion
callback. It returns an `AcknowledgementHandle` for QoS 1 and QoS 2. QoS 0 returns `null`.

```php
use PhpMqtt\Client\AcknowledgementResult;
use PhpMqtt\Client\PayloadFormatIndicator;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\UserProperty;

$handle = $mqtt->publishWithOptions(
    topic: 'devices/42/telemetry',
    message: json_encode(['temperature' => 21.5]),
    qualityOfService: QualityOfService::AT_LEAST_ONCE,
    retain: false,
    options: new PublishOptions(
        payloadFormatIndicator: PayloadFormatIndicator::UTF8,
        messageExpiryInterval: 60,
        contentType: 'application/json',
        responseTopic: 'devices/42/commands',
        correlationData: 'request-123',
        userProperties: [new UserProperty(name: 'schema', value: 'v2')],
    ),
    onAcknowledged: function (AcknowledgementResult $result): void {
        if ($result->isError()) {
            error_log(sprintf('Publish failed with reason code [%s]', $result->reasonCode->name));
        }
    },
);

$mqtt->loop(allowSleep: true, exitWhenQueuesEmpty: true);
```

`PublishOptions` supports payload format indicator, message expiry interval, content type, response
topic, correlation data, user properties and topic alias. Inbound values are available through
`ReceivedMessage::$properties` and `MessageContext::getProperties()`.

An `AcknowledgementResult` exposes the reason code, reason string, user properties, packet id, filter
results and helpers such as `isSuccess()`, `isError()`, `getFilterResult()` and `hasFilterErrors()`.
QoS 1 completes on PUBACK. QoS 2 completes on PUBCOMP after PUBREC and PUBREL. Negative acknowledgements
settle the handle as an error and release flow-control credit.

Acknowledgement callbacks run once when the matching packet arrives during `loop()` or `loopOnce()`.
A callback registered after settlement runs immediately. Pending publishes are replayed on automatic
reconnect from repository state.

#### Request and response pattern

MQTT 5 defines Response Topic and Correlation Data properties but does not define a request/response
API. The client passes both properties through. Applications can build the correlation handling they
need with a small amount of code.

```php
use PhpMqtt\Client\MessageContext;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\QualityOfService;

$pendingRequests = [];
$responseTopic = 'clients/requester/replies';

$mqtt->subscribe($responseTopic, function (
    string $topic,
    string $message,
    bool $retained,
    array $matchedWildcards,
    MessageContext $context,
) use (&$pendingRequests): void {
    $correlationId = $context->getProperties()->correlationData;

    if ($correlationId === null || !isset($pendingRequests[$correlationId])) {
        return;
    }

    $pending = $pendingRequests[$correlationId];
    unset($pendingRequests[$correlationId]);
    $pending($message);
});

$correlationId = bin2hex(random_bytes(16));
$pendingRequests[$correlationId] = function (string $reply): void {
    // Handle the correlated reply. Keep handlers idempotent.
};

$mqtt->publishWithOptions(
    topic: 'services/echo/requests',
    message: 'ping',
    qualityOfService: QualityOfService::AT_LEAST_ONCE,
    options: new PublishOptions(
        responseTopic: $responseTopic,
        correlationData: $correlationId,
    ),
);
```

A responder reads `responseTopic` and `correlationData` from the request properties and copies both
into the response `PublishOptions`. Keep pending requests in application state. Because delivery is at
least once, ignore unknown or duplicate correlations and make handlers idempotent.

### Subscriptions and message context

`SubscribeOptions` contains a list of `SubscriptionOptions` objects, one per topic filter.
`SubscriptionOptions` supports topic filter, callback, QoS, No Local, Retain As Published, Retain
Handling, subscription identifier and user properties.

Subscribe requests are split when packet-level settings differ. Local subscription metadata is
registered before sending SUBSCRIBE, so an early PUBLISH is not lost. Rejected filters are removed
again. Successful or already-unsubscribed UNSUBSCRIBE results remove the local subscription.

`AcknowledgementResult::$filterResults` contains one `TopicFilterResult` per topic filter. Each result
exposes the topic filter, reason code, `isSuccess()` and `isError()`.

Broker capabilities are enforced before sending. Requesting a QoS above the broker maximum, retained
messages when retention is unavailable, unavailable wildcard or shared subscriptions, or unavailable
subscription identifiers raises `UnsupportedFeatureException`.

Callbacks receive topic, payload, retained flag, matched wildcards and `MessageContext`. The message
received hook runs once per PUBLISH. If multiple filters match, each matching local subscription gets
its own callback.

`MessageContext` exposes the `ReceivedMessage`, subscription identifiers, matched wildcards, topic
filter, raw and delivered retained flags, Retain As Published and Retain Handling. The
`ReceivedMessage` contains the topic, payload, QoS, duplicate flag, retained flag, packet id and typed
publish properties.

```php
use PhpMqtt\Client\MessageContext;

$mqtt->subscribe('devices/+/telemetry', function (
    string $topic,
    string $message,
    bool $retained,
    array $matchedWildcards,
    MessageContext $context,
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

Callback exceptions are caught and logged so other subscriptions and acknowledgements continue.
Callbacks are synchronous and should be short and idempotent.

### Flow control, packet size, topic aliases and message expiry

```php
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\OutboundTopicAliasPolicy;
use PhpMqtt\Client\PublishOptions;
use PhpMqtt\Client\QualityOfService;

$mqtt = new Mqtt5Client(
    endpoint: Endpoint::createTcp(host: 'broker.example.com', port: 1883),
    clientId: 'mqtt5-limits',
);

$mqtt->connect(settings: (new ConnectionSettings())->setMqtt5Options(
    new Mqtt5ConnectionOptions(
        receiveMaximum: 50,
        maximumPacketSize: 65536,
        topicAliasMaximum: 8,
        outboundTopicAliasPolicy: new OutboundTopicAliasPolicy(maximumAliases: 8),
    ),
));

for ($i = 0; $i < 200; $i++) {
    $mqtt->publishWithOptions(
        topic: 'devices/42/telemetry',
        message: json_encode(['sequence' => $i]),
        qualityOfService: QualityOfService::AT_LEAST_ONCE,
        options: new PublishOptions(
            topicAlias: 1,
            messageExpiryInterval: 300,
        ),
    );
}

$mqtt->loop(allowSleep: true, exitWhenQueuesEmpty: true);
```

- **Receive Maximum outbound:** the broker receive maximum limits how many QoS 1 and QoS 2 publishes
  can be unacknowledged at once. Extra publishes are queued and sent as acknowledgements arrive.
- **Receive Maximum inbound:** the client advertises its `receiveMaximum` and disconnects if the broker
  exceeds it.
- **Maximum Packet Size:** outbound packets are checked against the broker maximum before they are
  stored or sent. Inbound packets are checked against the client `maximumPacketSize` before the packet
  body is buffered.
- **Topic aliases:** `PublishOptions::$topicAlias` uses a manual alias between 1 and the broker
  `topicAliasMaximum`. An empty topic reuses an established alias. Automatic outbound aliases are
  optional through `OutboundTopicAliasPolicy`. Automatic aliases use least recently used reuse, never
  evict manual aliases and fall back to the full topic when capacity or packet size does not allow an
  alias. Alias mappings are connection local and reset on reconnect. Queued and replayed publishes
  keep the full topic so they can establish aliases on the new connection.
- **Message expiry:** `PublishOptions::$messageExpiryInterval` starts a deadline when the message is
  first published. Expired queued publishes are dropped. Remaining intervals are reduced on resend or
  replay. Pending inbound QoS 2 messages also expire before PUBREL delivery.

### Enhanced authentication

Pass an authentication handler to the constructor or through `setAuthenticationHandler()`. The
handler receives an `AuthenticationChallenge` and returns binary authentication data for the next
AUTH packet or `null` to omit the data.

```php
use PhpMqtt\Client\AuthenticationChallenge;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;

$mqtt = new Mqtt5Client(
    endpoint: Endpoint::createTcp(host: 'broker.example.com', port: 1883),
    clientId: 'client-id',
    authenticationHandler: function (AuthenticationChallenge $challenge): ?string {
        return computeProof($challenge);
    },
);

$mqtt->connect(settings: (new ConnectionSettings())->setMqtt5Options(
    new Mqtt5ConnectionOptions(
        cleanStart: true,
        authenticationMethod: 'SCRAM-SHA-1',
        authenticationData: $initialData,
    ),
));

$mqtt->reauthenticate();
```

Authentication method and data are sent in CONNECT. Authentication data is binary and is not UTF-8
validated. The handler receives the method, server data, reason code, re-authentication flag, round,
reason string and user properties.

Authentication exchanges are limited to 8 broker challenges during the handshake and during
re-authentication. A mismatched method, missing handler or handler exception aborts authentication
with `EnhancedAuthenticationException`. Re-authentication requires an authentication method in the
connection options and closes the connection on failure.

The client implements the AUTH exchange itself. It does not include SASL mechanisms such as SCRAM or
Kerberos. Your handler computes the proofs. Passwords, authentication data and raw packets are never
logged.

### Disconnecting and server initiated disconnects

```php
use PhpMqtt\Client\DisconnectOptions;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\ReasonCode;
use PhpMqtt\Client\ServerDisconnect;
use PhpMqtt\Client\UserProperty;

$mqtt->registerServerDisconnectEventHandler(function (
    Mqtt5Client $client,
    ServerDisconnect $disconnect,
): void {
    if ($disconnect->isRedirection()) {
        error_log(sprintf('Broker requested redirect to [%s]', $disconnect->serverReference ?? 'unknown'));
    }
});

$mqtt->disconnectWithOptions(new DisconnectOptions(
    reasonCode: ReasonCode::SUCCESS,
    sessionExpiryInterval: 0,
    reasonString: 'Application shutting down',
    userProperties: [new UserProperty(name: 'shutdown', value: 'graceful')],
));
```

`disconnect()` sends a normal disconnect and discards a configured will.
`disconnectWithOptions()` allows a reason code, session expiry override, reason string and user
properties. `DISCONNECT_WITH_WILL_MESSAGE` publishes the will immediately and requires a configured
will.

A DISCONNECT from the broker closes the transport and is exposed through `getLastServerDisconnect()`
and the server disconnect hook. The `ServerDisconnect` object contains the reason code, session expiry
interval, reason string, user properties and server reference.

Server redirection reason codes and server references are logged and exposed but never followed
automatically. Reconnect manually if your application chooses to follow a redirect. Invalid server
DISCONNECT packets raise `ProtocolViolationException` and close the connection.

### Will properties and delay

`WillOptions` supports will delay, payload format indicator, message expiry, content type, response
topic, correlation data and user properties. The will payload is binary.

```php
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\UserProperty;
use PhpMqtt\Client\WillOptions;

$settings = (new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(
    cleanStart: true,
    sessionExpiryInterval: 120,
    will: new WillOptions(
        topic: 'clients/42/status',
        payload: 'offline',
        qualityOfService: QualityOfService::AT_LEAST_ONCE,
        retain: true,
        willDelayInterval: 30,
        contentType: 'text/plain',
        userProperties: [new UserProperty(name: 'client', value: '42')],
    ),
));

$mqtt = new Mqtt5Client(
    endpoint: Endpoint::createTcp(host: 'broker.example.com', port: 1883),
    clientId: 'client-42',
);
$mqtt->connect(settings: $settings);
```

A normal disconnect discards the will, including a delayed will. `DISCONNECT_WITH_WILL_MESSAGE`
publishes it immediately. A reconnect with the same client id before the delay elapses cancels the
delayed will on the broker. The will delay is capped by the session expiry interval.
`WillOptions::getEffectiveWillDelayInterval()` returns the effective delay for a given session expiry
interval.

### Malformed broker behavior

Malformed packets, invalid properties or reason codes, and broker-sent client-only control packets
raise `ProtocolViolationException` or `InvalidMessageException`. The client closes the transport and
does not continue on corrupted protocol state. A later operation requires an explicit `connect()` call.

### Supported MQTT 5 features

| Feature | Status | Notes |
| --- | --- | --- |
| MQTT 5 connect and CONNACK | Supported | Protocol level 5, CONNACK reason codes and negotiated capabilities |
| Connection and session properties | Supported | Clean Start, session expiry, receive maximum, packet size, topic alias maximum, user properties, authentication and will properties |
| Publish QoS 0, 1 and 2 | Supported | PUBACK, PUBREC, PUBREL and PUBCOMP with reason codes and properties |
| Publish properties | Supported | Properties are encoded, decoded and exposed. Message expiry, subscription identifiers, payload format validation and topic aliases also receive protocol handling |
| Payload Format Indicator | Supported | Payloads marked as UTF-8 are validated on encode and decode |
| Subscribe and unsubscribe | Supported | Subscription options, identifiers, user properties and per-filter results |
| Broker capability checks | Supported | Unsupported QoS, retained messages, filters or subscription identifiers raise `UnsupportedFeatureException` |
| Inbound message context | Supported | Callbacks receive `MessageContext` with typed properties, subscription identifiers and wildcards |
| Sessions and reconnect | Supported | Session present, expiry negotiation, replay, state reset and automatic resubscription |
| Flow control | Supported | Outbound receive maximum credits and inbound receive maximum enforcement |
| Maximum packet size | Supported | Enforced for outbound and inbound packets |
| Topic aliases | Supported | Manual aliases and opt-in automatic outbound aliases |
| Message expiry | Supported | Expiry for queued, replayed and inbound QoS 2 messages |
| Will properties and delay | Supported | Will properties, delay and `DISCONNECT_WITH_WILL_MESSAGE` |
| Enhanced authentication | Supported | Application handler, bounded AUTH exchange and re-authentication |
| Client and server DISCONNECT | Supported | Reason codes, properties, server disconnect hook and last disconnect info |
| Shared subscriptions | Supported | `$share/<group>/<topic>` filters with capability checks |
| Durable session storage | Supported | SQLite and Redis repositories in addition to the in-memory default |
| Server redirection | Not supported | Server references are exposed and logged but not followed automatically |
| Request and response helpers | Not provided | Response Topic and Correlation Data are pass-through properties with a manual pattern |

### Unsupported MQTT 5 behavior

- **Automatic server redirection.** Server references and redirect reason codes are exposed and logged
  as warnings. Follow them only with a manual reconnect. A redirect DISCONNECT without a server
  reference is a protocol violation.
- **Built-in SASL mechanisms.** The client implements the AUTH exchange and re-authentication flow but
  ships no SCRAM, Kerberos or other mechanism. Provide an authentication handler.
- **Request and response helpers.** Response Topic and Correlation Data are passed through. The client
  provides no correlation routing or synchronous request method. Use the manual pattern above.
- **Other MQTT 5 features not listed in the support table.** Treat features outside the table as
  unsupported.

## Durable session storage

By default, `Mqtt5Client` and `Mqtt3Client` use `MemoryRepository`. Pending QoS 1 and QoS 2 flows,
subscriptions, packet identifiers and session metadata then live only for the current PHP process.

Two optional durable repositories ship with the package:

- `Repositories\SqliteRepository` stores session state in SQLite and requires the `pdo_sqlite`
  extension.
- `Repositories\RedisRepository` stores session state in Redis and requires the `ext-redis`
  extension plus an injected connected `\Redis` client.

Both extensions are optional and listed under `suggest` in `composer.json`. Constructing a repository
without its extension throws a clear `RepositoryException`.

Repository state contains wire state only. Subscription callbacks and other runtime state are not
persisted. After a process restart, create the client with the same client id and repository session
namespace, then bind callbacks again with `subscribe()`. Delivery is at least once, so callbacks must
be idempotent and tolerate duplicates.

For session resumption, use a stable client id and configure a non-zero MQTT 5 session expiry
interval. A random client id cannot resume a session.

### SQLite

```php
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\Repositories\SqliteRepository;

$clientId = 'orders-worker-1';
$endpoint = Endpoint::createTcp(host: 'broker.example.com', port: 1883);

$repository = SqliteRepository::createForFile(
    databasePath: '/var/lib/app/mqtt-sessions.sqlite',
    sessionId: $clientId . '@tcp://broker.example.com:1883',
);

$client = new Mqtt5Client(
    endpoint: $endpoint,
    clientId: $clientId,
    repository: $repository,
);

$settings = (new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(
    cleanStart: false,
    sessionExpiryInterval: 3600,
));

$client->connect(settings: $settings);
```

You can also pass an existing `PDO` connection to `SqliteRepository::create()`. The repository
supports a configurable busy timeout and SQLite synchronous mode, and enables WAL mode for file
databases.

Each repository instance is bound to one session namespace. One client process should own a logical
session at a time. Concurrent writers to the same namespace are not supported. Use one repository
instance per client and do not share a PDO connection between concurrent writers.

The repository stores payloads and binary correlation data unchanged, stores timestamps in UTC
microseconds, handles schema versions and reports storage, lock and schema errors through
`RepositoryException` subclasses. Back up the database like any other application data.

### Redis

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
);

$client = new Mqtt5Client(
    endpoint: $endpoint,
    clientId: $clientId,
    repository: $repository,
);

$settings = (new ConnectionSettings())->setMqtt5Options(new Mqtt5ConnectionOptions(
    cleanStart: false,
    sessionExpiryInterval: 3600,
));

$client->connect(settings: $settings);
```

Each repository instance combines its key prefix with a session namespace. Do not configure another
key prefix or serializer on the injected Redis connection. One client process should own a logical
session at a time. The factory accepts `watchRetries` and `retryDelayMs` to configure contention
retries. Concurrent writers are retried a limited number of times and then fail with
`RepositoryLockedException`.

Redis persistence and backups are the responsibility of the application. The repository stores
records as JSON, stores binary payloads and correlation data as base64, stores timestamps in UTC
microseconds and reports storage and schema errors through `RepositoryException` subclasses.

## Using MQTT 3 and MQTT 5 together

An application can use both clients at the same time when separate connections are needed.

```php
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt5Client;
use PhpMqtt\Client\Mqtt5ConnectionOptions;
use PhpMqtt\Client\Repositories\MemoryRepository;

$endpoint = Endpoint::createTcp(host: 'broker.example.com', port: 1883);

$mqtt3 = new Mqtt3Client(
    endpoint: $endpoint,
    clientId: 'legacy-client',
    repository: new MemoryRepository(),
);
$mqtt5 = new Mqtt5Client(
    endpoint: $endpoint,
    clientId: 'modern-client',
    repository: new MemoryRepository(),
);

$baseSettings = (new ConnectionSettings())
    ->setUsername('user')
    ->setPassword('secret');

$mqtt3->connect(settings: $baseSettings);
$mqtt5->connect(settings: $baseSettings->setMqtt5Options(
    new Mqtt5ConnectionOptions(cleanStart: true, sessionExpiryInterval: 3600),
));
```

Keep these rules in mind:

- Each client owns its connection, subscriptions, pending messages, hooks and event loop.
- Never share a repository instance between an MQTT 3 client and an MQTT 5 client.
- `ConnectionSettings` can be reused because it is immutable. Settings with MQTT 5 options are only
  valid for `Mqtt5Client`.
- Use different client ids when both clients connect to the same broker.
- Run the clients in separate processes or interleave `loopOnce()` calls in one process. Do not call
  another client's loop or change its connection from inside a callback.
- Hooks are registered per client. MQTT 5 message received hooks receive `MessageContext` as an extra
  argument.

## Limitations

- Subscription callbacks and hooks run synchronously inside the event loop. Keep them short,
  non-blocking and idempotent.
- Pending QoS 1 and QoS 2 state is lost on process exit with the default `MemoryRepository`. Use
  `SqliteRepository` or `RedisRepository` when state must survive a restart.
- HTTP proxies must be plain TCP HTTP `CONNECT` proxies. HTTPS proxies, SOCKS proxies, Digest
  authentication and NTLM authentication are not supported.
- On `Mqtt3Client`, automatic reconnect cannot be combined with a clean session. This restriction
  does not apply to `Mqtt5Client`, which always uses Clean Start 0 for automatic reconnects.
- On `Mqtt3Client`, the clean session flag resets the repository. QoS 2 state does not survive a clean
  session reconnect.
- The MQTT 3 resend timeout applies to the client's own unacknowledged outgoing PUBLISH, SUBSCRIBE and
  UNSUBSCRIBE packets. It is not a broker-side retry timeout.
- The default MQTT 5 connection options use Clean Start `false` and session expiry `0`. With a zero
  session expiry interval, the broker discards the session on disconnect. Use a non-zero expiry
  interval and a stable client id when you need session resumption.
- The MQTT 5 connection options `receiveMaximum`, `maximumPacketSize` and `topicAliasMaximum` describe
  what the client accepts from the broker. The broker CONNACK controls outbound limits.
- Automatic outbound topic aliases are opt-in through `OutboundTopicAliasPolicy`. Alias mappings are
  connection local. There is no per-message switch to disable aliases while a policy is active.
  Supplying `PublishOptions::$topicAlias` bypasses automatic assignment for that publish.
- Only `MemoryRepository`, `SqliteRepository` and `RedisRepository` ship with the package. Other
  storage backends require a custom `Contracts\Repository` implementation.
- MQTT 5 features outside the support table and the unsupported behavior list are not supported.

## Development and testing

### Test certificates

The TLS tests need certificates. Generate them with the provided script:

```bash
sh create-certificates.sh
chmod a+r .ci/tls/*
```

The certificates are written to `.ci/tls/` and are also used by continuous integration.

### Broker, Redis and proxy services

Broker-backed tests expect an MQTT broker and an HTTP CONNECT proxy. Redis repository and persistent
session tests also expect Redis on `127.0.0.1:6379`. MQTT 5 tests need an MQTT 5 broker such as
Mosquitto 2.x or EMQX 6.x.

Start the local services with Docker Compose:

```bash
sh create-certificates.sh
chmod a+r .ci/tls/*
docker compose up --detach --wait
```

The compose setup starts Mosquitto, Redis and Tinyproxy. Ports `9001` and `9002` expose WebSocket and
secure WebSocket listeners. Stop the services with `docker compose down`.

For MQTT 3 only tests against Mosquitto 1.6, use the older image:

```bash
MQTT_BROKER_IMAGE=eclipse-mosquitto:1.6-openssl docker compose up --detach --wait
```

### Test suites

| Command | Test suites | Broker requirement |
| --- | --- | --- |
| `composer test:unit` | `Unit` | None |
| `composer test:feature` | `Feature` | Mosquitto 1.6 or 2.x |
| `composer test:mqtt5` | `Mqtt5Feature` | Mosquitto 2.x or EMQX 6.x |
| `composer test:mqtt3` | `Unit` and `Feature` | Mosquitto 1.6 or 2.x |
| `composer test:all` | `Unit`, `Feature` and `Mqtt5Feature` | Mosquitto 2.x or EMQX 6.x |
| `composer test:cs` | PHPCS code style | None |
| `composer test` | PHPCS and all test suites | Mosquitto 2.x or EMQX 6.x |

A local verification run looks like this:

```bash
composer test:cs
composer test:unit
composer test:mqtt3
composer test:mqtt5
```

The `Unit` suite needs no broker and is the fastest way to verify protocol logic. MQTT 5 feature tests
live in a dedicated suite, so a missing broker or an MQTT 3 only broker fails the run instead of
skipping tests silently.

### Continuous integration

GitHub Actions runs on pushes to `master` and on pull requests. The matrix covers PHP 8.3 to 8.6 with
Mosquitto 1.6 and 2.1. A separate PHP 8.4 job runs against EMQX 6.3.4. Every job runs PHPCS. Mosquitto
1.6 jobs run the MQTT 3 suites. Mosquitto 2.1 jobs and the EMQX job run the MQTT 3 and MQTT 5 suites.

### External broker tests

The broker-backed suites read their endpoints from environment variables defined in `phpunit.xml`.
To run against an external MQTT 5 broker, override the variables:

```bash
MQTT_BROKER_HOST=broker.example.com \
MQTT_BROKER_PORT=1883 \
MQTT_BROKER_PORT_WITH_AUTHENTICATION=1884 \
composer test:mqtt5
```

Set `SKIP_TLS_TESTS=true` when the external broker has no TLS listeners. Proxy tests use the
`MQTT_BROKER_PROXY_*` variables. Set `MQTT_BROKER_PROXY_HOST=` and `MQTT_BROKER_PROXY_PORT=0` to skip
proxy tests against an external broker.

## License

`php-mqtt/client` is open-source software licensed under the [MIT license](LICENSE.md).
