# Migrating from `php-mqtt/client` 3.x to 4.x

Version 4 replaces duplicated host/port configuration with a single immutable `Endpoint` and moves all TLS
configuration from `ConnectionSettings` to `TlsSettings` attached to that endpoint. MQTT 5 options,
authentication callables, repositories, hooks and the protocol seams are unchanged.

## 1. Client construction

`Mqtt3Client` and `Mqtt5Client` take an `Endpoint` as their first argument instead of `host` and `port`.

```php
// 3.x
$mqtt = new Mqtt3Client('broker.example.com', 1883, 'client-id');

// 4.x
use PhpMqtt\Client\Endpoint;

$mqtt = new Mqtt3Client(
    endpoint: Endpoint::createTcp('broker.example.com', 1883),
    clientId: 'client-id',
);
```

Named arguments other than `host` and `port` keep their names; existing argument types remain valid,
and `transport:` now additionally accepts `TransportFactory`. `host:` and `port:` are no longer
constructor parameters. The `transport:` parameter accepts `Transport|TransportFactory|null`:
`null` uses `DefaultTransportFactory`, a `TransportFactory` creates the transport, and a raw `Transport`
is used directly. When an object implements both interfaces, `TransportFactory` takes precedence.
Positional calls must be updated because `host` and `port` are replaced by the single `endpoint`
argument; the relative order of all remaining parameters is unchanged. Prefer named arguments for
clarity.

| Client | 3.x positional order (after `host`, `port`) | 4.x positional order (after `endpoint`) |
| --- | --- | --- |
| `Mqtt3Client` | `clientId`, `protocol`, `repository`, `logger`, `transport`, `clock` | `clientId`, `protocol`, `repository`, `logger`, `transport`, `clock` |
| `Mqtt5Client` | `clientId`, `protocol`, `repository`, `logger`, `transport`, `clock`, `driver`, `authenticationHandler` | `clientId`, `protocol`, `repository`, `logger`, `transport`, `clock`, `driver`, `authenticationHandler` |

`getHost()` and `getPort()` still return the endpoint values (with the scheme default port resolved
when no port was configured); `getEndpoint()` exposes the endpoint object.

## 2. Endpoint schemes and TLS

TLS is enabled only by the endpoint scheme. `ConnectionSettings` no longer has `setUseTls()`,
`setTlsVerifyPeer()`, `setTlsVerifyPeerName()`, `setTlsSelfSignedAllowed()`,
`setTlsCertificateAuthorityFile()`, `setTlsCertificateAuthorityPath()`, `setTlsClientCertificateFile()`,
`setTlsClientCertificateKeyFile()`, `setTlsClientCertificateKeyPassphrase()`, `setTlsAlpn()` or
`setTlsCryptoMethod()` (nor their getters).

```php
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\EndpointScheme;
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
| `shouldUseTls()` | `$endpoint->isTls()` |

TLS peer verification and SNI use the endpoint host by default. `new TlsSettings(peerName: 'cert.example.com')`
overrides the verification and SNI name independently from the host used to open the connection.

The certificate/key filesystem checks still run when `connect()` is called and throw
`ConfigurationInvalidException`. Structural contradictions (TLS settings on a plaintext scheme, a key file
without a certificate, a passphrase without a key file, invalid host/port/WebSocket values) now throw
`InvalidArgumentException` when the `Endpoint` or `TlsSettings` is constructed.

## 3. WebSocket and proxy

The unreleased `Mqtt3Client::createWithWebSockets()` and `Mqtt5Client::createWithWebSockets()` factories were
removed in favor of endpoint schemes. `ws` and `wss` default to ports 80 and 443; pass a port explicitly for
broker-specific ports such as 8083/9001.

```php
// 3.x master (unreleased)
$mqtt = Mqtt3Client::createWithWebSockets(
    host: 'broker.example.com',
    port: 8083,
    clientId: 'client-id',
    path: '/mqtt',
);

// 4.x
$mqtt = new Mqtt3Client(
    endpoint: Endpoint::createWebSocket('broker.example.com', 8083, '/mqtt'),
    clientId: 'client-id',
);
```

For secure WebSocket use `Endpoint::createSecureWebSocket($host, $port, new TlsSettings(...), '/mqtt')`.
Custom Upgrade headers are the fourth argument of `createWebSocket()` / fifth of `createSecureWebSocket()`,
or the `webSocketHeaders` constructor argument of `Endpoint`.

`ConnectionSettings::setProxy()` and `ProxySettings` are unchanged and tunnel all four endpoint schemes.
TLS to the proxy itself (HTTPS proxies) remains unsupported.

## 4. Transports and custom transport injection

`StreamTransport` and `WebSocketTransport` now take `(Endpoint, LoggerInterface, Clock)`. Prefer the
endpoint scheme and the default transport factory; the `transport:` constructor argument accepts
`Transport|TransportFactory|null` as the way to inject a custom transport or factory for tests/advanced
use. `null` uses `DefaultTransportFactory`, a `TransportFactory` creates the transport once with the
endpoint, wrapped logger and clock, and a raw `Transport` is used directly. If an object implements both
interfaces, `TransportFactory` takes precedence. A custom transport that needs TLS configuration must
accept it in its own constructor because `connect(ConnectionSettings)` no longer carries TLS flags.

```php
// 3.x
$transport = new StreamTransport($host, $port, $logger, $clock);

// 4.x
$transport = new StreamTransport(Endpoint::createTcp($host, $port), $logger, $clock);
```

Custom `Contracts\TransportFactory` implementations are called once with the `Endpoint`, the client's
wrapped logger and the clock, and may map endpoints to application-specific transports.
