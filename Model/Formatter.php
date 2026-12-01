<?php

namespace Kanboard\Plugin\Reckoner\Model;

final class Formatter
{
    /** @return array{kind: string, text: string, sub: string} */
    public static function format(Value $value, Clock $clock): array
    {
        [$text, $sub] = match ($value->kind) {
            'number' => [self::number($value->amount), $value->days ? 'days' : ''],
            'quantity' => [self::number($value->amount) . ' ' . $value->unit, ''],
            'duration' => self::duration($value->amount),
            'date' => self::date($value->date, $clock),
        };

        return ['kind' => $value->kind, 'text' => $text, 'sub' => $sub];
    }

    private static function number(float $amount): string
    {
        if ($amount === 0.0) {
            return '0';
        }

        // Round once to 12 significant digits, then place the decimal point and group the integer.
        [$mantissa, $exponent] = explode('e', sprintf('%.11e', abs($amount)));
        $digits = str_replace(['.', ','], '', $mantissa);
        $point = 1 + (int) $exponent;
        if ($point <= 0) {
            $whole = '0';
            $fraction = str_repeat('0', -$point) . $digits;
        } else {
            $whole = str_pad(substr($digits, 0, $point), $point, '0');
            $fraction = substr($digits, $point);
        }

        $whole = preg_replace('/\B(?=(?:[0-9]{3})+$)/', ',', $whole);
        $fraction = rtrim($fraction, '0');
        return ($amount < 0 ? '-' : '') . $whole . ($fraction === '' ? '' : '.' . $fraction);
    }

    /** @return array{string, string} */
    private static function duration(float $amount): array
    {
        $magnitude = abs($amount);
        $hours = floor($magnitude);
        $minutes = (int) round(($magnitude - $hours) * 60);
        if ($minutes === 60) {
            $hours++;
            $minutes = 0;
        }
        $sign = $amount < 0 && ($hours > 0 || $minutes > 0) ? '-' : '';

        return [self::number($amount) . ' h', sprintf('%s%sh %02dm · decimal hours', $sign, self::number($hours), $minutes)];
    }

    /** @return array{string, string} */
    private static function date(\DateTimeImmutable $date, Clock $clock): array
    {
        $text = $date->format('Y-m-d');
        $today = new \DateTimeImmutable($clock->today()->format('Y-m-d'), $date->getTimezone());
        $days = (int) $today->diff($date->setTime(0, 0))->format('%r%a');
        $distance = abs($days) . (abs($days) === 1 ? ' day' : ' days');
        $relative = match (true) {
            $days > 0 => "in $distance",
            $days < 0 => "$distance ago",
            default => 'today',
        };

        return [$text, $date->format('D') . ' · ' . $relative];
    }
}
