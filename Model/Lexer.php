<?php

namespace Kanboard\Plugin\Reckoner\Model;

final class Lexer
{
    private const GROUPED_NUMBER = '/\G(?:[0-9]+(?:,[0-9]{3}(?![0-9]))*(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?/';
    private const NUMBER = '/\G(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?/';

    /** @return list<array{string, string}> Tokens as [type, text]. */
    public function tokenize(string $expression): array
    {
        $length = strlen($expression);
        if ($length > 4 * Limits::EXPRESSION_MAX_CHARS) {
            throw new EvalError('Expression too long');
        }
        if (str_contains($expression, "\0") || !mb_check_encoding($expression, 'UTF-8')) {
            throw new EvalError('Invalid text');
        }
        if (mb_strlen($expression, 'UTF-8') > Limits::EXPRESSION_MAX_CHARS) {
            throw new EvalError('Expression too long');
        }

        $tokens = [];
        $scopes = [];
        $previous = '';
        for ($position = 0; $position < $length; $position += strlen($text)) {
            $char = $expression[$position];
            if (str_contains(" \t\r\n\v\f", $char)) {
                $text = $char;
                continue;
            }

            $inFunction = end($scopes) === true;
            $numberPattern = $inFunction ? self::NUMBER : self::GROUPED_NUMBER;
            if (preg_match($numberPattern, $expression, $match, 0, $position)) {
                $type = 'number';
                $text = $match[0];
            } elseif (preg_match('/\G[a-zA-Z]+/', $expression, $match, 0, $position)) {
                $text = $match[0];
                $type = strtolower($text) === 'of' ? 'of' : 'word';
            } elseif (str_contains('+-*/^%(),', $char)) {
                $type = $text = $char;
            } else {
                throw new EvalError('Not understood');
            }

            if ($type === '(') {
                $scopes[] = $inFunction || $previous === 'word';
            } elseif ($type === ')') {
                array_pop($scopes);
            }

            $tokens[] = [$type, $text];
            if (count($tokens) > Limits::TOKENS_MAX) {
                throw new EvalError('Expression too long');
            }
            $previous = $type;
        }

        $tokens[] = ['end', ''];
        return $tokens;
    }
}
