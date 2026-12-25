<?php

declare(strict_types=1);

namespace Tests\Fakes;

use Psr\Log\AbstractLogger;

/**
 * In-memory logger recording every log record for assertions.
 *
 * @package Tests\Fakes
 */
final class RecordingLogger extends AbstractLogger
{
    /** @var array<int, array{level: mixed, message: string, context: array<string, mixed>}> */
    public array $records = [];

    /**
     * {@inheritDoc}
     */
    public function log($level, $message, array $context = []): void
    {
        $this->records[] = [
            'level'   => $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }

    /**
     * Returns all log messages and stringified context values concatenated for leak assertions.
     */
    public function allText(): string
    {
        $parts = [];

        foreach ($this->records as $record) {
            $parts[] = $record['message'] . ' ' . $this->stringify($record['context']);
        }

        return implode("\n", $parts);
    }

    /**
     * Returns all log messages at a given level.
     *
     * @return string[]
     */
    public function messagesAtLevel(string $level): array
    {
        $messages = [];

        foreach ($this->records as $record) {
            if ($record['level'] === $level) {
                $messages[] = $record['message'];
            }
        }

        return $messages;
    }

    /**
     * Converts arbitrary context values into a searchable string.
     */
    private function stringify(mixed $value): string
    {
        if (is_array($value)) {
            $parts = [];

            foreach ($value as $key => $item) {
                $parts[] = $key . ':' . $this->stringify($item);
            }

            return implode(',', $parts);
        }

        if ($value instanceof \Throwable) {
            return $value->getMessage();
        }

        if (is_object($value)) {
            return method_exists($value, '__toString') ? (string) $value : get_class($value);
        }

        return (string) $value;
    }
}
