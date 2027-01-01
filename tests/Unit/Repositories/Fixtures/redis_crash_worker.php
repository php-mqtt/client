<?php

declare(strict_types=1);

/*
 * Subprocess worker for Redis crash-recovery tests (RFC §12.4 X2).
 *
 * Usage: php redis_crash_worker.php <redis-host> <redis-port> <key-prefix> <session-id> <scenario>
 *
 * Each scenario commits one reproducible durable transition and then terminates the process
 * abruptly (exit code 137 / SIGKILL) without a clean shutdown.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

use PhpMqtt\Client\Persistence\PendingIncomingPublish;
use PhpMqtt\Client\Persistence\ProtocolFamily;
use PhpMqtt\Client\Persistence\SessionDescriptor;
use PhpMqtt\Client\Persistence\SubscriptionRecord;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\ReceivedMessage;
use PhpMqtt\Client\Repositories\RedisRepository;

if ($argc < 6) {
    fwrite(STDERR, "Usage: redis_crash_worker.php <host> <port> <key-prefix> <session-id> <scenario>\n");
    exit(2);
}

$host      = $argv[1];
$port      = (int) $argv[2];
$keyPrefix = $argv[3];
$sessionId = $argv[4];
$scenario  = $argv[5];

$connection = new \Redis();
$connection->connect($host, $port, 1.0);

$repository = RedisRepository::create(
    connection: $connection,
    sessionId: $sessionId,
    keyPrefix: $keyPrefix
);
$repository->initializeSession(new SessionDescriptor(ProtocolFamily::MQTT5, '5.0', 'crash-client', 'tcp://localhost:1883'));

$now = new \DateTimeImmutable('2027-01-01T00:00:00.000000+00:00');

const CRASH_TOPIC         = 'events/crash';
const SUBSCRIPTION_FILTER = 'events/#';

$dieAbruptly = static function (): never {
    if (function_exists('posix_kill') && function_exists('getmypid')) {
        posix_kill(getmypid(), 9); // NOSONAR - test fixture intentionally terminates its own throwaway process to simulate an abrupt crash.
    }

    exit(137);
};

switch ($scenario) {
    case 'after_pending_insert':
        $repository->createPendingPublish(CRASH_TOPIC, 'payload', QualityOfService::AT_LEAST_ONCE, false);
        break;

    case 'after_send':
        $pending = $repository->createPendingPublish(CRASH_TOPIC, 'payload', QualityOfService::AT_LEAST_ONCE, false);
        $repository->recordOutgoingTransmission($pending->messageId, $now);
        break;

    case 'after_pubrec':
        $pending = $repository->createPendingPublish(CRASH_TOPIC, 'payload', QualityOfService::EXACTLY_ONCE, false);
        $repository->recordOutgoingTransmission($pending->messageId, $now);
        $repository->markOutgoingPublishReceived($pending->messageId, $now);
        break;

    case 'complete_subscribe':
        $pending = $repository->createPendingSubscribe([new SubscriptionRecord(SUBSCRIPTION_FILTER, 1)]);
        $repository->recordOutgoingTransmission($pending->messageId, $now);
        $repository->completeSubscribe($pending->messageId, [new SubscriptionRecord(SUBSCRIPTION_FILTER, 1)]);
        break;

    case 'after_incoming_insert':
        $repository->insertPendingIncoming(new PendingIncomingPublish(
            messageId: 9,
            message: new ReceivedMessage('events/a', 'hello', QualityOfService::EXACTLY_ONCE, false, false, 9),
            matchingSubscriptions: [new SubscriptionRecord(SUBSCRIPTION_FILTER, 2)]
        ));
        break;

    case 'after_incoming_delete':
        $repository->insertPendingIncoming(new PendingIncomingPublish(
            messageId: 9,
            message: new ReceivedMessage('events/a', 'hello', QualityOfService::EXACTLY_ONCE, false, false, 9)
        ));
        $repository->removePendingIncoming(9);
        break;

    default:
        fwrite(STDERR, sprintf("Unknown scenario [%s].\n", $scenario));
        exit(2);
}

$dieAbruptly();
