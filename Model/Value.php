<?php

namespace Kanboard\Plugin\Reckoner\Model;

final readonly class Value
{
    private function __construct(
        public string $kind,
        public float $amount = 0.0,
        public ?\DateTimeImmutable $date = null,
        public ?string $unit = null,
        public bool $days = false,
    ) {
    }

    public static function number(float $amount): self
    {
        return new self('number', $amount);
    }

    public static function dayCount(float $amount): self
    {
        return new self('number', $amount, days: true);
    }

    public static function duration(float $hours): self
    {
        return new self('duration', $hours);
    }

    public static function date(\DateTimeImmutable $date): self
    {
        return new self('date', date: $date);
    }

    public static function quantity(float $amount, string $unit): self
    {
        return new self('quantity', $amount, unit: $unit);
    }
}
