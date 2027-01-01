<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Validates the combined migration guide, documentation references and migration script.
 *
 * @package Tests\Unit
 */
class V4MigrationGuideTest extends TestCase
{
    private string $repositoryRoot;

    /** @var string[] */
    private array $temporaryDirectories = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->repositoryRoot = dirname(__DIR__, 2);
    }

    public function testMigrationGuidePhpSnippetsAreSyntacticallyValid(): void
    {
        $guide = file_get_contents($this->repositoryRoot . '/MIGRATE_2.x_to_4.x.md');
        $this->assertIsString($guide);

        preg_match_all('/```php\s*\n(.*?)```/s', $guide, $matches);
        $snippets = $matches[1];

        $this->assertNotEmpty($snippets, 'The migration guide should contain PHP snippets.');

        foreach ($snippets as $index => $snippet) {
            $this->assertStringStartsWith('<?php', ltrim($snippet), "PHP snippet #{$index} must start with <?php.");

            $file = $this->makeTemporaryDirectory() . '/snippet_' . $index . '.php';
            file_put_contents($file, $snippet);

            [$exitCode, $stdout, $stderr] = $this->runProcess([PHP_BINARY, '-l', $file]);
            unlink($file);

            $this->assertSame(0, $exitCode, "PHP snippet #{$index} has a syntax error:\n{$stdout}\n{$stderr}");
        }
    }

    public function testDocumentationReferencesCombinedMigrationGuide(): void
    {
        $readme       = file_get_contents($this->repositoryRoot . '/README.md');
        $changelog    = file_get_contents($this->repositoryRoot . '/CHANGELOG.md');
        $examples     = file_get_contents($this->repositoryRoot . '/examples/README.md');
        $oldTwoToThree = file_get_contents($this->repositoryRoot . '/MIGRATE_2.x_to_3.x.md');
        $oldThreeToFour = file_get_contents($this->repositoryRoot . '/MIGRATE_3.x_to_4.x.md');

        $this->assertIsString($readme);
        $this->assertIsString($changelog);
        $this->assertIsString($examples);
        $this->assertIsString($oldTwoToThree);
        $this->assertIsString($oldThreeToFour);

        $this->assertStringContainsString('MIGRATE_2.x_to_4.x.md', $readme);
        $this->assertStringContainsString('MIGRATE_2.x_to_4.x.md', $changelog);
        $this->assertStringContainsString('MIGRATE_2.x_to_4.x.md', $examples);
        $this->assertStringContainsString('MIGRATE_2.x_to_4.x.md', $oldTwoToThree);
        $this->assertStringContainsString('MIGRATE_2.x_to_4.x.md', $oldThreeToFour);
        $this->assertStringNotContainsString('createWithWebSockets() factory on `Mqtt3Client`', $readme);
        $this->assertStringNotContainsString('setUseTls()', $readme);
    }

    public function testMigrationScriptRewritesDeterministicPatternsAndIsIdempotent(): void
    {
        $directory = $this->makeTemporaryDirectory();
        $file      = $directory . '/Legacy.php';

        file_put_contents($file, <<<'PHP'
<?php

use PhpMqtt\Client\MessageType;
use PhpMqtt\Client\MqttClient;
use PhpMqtt\Client\Mqtt5Client;

$mqtt = new MqttClient('broker.example.com', 1883, 'client-id', MqttClient::MQTT_3_1_1);
$mqtt5 = new Mqtt5Client(host: 'broker.example.com', port: 8883, clientId: 'mqtt5');
$qos = MqttClient::QOS_AT_LEAST_ONCE;
$type = MessageType::PUBLISH();
if ($message->getType()->equals(MessageType::PUBLISH())) {
    // handle publish
}
PHP);

        $script = $this->repositoryRoot . '/tools/migrate-to-v4.php';

        [$exitCode, $stdout, $stderr] = $this->runProcess([PHP_BINARY, $script, '--check', '--endpoint', $file]);
        $this->assertSame(1, $exitCode, $stdout . $stderr);
        $this->assertStringContainsString('NEED', $stdout);

        [$exitCode, $stdout, $stderr] = $this->runProcess([PHP_BINARY, $script, '--write', '--endpoint', $file]);
        $this->assertSame(0, $exitCode, $stdout . $stderr);

        $migrated = file_get_contents($file);
        $this->assertIsString($migrated);

        $this->assertStringContainsString('use PhpMqtt\\Client\\Endpoint;', $migrated);
        $this->assertStringContainsString('use PhpMqtt\\Client\\Mqtt3Client;', $migrated);
        $this->assertStringContainsString('use PhpMqtt\\Client\\Mqtt3ProtocolVersion;', $migrated);
        $this->assertStringContainsString('use PhpMqtt\\Client\\QualityOfService;', $migrated);
        $this->assertStringContainsString('Mqtt3ProtocolVersion::MQTT_3_1_1', $migrated);
        $this->assertStringContainsString('QualityOfService::AT_LEAST_ONCE', $migrated);
        $this->assertStringContainsString('MessageType::PUBLISH', $migrated);
        $this->assertStringNotContainsString('MessageType::PUBLISH()', $migrated);
        $this->assertStringContainsString('=== MessageType::PUBLISH', $migrated);
        $this->assertStringContainsString("new Mqtt3Client(Endpoint::createTcp('broker.example.com', 1883)", $migrated);
        $this->assertStringContainsString("new Mqtt5Client(endpoint: Endpoint::createTcp('broker.example.com', 8883)", $migrated);
        $this->assertStringNotContainsString('new MqttClient(', $migrated);
        $this->assertStringNotContainsString('host:', $migrated);

        [$lintExitCode, $lintStdout, $lintStderr] = $this->runProcess([PHP_BINARY, '-l', $file]);
        $this->assertSame(0, $lintExitCode, $lintStdout . $lintStderr);

        [$exitCode, $stdout, $stderr] = $this->runProcess([PHP_BINARY, $script, '--check', '--endpoint', $file]);
        $this->assertSame(0, $exitCode, $stdout . $stderr);
    }

    public function testMigrationScriptWithoutEndpointFlagLeavesConstructorsForManualReview(): void
    {
        $directory = $this->makeTemporaryDirectory();
        $file      = $directory . '/Legacy.php';

        file_put_contents($file, <<<'PHP'
<?php

use PhpMqtt\Client\MqttClient;

$mqtt = new MqttClient('broker.example.com', 1883, 'client-id');
PHP);

        $script = $this->repositoryRoot . '/tools/migrate-to-v4.php';

        [$exitCode, $stdout, $stderr] = $this->runProcess([PHP_BINARY, $script, '--write', $file]);
        $this->assertSame(0, $exitCode, $stdout . $stderr);

        $migrated = file_get_contents($file);
        $this->assertIsString($migrated);
        $this->assertStringContainsString('new Mqtt3Client(\'broker.example.com\', 1883, \'client-id\')', $migrated);
    }

    public function testMigrationScriptWarnsAboutUnsupportedManualChanges(): void
    {
        $directory = $this->makeTemporaryDirectory();
        $file      = $directory . '/Manual.php';

        file_put_contents($file, <<<'PHP'
<?php

$client = Mqtt3Client::createWithWebSockets(host: 'broker.example.com', port: 8083);
$settings = (new ConnectionSettings())->setUseTls(true);
$message = PendingMessage::fromString('value');
$same = $message->getType()->equals($other);
PHP);

        $script = $this->repositoryRoot . '/tools/migrate-to-v4.php';

        [$exitCode, $stdout, $stderr] = $this->runProcess([PHP_BINARY, $script, '--dry-run', '--endpoint', $file]);
        $this->assertSame(0, $exitCode, $stdout . $stderr);
        $this->assertStringContainsString('createWithWebSockets() found', $stdout);
        $this->assertStringContainsString('TLS setter call found', $stdout);
        $this->assertStringContainsString('Removed v3 repository class reference found', $stdout);
        $this->assertStringContainsString('->equals() call found', $stdout);
    }

    private function makeTemporaryDirectory(): string
    {
        $directory              = sys_get_temp_dir() . '/php-mqtt-v4-test-' . bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($directory));
        $this->temporaryDirectories[] = $directory;

        return $directory;
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryDirectories as $directory) {
            foreach (glob($directory . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }

            if (is_dir($directory)) {
                rmdir($directory);
            }
        }

        $this->temporaryDirectories = [];

        parent::tearDown();
    }

    /**
     * @param string[] $command
     * @return array{int, string, string}
     */
    private function runProcess(array $command): array
    {
        $descriptors = [
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($command, $descriptors, $pipes);
        $this->assertIsResource($process);

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        return [$exitCode, (string) $stdout, (string) $stderr];
    }
}
