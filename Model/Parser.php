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
        $left = $this->unary($depth);
        while (in_array($this->type(), ['*', '/', 'of'], true)) {
            $operator = strtolower($this->take());
            $left = ['binary', $operator, $left, $this->unary($depth)];
        }
        return $left;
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

        $left = $this->primary($depth);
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
                $amount = (float) str_replace(',', '', $this->take());
                if (!is_finite($amount) || $amount > Limits::LITERAL_ABS_MAX) {
                    throw new EvalError('Number too large');
                }
                return ['number', $amount];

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
                return $this->functionCall($name, $depth);

            case 'end':
                throw new EvalError('Incomplete expression');

            default:
                throw new EvalError('Not understood');
        }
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
