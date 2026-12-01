<?php

namespace Kanboard\Plugin\Reckoner\Model;

final class Units
{
    // Linear factors use metres, kilograms, litres, bytes and seconds as bases.
    private const TABLE = [
        'mm' => ['length', 0.001],
        'cm' => ['length', 0.01],
        'm' => ['length', 1],
        'km' => ['length', 1000],
        'in' => ['length', 0.0254],
        'ft' => ['length', 0.3048],
        'yd' => ['length', 0.9144],
        'mi' => ['length', 1609.344],
        'g' => ['mass', 0.001],
        'kg' => ['mass', 1],
        'oz' => ['mass', 0.028349523125],
        'lb' => ['mass', 0.45359237],
        'ml' => ['volume', 0.001],
        'l' => ['volume', 1],
        'gal-us' => ['volume', 3.785411784],
        'b' => ['data', 1],
        'kb' => ['data', 1e3],
        'mb' => ['data', 1e6],
        'gb' => ['data', 1e9],
        'tb' => ['data', 1e12],
        'kib' => ['data', 1024],
        'mib' => ['data', 1024 ** 2],
        'gib' => ['data', 1024 ** 3],
        'tib' => ['data', 1024 ** 4],
        'c' => ['temperature'],
        'f' => ['temperature'],
        's' => ['time', 1],
        'min' => ['time', 60],
        'h' => ['time', 3600],
        'd' => ['time', 86400],
        'w' => ['time', 604800],
    ];

    public static function dimension(string $unit): ?string
    {
        return self::TABLE[strtolower($unit)][0] ?? null;
    }

    public static function convert(float $value, string $from, string $to): float
    {
        $source = strtolower($from);
        $target = strtolower($to);
        $dimension = self::dimension($source);
        if ($dimension === null || $dimension !== self::dimension($target)) {
            throw new EvalError("Can't convert $from to $to");
        }
        if ($source === $target) {
            return $value;
        }
        if ($dimension === 'temperature') {
            return $source === 'f' ? ($value - 32) * (5 / 9) : $value * (9 / 5) + 32;
        }
        return $value * (self::TABLE[$source][1] / self::TABLE[$target][1]);
    }
}
