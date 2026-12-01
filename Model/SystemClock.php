<?php

namespace Kanboard\Plugin\Reckoner\Model;

final class SystemClock implements Clock
{
    public function __construct(
        private readonly \DateTimeZone $timezone,
        private readonly string $now = 'now',
    ) {
    }

    public function today(): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($this->now, $this->timezone))
            ->setTimezone($this->timezone)
            ->setTime(0, 0);
    }
}
