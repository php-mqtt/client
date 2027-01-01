<?php

declare(strict_types=1);

namespace PhpMqtt\Client\Persistence;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use PhpMqtt\Client\Contracts\Clock;

/**
 * Immutable UTC timestamp with microsecond precision.
 *
 * Durable records normalize all timestamps through this helper so storage layers can
 * persist an exact microsecond value independent of local timezone or DST changes.
 *
 * @package PhpMqtt\Client\Persistence
 */
final readonly class UtcTime
{
    /**
     * Creates a new UTC time from the given microseconds since the Unix epoch.
     */
    private function __construct(
        public int $microseconds,
    )
    {
    }

    /**
     * Creates a UTC time from an integer microsecond timestamp since the Unix epoch.
     */
    public static function fromMicroseconds(int $microseconds): self
    {
        return new self($microseconds);
    }

    /**
     * Creates a UTC time from an arbitrary DateTimeImmutable, normalizing non-UTC values.
     */
    public static function fromDateTimeImmutable(DateTimeImmutable $dateTime): self
    {
        $utc = $dateTime->setTimezone(new DateTimeZone('UTC'));

        return new self(((int) $utc->format('U')) * 1_000_000 + (int) $utc->format('u'));
    }

    /**
     * Creates a UTC time from a Unix timestamp in seconds, supporting fractional microseconds.
     */
    public static function fromUnixTimestamp(float|int $timestamp): self
    {
        return new self((int) round(((float) $timestamp) * 1_000_000));
    }

    /**
     * Creates the current UTC time from the given clock.
     */
    public static function now(Clock $clock): self
    {
        return self::fromUnixTimestamp($clock->now());
    }

    /**
     * Returns the UTC DateTimeImmutable representation with microsecond precision.
     */
    public function toDateTimeImmutable(): DateTimeImmutable
    {
        $seconds = intdiv($this->microseconds, 1_000_000);
        $micros  = $this->microseconds % 1_000_000;

        if ($micros < 0) {
            $micros  += 1_000_000;
            $seconds -= 1;
        }

        $dateTime = DateTimeImmutable::createFromFormat(
            format: 'U.u',
            datetime: sprintf('%d.%06d', $seconds, $micros),
            timezone: new DateTimeZone('UTC')
        );

        if ($dateTime === false) {
            return (new DateTimeImmutable('@' . $seconds))->setTimezone(new DateTimeZone('UTC'));
        }

        return $dateTime->setTimezone(new DateTimeZone('UTC'));
    }

    /**
     * Returns the microseconds since the Unix epoch.
     */
    public function toMicroseconds(): int
    {
        return $this->microseconds;
    }

    /**
     * Returns a copy shifted forward by the given number of seconds.
     */
    public function plusSeconds(int $seconds): self
    {
        return new self($this->microseconds + $seconds * 1_000_000);
    }

    /**
     * Determines whether this point in time is before the given one.
     */
    public function isBefore(self $other): bool
    {
        return $this->microseconds < $other->microseconds;
    }

    /**
     * Determines whether this point in time is after the given one.
     */
    public function isAfter(self $other): bool
    {
        return $this->microseconds > $other->microseconds;
    }

    /**
     * Determines whether this point in time is at or before the given one.
     */
    public function isAtOrBefore(self $other): bool
    {
        return $this->microseconds <= $other->microseconds;
    }

    /**
     * Determines whether this point in time has been reached or passed by the given time.
     */
    public function hasPassed(self $now): bool
    {
        return $this->isAtOrBefore($now);
    }

    /**
     * Normalizes an optional DateTimeImmutable to UTC, preserving null.
     */
    public static function normalize(?DateTimeImmutable $dateTime): ?DateTimeImmutable
    {
        if ($dateTime === null) {
            return null;
        }

        return self::fromDateTimeImmutable($dateTime)->toDateTimeImmutable();
    }

    /**
     * Normalizes an optional DateTimeInterface to UTC, preserving null.
     */
    public static function normalizeInterface(?DateTimeInterface $dateTime): ?DateTimeImmutable
    {
        if ($dateTime === null) {
            return null;
        }

        return self::fromDateTimeImmutable(DateTimeImmutable::createFromInterface($dateTime))->toDateTimeImmutable();
    }
}
