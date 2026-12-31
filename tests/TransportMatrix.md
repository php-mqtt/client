# v4 transport test matrix

This file describes which endpoint/transport combinations are covered by automated tests for the
`Endpoint`, `EndpointScheme`, `TlsSettings` and `TransportFactory` implementation, and which
combinations are intentionally not supported or are skipped when the local environment cannot
provide them.

## Broker-backed feature matrix

Both protocol clients are exercised against a real MQTT broker for every supported endpoint scheme,
directly and through the Tinyproxy HTTP `CONNECT` proxy:

| Endpoint scheme | Direct | HTTP `CONNECT` proxy | MQTT 3 coverage | MQTT 5 coverage |
| --- | --- | --- | --- | --- |
| `tcp` (plaintext TCP) | yes | yes | `Feature\V4TransportMatrixTest`, `Feature\ProxyTransportTest` | `Feature\Mqtt5\Mqtt5TransportMatrixTest`, `Feature\Mqtt5\Mqtt5ProxyTransportTest` |
| `tls` (TLS over TCP) | yes | yes (end-to-end broker TLS inside the tunnel) | `Feature\V4TransportMatrixTest`, `Feature\ConnectWithTlsSettingsTest`, `Feature\ProxyTransportTest` | `Feature\Mqtt5\Mqtt5TransportMatrixTest` |
| `ws` (MQTT over WebSocket) | yes | yes (WebSocket inside the tunnel) | `Feature\V4TransportMatrixTest`, `Feature\Mqtt3WebSocketTest`, `Feature\ProxyTransportTest` | `Feature\Mqtt5\Mqtt5TransportMatrixTest`, `Feature\Mqtt5\Mqtt5WebSocketTest` |
| `wss` (MQTT over secure WebSocket) | yes | yes (end-to-end broker TLS inside the tunnel) | `Feature\V4TransportMatrixTest`, `Feature\Mqtt3WebSocketTest`, `Feature\ProxyTransportTest` | `Feature\Mqtt5\Mqtt5TransportMatrixTest`, `Feature\Mqtt5\Mqtt5WebSocketTest`, `Feature\Mqtt5\Mqtt5ProxyTransportTest` |

Each matrix case connects, publishes a QoS 1 message, disconnects, then reconnects with the same
client and transport instance before disconnecting again.

### Cross-cutting feature coverage

- **IPv4 and IPv6 literal hosts:** `V4TransportMatrixTest` and `Mqtt5TransportMatrixTest` cover
  `127.0.0.1`, bare `::1` and bracketed `[::1]` broker hosts directly and through the proxy.
- **IPv6 zone identifiers:** covered at unit level for endpoint validation
  (`Unit\EndpointTest`), stream URI formatting and TLS `peer_name` normalization
  (`Unit\Transport\StreamTransportConnectionStringTest`), proxy `CONNECT` authority encoding
  (`Unit\Transport\ProxyConnectionTest`) and WebSocket `Host` header encoding
  (`Unit\Transport\WebSocketHandshakeTest`). Link-local zone identifiers cannot be provided by the
  loopback broker used in CI, so there is no broker-backed zone test.
- **SNI and peer-name verification:** unit fixtures cover direct and proxied hostname mismatches and
  the `peerName` override (`Unit\Transport\DirectTlsPeerNameTest`, `Unit\Transport\ProxyConnectionTest`,
  `Unit\Transport\StreamTransportConnectionStringTest`). The matrix tests verify against the real
  broker that an IPv6 literal not present in the certificate SAN fails verification without an
  override and succeeds with `peerName: 'localhost'`, both directly and through the proxy.
- **Default and non-default ports:** `Unit\EndpointTest` covers scheme defaults (1883/8883/80/443)
  and explicit overrides; the matrix tests connect to a broker listening on the default `1883` and
  `8883` ports without configuring a port, and use non-default ports (`1884`, `8884`, `9001`,
  `9002`) everywhere else.
- **WebSocket path and headers:** the matrix tests connect to `/mqtt` and also connect with
  custom `X-Matrix-Test`/`Authorization` Upgrade headers directly and through the proxy;
  `Unit\EndpointTest` covers path/header validation and `Unit\Transport\WebSocketHandshakeTest`
  asserts the path, custom headers and scoped-IPv6 `Host` header on the wire.
- **Custom `TransportFactory`, injected `Transport`, Clock and Logger:** covered by
  `Unit\ClientEndpointConstructionTest` and `Unit\Transport\DefaultTransportFactoryTest`, plus the
  named/positional constructor scenarios in `Unit\V4MigrationCompatibilityTest`.
- **Migration compatibility:** `Unit\V4MigrationCompatibilityTest` verifies positional and named
  constructor argument order for both clients, the documented defaults, rejection of the removed
  `host:`/`port:` named arguments, and the absence of the removed 3.x TLS setters and
  `createWithWebSockets()` factories.

## Intentionally unsupported combinations

- **TLS to the proxy (HTTPS proxy) is not supported.** The proxy hop is always plaintext TCP and the
  `CONNECT` request carries optional Basic authentication. Broker TLS (`tls`) and secure WebSocket
  (`wss`) already run end-to-end through the tunnel; additionally securing the client-to-proxy hop
  would require TLS inside TLS, which PHP's stream layer cannot provide (one TLS layer per stream).
  There is no test for TLS-to-proxy because there is no supported code path for it.

## Environment-dependent skips

These skips are expected and do not indicate missing coverage:

- **Proxy tests** are skipped when `MQTT_BROKER_PROXY_HOST` is empty or `MQTT_BROKER_PROXY_PORT`
  is `0`, so external-broker runs can disable them explicitly.
- **TLS tests** are skipped when `SKIP_TLS_TESTS=true` or the generated certificates in
  `TLS_CERT_DIR` are missing.
- **IPv6 literal feature tests** are skipped when the broker is not reachable at `[::1]`. The
  Mosquitto compose stack listens on IPv6 as well, while `.ci/emqx.conf` binds IPv4 only, so the
  EMQX job skips these cases. The same applies to the IPv6-through-proxy case when the broker port
  is not in the Tinyproxy `ConnectPort` allowlist (`1883`, `8883`, `9001`, `9002`).
- **Default-port feature tests** are skipped when the broker is not listening on the standard
  `1883`/`8883` ports (for example when an external broker overrides `MQTT_BROKER_PORT`).

## Local matrix

The CI matrix runs PHP 8.3, 8.4, 8.5 and 8.6 against Mosquitto 1.6 and 2.1, plus a PHP 8.4 job
against EMQX 6.3.4. For local runs without the Docker Compose plugin, start the broker and the
Tinyproxy image manually with host networking and run the same suites:

```sh
sh create-certificates.sh
chmod a+r .ci/tls/*
docker build -t mqtt-tinyproxy -f .ci/tinyproxy.Dockerfile .ci
docker run -d --name mqtt-broker --network host \
  -v "$PWD/.ci/mosquitto.conf:/mosquitto/config/mosquitto.conf:ro" \
  -v "$PWD/.ci/mosquitto.passwd:/mosquitto/config/mosquitto.passwd:ro" \
  -v "$PWD/.ci/tls:/mosquitto-certs:ro" \
  eclipse-mosquitto:2.1.2-alpine
docker run -d --name mqtt-tinyproxy --network host mqtt-tinyproxy
composer test:ci:mqtt5
```

Set `MQTT_BROKER_IMAGE=eclipse-mosquitto:1.6-openssl` for the MQTT 3-only broker and run
`composer test:ci:mqtt3`.
