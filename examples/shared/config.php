<?php

declare(strict_types=1);

// Broker endpoint settings.
define('MQTT_BROKER_HOST', '127.0.0.1');
define('MQTT_BROKER_PORT', 1883);
define('MQTT_BROKER_TLS_PORT', 8883);
define('MQTT_BROKER_WS_PORT', 9001);
define('MQTT_BROKER_WSS_PORT', 9002);
define('MQTT_BROKER_WS_PATH', '/mqtt');

// TLS settings.
define('TLS_SERVER_CA_FILE', '');
define('TLS_CLIENT_CERTIFICATE_FILE', '');
define('TLS_CLIENT_CERTIFICATE_KEY_FILE', '');
define('TLS_CLIENT_CERTIFICATE_KEY_PASSPHRASE', null);

// Broker credentials.
define('AUTHORIZATION_USERNAME', '');
define('AUTHORIZATION_PASSWORD', '');

// HTTP CONNECT proxy settings.
define('PROXY_HOST', '127.0.0.1');
define('PROXY_PORT', 8888);
define('PROXY_USERNAME', null);
define('PROXY_PASSWORD', null);

// Durable repository settings.
define('SQLITE_DATABASE_PATH', sys_get_temp_dir() . '/php-mqtt-client-examples.sqlite');
define('REDIS_HOST', '127.0.0.1');
define('REDIS_PORT', 6379);
define('REDIS_KEY_PREFIX', 'php-mqtt:examples:');
