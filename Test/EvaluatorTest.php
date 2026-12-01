<?php

namespace Kanboard\Plugin\Reckoner\Test;

use Kanboard\Plugin\Reckoner\Model\EvalError;
use Kanboard\Plugin\Reckoner\Model\Evaluator;
use Kanboard\Plugin\Reckoner\Model\FixedClock;
use Kanboard\Plugin\Reckoner\Model\Value;
use PHPUnit\Framework\TestCase;

final class EvaluatorTest extends TestCase
{
    protected function setUp(): void
    {
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        }, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE | E_DEPRECATED | E_USER_DEPRECATED);
    }

    protected function tearDown(): void
    {
        restore_error_handler();
    }

    /** @dataProvider expressions */
    public function testEvaluation(string $expression, string $kind, string $expected, string $sub = ''): void
    {
        $evaluator = new Evaluator(new FixedClock('2026-11-27'));
        if ($kind === 'error') {
            $this->expectException(EvalError::class);
            $this->expectExceptionMessage($expected);
            try {
                $evaluator->evaluate($expression);
            } catch (EvalError $error) {
                $this->assertLessThanOrEqual(60, strlen($error->getMessage()));
                throw $error;
            }
            return;
        }

        $value = $evaluator->evaluate($expression);
        $amount = (float) str_replace(',', '', $expected);
        $this->assertSame($kind, $value->kind);
        $this->assertEqualsWithDelta($amount, $value->amount, max(1e-11, abs($amount) * 5e-12));
    }

    public function testResolvesTypedLineReferencesInsideExpressions(): void
    {
        $evaluator = new Evaluator(new FixedClock('2026-11-27'));
        $value = $evaluator->evaluate('(#2 + 1h) * max(#1, 2)', [
            1 => Value::number(3),
            2 => Value::duration(4.25),
        ]);

        $this->assertSame('duration', $value->kind);
        $this->assertSame(15.75, $value->amount);
    }

    public function testMissingLineReference(): void
    {
        $evaluator = new Evaluator(new FixedClock('2026-11-27'));

        $this->expectException(EvalError::class);
        $this->expectExceptionMessageMatches('/^#2 has no value$/');
        $evaluator->evaluate('1 + #2', [1 => Value::number(4)]);
    }

    public function testZeroIsNotALineReference(): void
    {
        $evaluator = new Evaluator(new FixedClock('2026-11-27'));

        $this->expectException(EvalError::class);
        $this->expectExceptionMessageMatches('/^#0 has no value$/');
        $evaluator->evaluate('#0', [0 => Value::number(4)]);
    }

    public function testOversizedLineReferenceDoesNotResolveToTheLargestIntegerKey(): void
    {
        $evaluator = new Evaluator(new FixedClock('2026-11-27'));
        $reference = '#' . PHP_INT_MAX . '0';

        $this->expectException(EvalError::class);
        $this->expectExceptionMessageMatches('/^' . $reference . ' has no value$/');
        $evaluator->evaluate($reference, [PHP_INT_MAX => Value::number(4)]);
    }

    public static function expressions(): iterable
    {
        $fixtures = require __DIR__ . '/Fixtures/expressions.php';
        foreach (['arithmetic', 'commas', 'percent', 'functions', 'errors', 'limits', 'boundaries'] as $group) {
            $rows = array_filter($fixtures, static fn (string $name): bool => str_starts_with($name, $group . '/'), ARRAY_FILTER_USE_KEY);
            if ($rows === []) {
                throw new \LogicException("Missing expression fixture group: $group");
            }
            yield from $rows;
        }
    }
}
