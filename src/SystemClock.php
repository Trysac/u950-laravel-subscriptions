<?php

declare(strict_types=1);

namespace Trysac\LaravelSubscriptions;

/**
 * Clock of the machine, in UTC.
 */
final class SystemClock implements ClockInterface
{
    /**
     * Returns the current time.
     */
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }
}
