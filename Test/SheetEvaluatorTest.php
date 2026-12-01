<?php

namespace Kanboard\Plugin\Reckoner\Test;

use DateTimeZone;
use Kanboard\Model\TimezoneModel;
use Kanboard\Plugin\Reckoner\Model\Clock;
use Kanboard\Plugin\Reckoner\Model\Evaluator;
use Kanboard\Plugin\Reckoner\Model\FixedClock;
use Kanboard\Plugin\Reckoner\Model\Formatter;
use Kanboard\Plugin\Reckoner\Model\SheetEvaluator;
use Kanboard\Plugin\Reckoner\Model\SystemClock;
use Kanboard\Plugin\Reckoner\Plugin;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

class SheetEvaluatorTest extends TestCase
{
    public function testPrototypeSheetPreservesTypedValues(): void
    {
        $expressions = ['// Sprint 49 estimate', '3h + 4h30m + 1:15', '#2 * 1.2', '#3 * 95'];
        $rows = $this->evaluate($expressions);

        $this->assertSame([1, 2, 3, 4], array_column($rows, 'n'));
        $this->assertSame($expressions, array_column($rows, 'expression'));
        $this->assertSame(['note', 'duration', 'duration', 'duration'], array_column($rows, 'kind'));
        $this->assertSame(['', '8.75 h', '10.5 h', '997.5 h'], array_column($rows, 'text'));
        $this->assertSame('8h 45m · decimal hours', $rows[1]['sub']);
        $this->assertSame(['', '', '', ''], array_column($rows, 'error'));
    }

    public function testInvalidReferencesOnlyAffectTheirOwnLines(): void
    {
        $rows = $this->evaluate([
            '#2', '10', '#3', ' // note', '#4', '1 / 0', '#6', '#0', '#999',
            " \t", '#10', '#2 + 1',
        ]);

        $expected = [
            1 => '#2 has no value', 3 => '#3 has no value', 5 => '#4 has no value',
            6 => 'Division by zero', 7 => '#6 has no value', 8 => '#0 has no value',
            9 => '#999 has no value', 11 => '#10 has no value',
        ];
        foreach ($expected as $n => $error) {
            $this->assertSame([
                'n' => $n, 'expression' => $rows[$n - 1]['expression'], 'kind' => 'error',
                'text' => '', 'sub' => '', 'error' => $error,
            ], $rows[$n - 1]);
        }
        $this->assertSame('10', $rows[1]['text']);
        $this->assertSame('note', $rows[3]['kind']);
        $this->assertSame('empty', $rows[9]['kind']);
        $this->assertSame('11', $rows[11]['text']);
    }

    public function testReferencesKeepPrecisionDatesAndUnits(): void
    {
        $rows = $this->evaluate([
            8 => '1 / 3', 4 => '#1 * 3 - 1', 12 => 'today', 6 => '#3 + 10wd',
            15 => '2 km', 10 => '#5 to m', 21 => '10^20', 20 => '#7 / 10^20',
        ]);

        $this->assertSame(range(1, 8), array_column($rows, 'n'));
        $this->assertSame('0', $rows[1]['text']);
        $this->assertSame('2026-12-11', $rows[3]['text']);
        $this->assertSame('Fri · in 14 days', $rows[3]['sub']);
        $this->assertSame('2,000 m', $rows[5]['text']);
        $this->assertSame('1', $rows[7]['text']);
    }

    public function testLastResultSkipsNotesErrorsAndBlanksAndKeepsZero(): void
    {
        $this->assertSame('0', SheetEvaluator::lastResult($this->evaluate(['5', '0', '// note', '1 / 0', ''])));
        $this->assertSame('', SheetEvaluator::lastResult($this->evaluate(['// note', '1 / 0', ''])));
        $this->assertSame('', SheetEvaluator::lastResult([]));
    }

    public function testSummaryBudgetCountsAllLinesAndSkipsEvaluationPastTheLimit(): void
    {
        $clock = $this->createMock(Clock::class);
        $clock->expects($this->never())->method('today');
        $sheet = new SheetEvaluator(new Evaluator($clock), $clock);

        for ($i = 0; $i < 10; $i++) {
            $this->assertSame('0', $sheet->summary(['0', ...array_fill(0, 199, '// note')]));
        }

        $this->assertNull($sheet->summary(['today']));
        $this->assertSame('', $sheet->summary([]));
        $this->assertSame('5', $sheet->evaluate(['2 + 3'])[0]['text']);
    }

    public function testNotesAndBlankLinesStillRequireValidBoundedText(): void
    {
        $rows = $this->evaluate(["// bad\0", "// bad\xff", str_repeat(' ', 501), '2']);
        $this->assertSame(['Invalid text', 'Invalid text', 'Expression too long', ''], array_column($rows, 'error'));
        $this->assertSame('2', $rows[3]['text']);
    }

    public function testRpcBudgetIsIndependentOfSummaryAndSkipsEvaluationPastTheLimit(): void
    {
        $clock = $this->createMock(Clock::class);
        $clock->expects($this->never())->method('today');
        $sheet = new SheetEvaluator(new Evaluator($clock), $clock);
        $expressions = ['2 + 3', ...array_fill(0, 199, '// note')];

        for ($i = 0; $i < 10; $i++) {
            $rows = $sheet->evaluateBudgeted($expressions);
            $this->assertCount(200, $rows);
            $this->assertSame('5', $rows[0]['text']);
            $this->assertSame('5', $sheet->summary($expressions));
        }

        $this->assertNull($sheet->evaluateBudgeted(['today', ...array_fill(0, 199, '// note')]));
    }

    public function testSystemClockUsesLocalDayAtUtcMidnight(): void
    {
        $clock = new SystemClock(new DateTimeZone('America/New_York'), now: '2026-12-01 03:58 UTC');

        $this->assertSame('2026-11-30 00:00 America/New_York', $clock->today()->format('Y-m-d H:i e'));
    }

    public function testPluginClockUsesKanboardCurrentTimezone(): void
    {
        $timezoneModel = $this->createMock(TimezoneModel::class);
        $timezoneModel->expects($this->once())->method('getCurrentTimezone')->willReturn('America/New_York');
        $container = new Container();
        $container['timezoneModel'] = $timezoneModel;
        (new Plugin($container))->initialize();

        $clock = $container['reckonerClock'];
        $this->assertInstanceOf(SystemClock::class, $clock);
        $this->assertSame('America/New_York', $clock->today()->getTimezone()->getName());
        $this->assertInstanceOf(Formatter::class, $container['reckonerFormatter']);
    }

    private function evaluate(array $expressions): array
    {
        $container = new Container();
        (new Plugin($container))->initialize();
        $container['reckonerClock'] = new FixedClock('2026-11-27');
        return $container['reckonerSheetEvaluator']->evaluate($expressions);
    }
}
