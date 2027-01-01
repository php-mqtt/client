<?php

declare(strict_types=1);

namespace Tests\Fakes;

/**
 * Ordered event log shared between recording repositories and transports.
 *
 * @package Tests\Fakes
 */
final class RepositoryEventLog
{
    /** @var string[] */
    public array $events = [];

    /**
     * Appends an event to the log.
     */
    public function record(string $event): void
    {
        $this->events[] = $event;
    }

    /**
     * Returns the position of the first occurrence of the given event, or null when absent.
     */
    public function indexOf(string $event): ?int
    {
        $index = array_search($event, $this->events, true);

        return $index === false ? null : $index;
    }

    /**
     * Asserts that the given event exists and returns its index.
     */
    public function requireIndex(string $event): int
    {
        $index = $this->indexOf($event);

        if ($index === null) {
            throw new \PHPUnit\Framework\AssertionFailedError(sprintf('Event [%s] was not recorded. Recorded events: %s', $event, implode(', ', $this->events)));
        }

        return $index;
    }
}
