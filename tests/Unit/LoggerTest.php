<?php

declare(strict_types=1);

namespace Tests\Unit;

use PhpMqtt\Client\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use Tests\Fakes\RecordingLogger;

/**
 * Tests the internal PSR-3 logger wrapper.
 *
 * @package Tests\Unit
 */
class LoggerTest extends TestCase
{
    public function testConvenienceMethodsDelegateWithCorrectLogLevels(): void
    {
        $inner  = new RecordingLogger();
        $logger = new Logger('broker.example.com', 1883, 'client-id', $inner);

        $methods = [
            'emergency' => LogLevel::EMERGENCY,
            'alert'     => LogLevel::ALERT,
            'critical'  => LogLevel::CRITICAL,
            'error'     => LogLevel::ERROR,
            'warning'   => LogLevel::WARNING,
            'notice'    => LogLevel::NOTICE,
            'info'      => LogLevel::INFO,
            'debug'     => LogLevel::DEBUG,
        ];

        foreach (array_keys($methods) as $method) {
            $logger->{$method}("message-{$method}", ['method' => $method]);
        }

        $this->assertCount(count($methods), $inner->records);

        $index = 0;
        foreach ($methods as $method => $level) {
            $record = $inner->records[$index++];

            $this->assertSame($level, $record['level']);
            $this->assertSame(
                "MQTT [{host}:{port}] [{clientId}] message-{$method}",
                $record['message']
            );
            $this->assertSame([
                'host'     => 'broker.example.com',
                'port'     => 1883,
                'clientId' => 'client-id',
                'method'   => $method,
            ], $record['context']);
        }
    }
}
