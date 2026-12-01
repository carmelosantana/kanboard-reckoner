<?php

namespace Kanboard\Plugin\Reckoner\Test;

use Kanboard\Plugin\Reckoner\Model\EvalError;
use Kanboard\Plugin\Reckoner\Model\Evaluator;
use Kanboard\Plugin\Reckoner\Model\FixedClock;
use PHPUnit\Framework\TestCase;

final class EvaluatorTest extends TestCase
{
    protected function setUp(): void
    {
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        }, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE);
    }

    protected function tearDown(): void
    {
        restore_error_handler();
    }

    public function testArithmeticPrecedence(): void
    {
        $this->checkFixtures('arithmetic');
    }

    public function testGroupingVersusArgumentCommas(): void
    {
        $this->checkFixtures('commas');
    }

    public function testPercentForms(): void
    {
        $this->checkFixtures('percent');
    }

    public function testFunctions(): void
    {
        $this->checkFixtures('functions');
    }

    public function testErrors(): void
    {
        $this->checkFixtures('errors');
    }

    public function testLimits(): void
    {
        $this->checkFixtures('limits');
    }

    private function checkFixtures(string $group): void
    {
        $evaluator = new Evaluator(new FixedClock('2026-11-27'));
        foreach (require __DIR__ . '/Fixtures/expressions.php' as $name => [$expression, $kind, $expected]) {
            if (!str_starts_with($name, $group . '/')) {
                continue;
            }

            try {
                $value = $evaluator->evaluate($expression);
            } catch (EvalError $error) {
                $this->assertSame('error', $kind, $name . ': ' . $error->getMessage());
                $this->assertStringContainsString($expected, $error->getMessage(), $name);
                $this->assertLessThanOrEqual(60, strlen($error->getMessage()), $name);
                continue;
            }

            $this->assertSame($kind, $value->kind, $name);
            $this->assertEqualsWithDelta((float) str_replace(',', '', $expected), $value->amount, 1e-11, $name);
        }
    }
}
