<?php

namespace Kanboard\Plugin\Reckoner\Model;

final class SheetEvaluator
{
    private int $summarizedLines = 0;
    private int $rpcEvaluatedLines = 0;

    public function __construct(
        private readonly Evaluator $evaluator,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @param array<string> $expressions
     * @return list<array{n: int, expression: string, kind: string, text: string, sub: string, error: string}>
     */
    public function evaluate(array $expressions): array
    {
        $rows = [];
        $refs = [];
        foreach ($expressions as $expression) {
            $n = count($rows) + 1;
            $row = ['n' => $n, 'expression' => $expression, 'kind' => 'empty', 'text' => '', 'sub' => '', 'error' => ''];

            try {
                $trimmed = ltrim($expression, " \t\r\n\v\f");
                if ($trimmed === '' || str_starts_with($trimmed, '//')) {
                    $row['kind'] = $this->nonExpressionKind($expression, $trimmed);
                } else {
                    $value = $this->evaluator->evaluate($expression, $refs);
                    $row = array_replace($row, Formatter::format($value, $this->clock));
                    $refs[$n] = $value;
                }
            } catch (EvalError $error) {
                $row['kind'] = 'error';
                $row['error'] = $error->getMessage();
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @param array<string> $expressions
     * @return list<array{n: int, expression: string, kind: string, text: string, sub: string, error: string}>|null
     */
    public function evaluateBudgeted(array $expressions): ?array
    {
        $lineCount = count($expressions);
        if ($this->rpcEvaluatedLines + $lineCount > Limits::RPC_EVAL_LINES_PER_REQUEST) {
            return null;
        }

        $this->rpcEvaluatedLines += $lineCount;
        return $this->evaluate($expressions);
    }

    /** @param array<string> $expressions */
    public function summary(array $expressions): ?string
    {
        $lineCount = count($expressions);
        if ($this->summarizedLines + $lineCount > Limits::SUMMARY_LINES_PER_REQUEST) {
            return null;
        }

        $this->summarizedLines += $lineCount;
        return self::lastResult($this->evaluate($expressions));
    }

    /** @param array<array{text: string}> $evaluatedLines */
    public static function lastResult(array $evaluatedLines): string
    {
        $result = '';
        foreach ($evaluatedLines as $line) {
            if ($line['text'] !== '') {
                $result = $line['text'];
            }
        }

        return $result;
    }

    private function nonExpressionKind(string $expression, string $trimmed): string
    {
        if (strlen($expression) > 4 * Limits::EXPRESSION_MAX_CHARS) {
            throw new EvalError('Expression too long');
        }
        if (str_contains($expression, "\0") || !mb_check_encoding($expression, 'UTF-8')) {
            throw new EvalError('Invalid text');
        }
        if (mb_strlen($expression, 'UTF-8') > Limits::EXPRESSION_MAX_CHARS) {
            throw new EvalError('Expression too long');
        }

        return $trimmed === '' ? 'empty' : 'note';
    }
}
