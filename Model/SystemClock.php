<?php

namespace Kanboard\Plugin\Reckoner\Model;

final class SystemClock implements Clock
{
    public function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('today', new \DateTimeZone(date_default_timezone_get()));
    }
}
