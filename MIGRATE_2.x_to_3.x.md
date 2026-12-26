# Migrating from `php-mqtt/client` 2.x to 3.x

The MQTT 3 client class has been renamed from `MqttClient` to `Mqtt3Client`. The shared client
contract remains `PhpMqtt\Client\Contracts\MqttClient` and is implemented by both `Mqtt3Client` and
`Mqtt5Client`. For an existing MQTT 3 application the code migration is limited to the class rename,
the native enum changes and the QoS constant extraction below; MQTT 3 wire behavior is unchanged. The
package now also requires PHP 8.3 or higher.

| 2.x | This release |
| --- | --- |
| `PhpMqtt\Client\MqttClient` | `PhpMqtt\Client\Mqtt3Client` |
| `PhpMqtt\Client\Contracts\MqttClient` | Unchanged name; now shared by both protocol clients |
| `MqttClient::MQTT_3_1` / `MqttClient::MQTT_3_1_1` string constants | `Mqtt3ProtocolVersion::MQTT_3_1` / `Mqtt3ProtocolVersion::MQTT_3_1_1` enum cases |
| `MessageType::PUBLISH()` and `$type->equals(...)` | `MessageType::PUBLISH` and `$type === ...` |
| `myclabs/php-enum` dependency | Removed; enums are native PHP enums (this release requires PHP 8.3+) |
| `MqttClient::QOS_AT_MOST_ONCE` / `QOS_AT_LEAST_ONCE` / `QOS_EXACTLY_ONCE` | `QualityOfService::AT_MOST_ONCE` / `AT_LEAST_ONCE` / `EXACTLY_ONCE` |

Before:

```php
use PhpMqtt\Client\MqttClient;
use PhpMqtt\Client\MessageType;

$mqtt = new MqttClient($server, $port, $clientId, MqttClient::MQTT_3_1_1);

if ($message->getType()->equals(MessageType::PUBLISH())) {
    // handle publish
}
```

After:

```php
use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;

$mqtt = new Mqtt3Client($server, $port, $clientId, Mqtt3ProtocolVersion::MQTT_3_1_1);

if ($message->getType() === MessageType::PUBLISH) {
    // handle publish
}
```

- The `Mqtt3Client` constructor keeps the same parameter order as the old `MqttClient`: host, port,
  client id, protocol version enum, repository, logger, and then the optional `Transport` and `Clock`
  test seams. Only the protocol version type changed (string constants became the enum).
- Type-hint `PhpMqtt\Client\Contracts\MqttClient` where only common client operations and hooks are
  needed, or `Mqtt3Client` when MQTT 3 specific APIs are required.
- No compatibility alias for the old `MqttClient` class is provided. `Contracts\MqttClient` keeps its
  name as the shared contract. Update imports and type hints before upgrading.
- Custom `Repository` implementations must add `getSubscriptions(): array` (used to restore local
  subscriptions after a session loss); custom `Contracts\MqttClient` implementations must match the current
  interface, including the server-disconnect hook methods. See `CHANGELOG.md` for the full list.
- The QoS level constants moved from `MqttClient`, `Mqtt3Client`, `Mqtt5Client` and `BaseMessageProcessor` to the shared
  `PhpMqtt\Client\QualityOfService` class (`AT_MOST_ONCE`, `AT_LEAST_ONCE`, `EXACTLY_ONCE`).
- TLS connections negotiate TLS 1.2 or TLS 1.3 by default. Use
  `ConnectionSettings::setTlsCryptoMethod(STREAM_CRYPTO_METHOD_ANY_CLIENT)` if older TLS versions are
  still required.
- There is no MQTT 5 packet behavior in `Mqtt3Client`. MQTT 5 is provided exclusively by the separate
  `Mqtt5Client` described in [MQTT 5 support](README.md#mqtt-5-support).
