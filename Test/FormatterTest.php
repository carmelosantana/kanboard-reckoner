<?php

namespace Kanboard\Plugin\Reckoner\Test;

use Kanboard\Plugin\Reckoner\Model\EvalError;
use Kanboard\Plugin\Reckoner\Model\Evaluator;
use Kanboard\Plugin\Reckoner\Model\FixedClock;
use Kanboard\Plugin\Reckoner\Model\Formatter;
use PHPUnit\Framework\TestCase;

final class FormatterTest extends TestCase
{
    /** @dataProvider expressions */
    public function testFormattedExpression(string $expression, string $kind, string $text, string $sub = ''): void
    {
        $clock = new FixedClock('2026-11-27');
        if ($kind === 'error') {
            $this->expectException(EvalError::class);
            $this->expectExceptionMessage($text);
        }

        $value = (new Evaluator($clock))->evaluate($expression);
        $this->assertSame(compact('kind', 'text', 'sub'), Formatter::format($value, $clock));
    }

    public static function expressions(): array
    {
        return require __DIR__ . '/Fixtures/expressions.php';
    }
}
