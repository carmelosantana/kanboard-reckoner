<?php

namespace Kanboard\Plugin\Reckoner\Model;

final class Evaluator
{
    public function __construct(private readonly Clock $clock)
    {
    }

    /** @param array<int, Value> $refs */
    public function evaluate(string $expression, array $refs = []): Value
    {
        $tree = (new Parser((new Lexer())->tokenize($expression)))->parse();
        [$amount] = $this->evaluateNode($tree);
        return Value::number($amount);
    }

    /** @return array{float, bool} Amount and whether it came from postfix percent. */
    private function evaluateNode(array $node): array
    {
        switch ($node[0]) {
            case 'number':
                return [$node[1], false];

            case 'negate':
                [$amount, $percent] = $this->evaluateNode($node[1]);
                return [$this->checked(-$amount), $percent];

            case 'percent':
                [$amount] = $this->evaluateNode($node[1]);
                return [$this->checked($amount / 100), true];

            case 'binary':
                return [$this->checked($this->binary($node[1], $node[2], $node[3])), false];

            case 'function':
                return [$this->checked($this->call($node[1], $node[2])), false];

            default:
                throw new EvalError('Not understood');
        }
    }

    private function binary(string $operator, array $left, array $right): float
    {
        [$a, $leftPercent] = $this->evaluateNode($left);
        [$b, $rightPercent] = $this->evaluateNode($right);

        if ($rightPercent && ($operator === '+' || $operator === '-')) {
            $b = $this->checked($a * $b);
        }

        return match ($operator) {
            '+' => $a + $b,
            '-' => $a - $b,
            '*' => $a * $b,
            '/' => $b === 0.0 ? throw new EvalError('Division by zero') : $a / $b,
            '^' => $this->power($a, $b),
            'of' => $leftPercent ? $a * $b : throw new EvalError('Not understood'),
        };
    }

    private function power(float $base, float $exponent): float
    {
        if (abs($exponent) > Limits::EXPONENT_MAX) {
            throw new EvalError('Exponent too large');
        }
        if ($base === 0.0 && $exponent < 0) {
            throw new EvalError('Division by zero');
        }
        return $base ** $exponent;
    }

    private function call(string $name, array $arguments): float
    {
        if (count($arguments) !== 1 && $name !== 'min' && $name !== 'max') {
            throw new EvalError('Not understood');
        }

        $amounts = [];
        foreach ($arguments as $argument) {
            [$amount] = $this->evaluateNode($argument);
            $amounts[] = $amount;
        }

        return match ($name) {
            'sqrt' => sqrt($amounts[0]),
            'round' => round($amounts[0]),
            'abs' => abs($amounts[0]),
            'min' => min($amounts),
            'max' => max($amounts),
        };
    }

    private function checked(float $amount): float
    {
        if (is_nan($amount)) {
            throw new EvalError('Result is not a real number');
        }
        if (!is_finite($amount) || abs($amount) > Limits::RESULT_ABS_MAX) {
            throw new EvalError('Result too large');
        }
        return $amount;
    }
}
