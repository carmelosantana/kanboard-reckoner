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
        [$value] = $this->evaluateNode($tree, $refs);

        // A working-day offset uses its own unit internally while evaluating dates.
        return $value->unit === 'wd' ? Value::dayCount($value->amount) : $value;
    }

    /**
     * @param array<int, Value> $refs
     * @return array{Value, bool} Value and whether it came from postfix percent.
     */
    private function evaluateNode(array $node, array $refs): array
    {
        switch ($node[0]) {
            case 'number':
                return [Value::number($node[1]), false];

            case 'reference':
                // PHP converts in-range decimal string keys to integers without clamping oversized keys.
                $line = ltrim(substr($node[1], 1), '0');
                return [$refs[$line] ?? throw new EvalError($node[1] . ' has no value'), false];

            case 'duration':
                return [Value::duration($node[1]), false];

            case 'offset':
                $this->checkOffset($node[1], $node[2]);
                return [$node[2] ? Value::quantity($node[1], 'wd') : Value::dayCount($node[1]), false];

            case 'date':
                return [Value::date($this->date($node[1])), false];

            case 'relative-date':
                $days = match ($node[1]) {
                    'tomorrow' => 1,
                    'yesterday' => -1,
                    default => 0,
                };
                $today = $this->date($this->clock->today()->format('Y-m-d'));
                return [Value::date($this->shiftDate($today, $days, false)), false];

            case 'quantity':
                [$value] = $this->evaluateNode($node[1], $refs);
                return [Value::quantity($this->plainNumber($value), $node[2]), false];

            case 'convert':
                [$value] = $this->evaluateNode($node[1], $refs);
                if ($value->kind !== 'quantity' || $value->unit === 'wd') {
                    throw new EvalError('Expected a quantity');
                }
                if (strlen($value->unit) > 20 || strlen($node[2]) > 20) {
                    throw new EvalError('Unknown unit');
                }
                $amount = Units::convert($value->amount, $value->unit, $node[2]);
                return [Value::quantity($this->checked($amount), $node[2]), false];

            case 'negate':
                [$value, $percent] = $this->evaluateNode($node[1], $refs);
                return [$this->withAmount($value, -$value->amount), $percent];

            case 'percent':
                [$value] = $this->evaluateNode($node[1], $refs);
                return [Value::number($this->plainNumber($value) / 100), true];

            case 'binary':
                return [$this->binary($node[1], $node[2], $node[3], $refs), false];

            case 'function':
                return [Value::number($this->checked($this->call($node[1], $node[2], $refs))), false];

            default:
                throw new EvalError('Not understood');
        }
    }

    /** @param array<int, Value> $refs */
    private function binary(string $operator, array $left, array $right, array $refs): Value
    {
        [$a, $leftPercent] = $this->evaluateNode($left, $refs);
        [$b, $rightPercent] = $this->evaluateNode($right, $refs);

        return match ($operator) {
            '+', '-' => $this->add($a, $b, $operator === '+' ? 1 : -1, $rightPercent),
            '*' => $this->multiply($a, $b),
            '/' => $this->divide($a, $b),
            '^' => Value::number($this->power($this->plainNumber($a), $this->plainNumber($b))),
            'of' => $leftPercent ? $this->multiply($a, $b) : throw new EvalError('Not understood'),
        };
    }

    private function add(Value $a, Value $b, int $sign, bool $percent): Value
    {
        if ($a->kind === 'date') {
            if ($b->kind === 'date' && $sign === -1) {
                return Value::dayCount((float) $b->date->diff($a->date)->format('%r%a'));
            }
            if ($b->days || $b->unit === 'wd') {
                return Value::date($this->shiftDate($a->date, $sign * $b->amount, $b->unit === 'wd'));
            }
        }

        if ($a->kind === 'number' && $b->kind === 'number'
            || $a->kind === 'duration' && in_array($b->kind, ['duration', 'number'], true) && !$b->days
        ) {
            $change = $percent ? $this->checked($a->amount * $b->amount) : $b->amount;
            return $this->withAmount($a, $a->amount + $sign * $change);
        }

        $verb = $sign === 1 ? 'add' : 'subtract';
        throw new EvalError("Can't $verb " . $this->kindName($a) . ' and ' . $this->kindName($b));
    }

    private function multiply(Value $a, Value $b): Value
    {
        if ($this->isScalar($a) && $this->isScalable($b)) {
            return $this->withAmount($b, $a->amount * $b->amount);
        }
        if ($this->isScalar($b) && $this->isScalable($a)) {
            return $this->withAmount($a, $a->amount * $b->amount);
        }
        throw new EvalError('Can\'t multiply ' . $this->kindName($a) . ' and ' . $this->kindName($b));
    }

    private function divide(Value $a, Value $b): Value
    {
        if ($a->kind === 'duration' && $b->kind === 'duration') {
            $a = Value::number($a->amount);
            $b = Value::number($b->amount);
        }
        if (!$this->isScalable($a) || !$this->isScalar($b)) {
            throw new EvalError('Can\'t divide ' . $this->kindName($a) . ' by ' . $this->kindName($b));
        }
        if ($b->amount === 0.0) {
            throw new EvalError('Division by zero');
        }
        return $this->withAmount($a, $a->amount / $b->amount);
    }

    private function isScalar(Value $value): bool
    {
        return $value->kind === 'number' && !$value->days;
    }

    private function isScalable(Value $value): bool
    {
        return $value->kind === 'number' || $value->kind === 'duration' || $value->unit === 'wd';
    }

    private function plainNumber(Value $value): float
    {
        if (!$this->isScalar($value)) {
            throw new EvalError('Expected a plain number');
        }
        return $value->amount;
    }

    private function kindName(Value $value): string
    {
        return match (true) {
            $value->kind === 'duration' => 'hours',
            $value->days || $value->unit === 'wd' => 'a day count',
            default => 'a ' . $value->kind,
        };
    }

    private function withAmount(Value $value, float $amount): Value
    {
        $amount = $this->checked($amount);
        return match (true) {
            $value->kind === 'duration' => Value::duration($amount),
            $value->kind === 'quantity' => Value::quantity($amount, $value->unit),
            $value->days => Value::dayCount($amount),
            $value->kind === 'number' => Value::number($amount),
            default => throw new EvalError("Can't negate a date"),
        };
    }

    private function date(string $ymd): \DateTimeImmutable
    {
        [$year, $month, $day] = array_map('intval', explode('-', $ymd));
        if (!checkdate($month, $day, $year)) {
            throw new EvalError('Invalid date');
        }
        return new \DateTimeImmutable($ymd, new \DateTimeZone('UTC'));
    }

    private function checkOffset(float $days, bool $workingDays): void
    {
        if ($workingDays && abs($days) > Limits::WORKDAYS_MAX) {
            throw new EvalError('Too many working days');
        }
        if (abs($days) > Limits::DAY_OFFSET_MAX) {
            throw new EvalError('Too many days');
        }
        if (floor($days) !== $days) {
            throw new EvalError('Expected whole days');
        }
    }

    private function shiftDate(\DateTimeImmutable $date, float $days, bool $workingDays): \DateTimeImmutable
    {
        $this->checkOffset($days, $workingDays);
        if (!$workingDays) {
            $date = $date->modify(sprintf('%+d days', (int) $days));
        } elseif ($days !== 0.0) {
            $direction = $days < 0 ? -1 : 1;
            $remaining = abs((int) $days);

            // From a weekend, leave at least one working day to land on a weekday.
            $weeks = intdiv((int) $date->format('N') > 5 ? $remaining - 1 : $remaining, 5);
            if ($weeks > 0) {
                $date = $date->modify(sprintf('%+d days', $direction * $weeks * 7));
                $remaining -= $weeks * 5;
            }

            $step = $direction < 0 ? '-1 day' : '+1 day';
            while ($remaining > 0) {
                $date = $date->modify($step);
                if ((int) $date->format('N') <= 5) {
                    $remaining--;
                }
            }
        }
        if ((int) $date->format('Y') < 1 || (int) $date->format('Y') > 9999) {
            throw new EvalError('Invalid date');
        }
        return $date;
    }

    private function power(float $base, float $exponent): float
    {
        if (abs($exponent) > Limits::EXPONENT_MAX) {
            throw new EvalError('Exponent too large');
        }
        if ($base === 0.0 && $exponent < 0) {
            throw new EvalError('Division by zero');
        }

        return $this->checked($base ** $exponent);
    }

    /** @param array<int, Value> $refs */
    private function call(string $name, array $arguments, array $refs): float
    {
        if (count($arguments) !== 1 && $name !== 'min' && $name !== 'max') {
            throw new EvalError('Not understood');
        }

        $amounts = [];
        foreach ($arguments as $argument) {
            [$value] = $this->evaluateNode($argument, $refs);
            $amounts[] = $this->plainNumber($value);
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
