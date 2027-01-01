<?php

declare(strict_types=1);

/*
 * Subprocess worker for client-level SQLite crash tests (RFC §12.4 X2).
 *
 * Usage: php sqlite_client_crash_worker.php <db> <session-id> <client-id> <host> <port> <scenario> <topic> [output-file]
 *
 * The worker runs a real Mqtt3Client over a loopback socket connected to a fake broker in the test.
 * Depending on the scenario it is killed by the parent after the wire write, by a callback during
 * PUBREL delivery, or by a transport wrapper immediately before PUBCOMP is written.
 */

require __DIR__ . '/../../../../vendor/autoload.php';

use PhpMqtt\Client\Contracts\Clock;
use PhpMqtt\Client\Endpoint;
use PhpMqtt\Client\Mqtt3Client;
use PhpMqtt\Client\Mqtt3ProtocolVersion;
use PhpMqtt\Client\QualityOfService;
use PhpMqtt\Client\Repositories\SqliteRepository;
use PhpMqtt\Client\Runtime\SystemClock;
use PhpMqtt\Client\Transport\StreamTransport;
use Psr\Log\NullLogger;

if ($argc < 8) {
    fwrite(STDERR, "Usage: sqlite_client_crash_worker.php <db> <session-id> <client-id> <host> <port> <scenario> <topic> [output-file]\n");
    exit(2);
}

$databasePath = $argv[1];
$sessionId    = $argv[2];
$clientId     = $argv[3];
$host         = $argv[4];
$port         = (int) $argv[5];
$scenario     = $argv[6];
$topic        = $argv[7];
$outputFile   = $argv[8] ?? null;

$dieAbruptly = static function (): never {
    if (function_exists('posix_kill') && function_exists('posix_getpid')) {
        posix_kill(posix_getpid(), 9); // NOSONAR: intentionally simulate abrupt process death in crash-recovery fixture.
    }

    exit(137);
};

$repository = SqliteRepository::createForFile($databasePath, $sessionId);
$endpoint   = Endpoint::createTcp($host, $port);

switch ($scenario) {
    case 'mqtt3_publish_qos1':
        $client = new Mqtt3Client($endpoint, $clientId, Mqtt3ProtocolVersion::MQTT_3_1_1, repository: $repository);
        $client->connect();
        $client->publish($topic, 'crashed-after-send', QualityOfService::AT_LEAST_ONCE);

        while (true) {
            $client->loopOnce(0.0, true, 100000);
        }

    case 'mqtt3_publish_qos1_replay':
        $client = new Mqtt3Client($endpoint, $clientId, Mqtt3ProtocolVersion::MQTT_3_1_1, repository: $repository);
        $client->connect();

        $deadline = microtime(true) + 10.0;

        while ($repository->countPendingOutgoing() > 0 && microtime(true) < $deadline) {
            $client->loopOnce(0.0, true, 10000);
        }

        $client->disconnect();

        exit($repository->countPendingOutgoing() === 0 ? 0 : 3);

    case 'mqtt3_incoming_qos2_callback_kill':
        $client = new Mqtt3Client($endpoint, $clientId, Mqtt3ProtocolVersion::MQTT_3_1_1, repository: $repository);
        $client->connect();
        $client->subscribe($topic, static function () use ($dieAbruptly): void {
            $dieAbruptly();
        }, QualityOfService::EXACTLY_ONCE);

        while (true) {
            $client->loopOnce(0.0, true, 100000);
        }

    case 'mqtt3_incoming_qos2_callback_record':
        $client = new Mqtt3Client($endpoint, $clientId, Mqtt3ProtocolVersion::MQTT_3_1_1, repository: $repository);
        $client->connect();
        $client->subscribe($topic, static function (string $receivedTopic, string $message) use ($outputFile): void {
            if ($outputFile !== null) {
                file_put_contents($outputFile, $message);
            }
        }, QualityOfService::EXACTLY_ONCE);

        $deadline = microtime(true) + 10.0;

        while ($repository->countPendingIncoming() > 0 && microtime(true) < $deadline) {
            $client->loopOnce(0.0, true, 10000);
        }

        $client->disconnect();

        exit($repository->countPendingIncoming() === 0 ? 0 : 3);

    case 'mqtt3_incoming_qos2_after_delete_before_pubcomp':
        $transport = new class ($endpoint, new NullLogger(), new SystemClock(), $dieAbruptly) extends StreamTransport {
            /** @var \Closure(): never */
            private \Closure $dieAbruptly;

            /**
             * @param \Closure(): never $dieAbruptly
             */
            public function __construct(Endpoint $endpoint, \Psr\Log\LoggerInterface $logger, Clock $clock, \Closure $dieAbruptly)
            {
                parent::__construct($endpoint, $logger, $clock);
                $this->dieAbruptly = $dieAbruptly;
            }

            public function write(string $data, ?int $length = null): int
            {
                if (($data[0] ?? '') === "\x70") {
                    ($this->dieAbruptly)();
                }

                return parent::write($data, $length);
            }
        };

        $client = new Mqtt3Client(
            $endpoint,
            $clientId,
            Mqtt3ProtocolVersion::MQTT_3_1_1,
            repository: $repository,
            transport: $transport,
        );
        $client->connect();
        $client->subscribe($topic, static function (): void {
            // Intentionally empty: this scenario kills the worker before PUBCOMP is written.
        }, QualityOfService::EXACTLY_ONCE);

        while (true) {
            $client->loopOnce(0.0, true, 100000);
        }

    default:
        fwrite(STDERR, sprintf("Unknown scenario [%s].\n", $scenario));
        exit(2);
}
