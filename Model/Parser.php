<?php

namespace Kanboard\Plugin\Reckoner\Model;

final class Parser
{
    private int $position = 0;

    /** @param list<array{string, string}> $tokens */
    public function __construct(private readonly array $tokens)
    {
    }

    public function parse(): array
    {
        if ($this->type() === 'end') {
            throw new EvalError('Empty expression');
        }

        $tree = $this->sum(0);
        if ($this->type() !== 'end') {
            throw new EvalError('Not understood');
        }
        return $tree;
    }

    private function sum(int $depth): array
    {
        $left = $this->product($depth);
        while (in_array($this->type(), ['+', '-'], true)) {
            $operator = $this->take();
            $left = ['binary', $operator, $left, $this->product($depth)];
        }
        return $left;
    }

    private function product(int $depth): array
    {
        $left = $this->conversion($depth);
        while (in_array($this->type(), ['*', '/', 'of'], true)) {
            $operator = strtolower($this->take());
            $left = ['binary', $operator, $left, $this->conversion($depth)];
        }
        return $left;
    }

    private function conversion(int $depth): array
    {
        $value = $this->unary($depth);
        if (!$this->atConversion()) {
            return $value;
        }

        $this->take();
        if ($this->type() !== 'word') {
            throw new EvalError('Expected a unit');
        }
        return ['convert', $value, $this->take()];
    }

    private function atConversion(): bool
    {
        return $this->type() === 'word'
            && in_array(strtolower($this->tokens[$this->position][1]), ['to', 'in'], true);
    }

    private function unary(int $depth): array
    {
        if ($depth > Limits::DEPTH_MAX) {
            throw new EvalError('Expression too deep');
        }
        if ($this->type() === '-') {
            $this->take();
            return ['negate', $this->unary($depth + 1)];
        }

        $left = $this->withUnit($this->primary($depth));
        if ($this->type() === '%') {
            $this->take();
            $left = ['percent', $left];
        }

        if ($this->type() === '^') {
            $this->take();
            return ['binary', '^', $left, $this->unary($depth + 1)];
        }
        return $left;
    }

    private function primary(int $depth): array
    {
        switch ($this->type()) {
            case 'number':
                return ['number', $this->literal($this->take())];

            case 'reference':
                return ['reference', $this->take()];

            case 'duration':
                $text = strtolower($this->take());
                [$hours, $minutes] = preg_split('/[:h]/', $text);
                $minutes = $this->literal(rtrim(trim($minutes), 'm'));
                if (str_contains($text, ':') && $minutes >= 60) {
                    throw new EvalError('Invalid duration');
                }
                return ['duration', $this->literal($hours) + $minutes / 60];

            case 'date':
                return ['date', $this->take()];

            case '(':
                $this->take();
                $tree = $this->sum($depth + 1);
                $this->closeParenthesis();
                return $tree;

            case 'word':
                $name = strtolower($this->take());
                if ($name === 'pi') {
                    return ['number', M_PI];
                }
                if (in_array($name, ['today', 'tomorrow', 'yesterday'], true)) {
                    return ['relative-date', $name];
                }
                return $this->functionCall($name, $depth);

            case 'end':
                throw new EvalError('Incomplete expression');

            default:
                throw new EvalError('Not understood');
        }
    }

    private function withUnit(array $value): array
    {
        if ($value[0] === 'reference' && $this->atConversion()) {
            return $value;
        }

        $type = $this->type();
        if (!in_array($type, ['word', 'attached'], true)) {
            return $value;
        }

        $unit = $this->take();
        if ($this->atConversion()) {
            return ['quantity', $value, $unit];
        }

        $suffix = strtolower($unit);
        if ($value[0] === 'number' && $type === 'attached') {
            switch ($suffix) {
                case 'h':
                    return ['duration', $value[1]];
                case 'm':
                case 'min':
                    return ['duration', $value[1] / 60];
                case 'd':
                case 'w':
                case 'wd':
                    return ['offset', $suffix === 'w' ? $value[1] * 7 : $value[1], $suffix === 'wd'];
            }
        }

        if (Units::dimension($unit) === null) {
            throw new EvalError('Not understood');
        }
        return ['quantity', $value, $unit];
    }

    private function literal(string $text): float
    {
        $amount = (float) str_replace(',', '', $text);
        if (!is_finite($amount) || $amount > Limits::LITERAL_ABS_MAX) {
            throw new EvalError('Number too large');
        }
        return $amount;
    }

    private function functionCall(string $name, int $depth): array
    {
        if ($this->type() !== '(' || !in_array($name, ['sqrt', 'round', 'abs', 'min', 'max'], true)) {
            throw new EvalError('Not understood');
        }
        $this->take();
        $arguments = [$this->sum($depth + 1)];
        while ($this->type() === ',') {
            $this->take();
            $arguments[] = $this->sum($depth + 1);
        }
        $this->closeParenthesis();

        return ['function', $name, $arguments];
    }

    private function closeParenthesis(): void
    {
        if ($this->type() !== ')') {
            throw new EvalError('Missing )');
        }
        $this->take();
    }

    private function type(): string
    {
        return $this->tokens[$this->position][0];
    }

    private function take(): string
    {
        return $this->tokens[$this->position++][1];
    }
}
