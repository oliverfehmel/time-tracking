<?php

namespace App\Clock;

use DateTimeImmutable;
use DateTimeZone;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;

/**
 * The app clock always answers in the current PHP default zone — the zone of the user the request works for.
 *
 * Symfony's clock falls back to a static NativeClock that keeps the zone it was created in. On API and MCP requests
 * the token handlers ask for the time inside the firewall, before {@see \App\EventListener\UserTimeZoneListener}
 * switches to the user's zone, so without this every later `now()` would be in the organisation zone ("tomorrow" and
 * the current month of the wrong place). Mocked clocks in tests are converted the same way.
 */
#[AsDecorator('clock')]
final readonly class CurrentZoneClock implements ClockInterface
{
    public function __construct(private ClockInterface $inner) {}

    public function now(): DateTimeImmutable
    {
        return $this->inner->now()->setTimezone(new DateTimeZone(date_default_timezone_get()));
    }

    public function sleep(float|int $seconds): void
    {
        $this->inner->sleep($seconds);
    }

    /**
     * A clock fixed to $timezone (not following the current zone any more).
     */
    public function withTimeZone(DateTimeZone|string $timezone): static
    {
        return new static($this->inner->withTimeZone($timezone));
    }
}
