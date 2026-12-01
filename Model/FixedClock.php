<?php

namespace Kanboard\Plugin\Reckoner\Model;

final class FixedClock implements Clock
{
    private readonly \DateTimeImmutable $date;

    public function __construct(string $ymd)
    {
        if (str_contains($ymd, "\0")) {
            throw new \InvalidArgumentException('Invalid fixed clock date');
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $ymd);
        if ($date === false || $date->format('Y-m-d') !== $ymd) {
            throw new \InvalidArgumentException('Invalid fixed clock date');
        }

        $this->date = $date;
    }

    public function today(): \DateTimeImmutable
    {
        return $this->date;
    }
}
