<?php

namespace Kanboard\Plugin\Reckoner\Test;

use Kanboard\Plugin\Reckoner\Model\EvalError;
use Kanboard\Plugin\Reckoner\Model\Units;
use PHPUnit\Framework\TestCase;

final class UnitsTest extends TestCase
{
    /** @dataProvider units */
    public function testConversionThroughBase(string $unit, string $base, string $dimension, float $baseAmount): void
    {
        $this->assertSame($dimension, Units::dimension($unit));
        $converted = Units::convert(1.0, $unit, $base);
        $this->assertEqualsWithDelta($baseAmount, $converted, abs($baseAmount) * 1e-12);
        $this->assertEqualsWithDelta(1.0, Units::convert($converted, $base, $unit), 1e-12);
    }

    public static function units(): iterable
    {
        foreach ([
            'length' => ['m', ['mm' => 0.001, 'cm' => 0.01, 'm' => 1, 'km' => 1000, 'in' => 0.0254, 'ft' => 0.3048, 'yd' => 0.9144, 'mi' => 1609.344]],
            'mass' => ['kg', ['g' => 0.001, 'kg' => 1, 'oz' => 0.028349523125, 'lb' => 0.45359237]],
            'volume' => ['l', ['ml' => 0.001, 'l' => 1, 'gal-US' => 3.785411784]],
            'data' => ['B', ['B' => 1, 'KB' => 1e3, 'MB' => 1e6, 'GB' => 1e9, 'TB' => 1e12, 'KiB' => 1024, 'MiB' => 1024 ** 2, 'GiB' => 1024 ** 3, 'TiB' => 1024 ** 4]],
            'temperature' => ['C', ['C' => 1, 'F' => -31 * 5 / 9]],
            'time' => ['s', ['s' => 1, 'min' => 60, 'h' => 3600, 'd' => 86400, 'w' => 604800]],
        ] as $dimension => [$base, $units]) {
            foreach ($units as $unit => $amount) {
                yield $unit => [$unit, $base, $dimension, $amount];
            }
        }
    }

    public function testUnknownUnit(): void
    {
        $this->assertNull(Units::dimension('xyz'));
        $this->expectException(EvalError::class);
        $this->expectExceptionMessage("Can't convert xyz to m");
        Units::convert(1, 'xyz', 'm');
    }
}
