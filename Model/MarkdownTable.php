<?php

namespace Kanboard\Plugin\Reckoner\Model;

final class MarkdownTable
{
    public static function render(array $evaluatedLines): string
    {
        $rows = ['| Expression | Result |', '| --- | --- |'];
        foreach ($evaluatedLines as $line) {
            $expression = self::cell($line['expression']);
            $result = self::cell($line['kind'] === 'error' ? $line['error'] : $line['text']);
            if (str_contains($expression, '`') && str_contains($result, '`')) {
                // Parsedown can pair escaped backticks across the column separator.
                $result = str_replace('\\`', '&#x60;', $result);
            }
            $rows[] = '| '.$expression.' | '.$result.' |';
        }
        return implode("\n", $rows)."\n";
    }

    private static function cell(string $value): string
    {
        $value = str_replace(["\r\n", "\r", "\n"], ' ', $value);
        $value = htmlspecialchars($value, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $value = addcslashes($value, '\\|*_[]()#+-!`');
        // Hexadecimal entities keep these characters out of Kanboard's task-link matcher.
        $value = preg_replace_callback('/#([0-9])/', static fn (array $match): string => '#&#x3'.$match[1].';', $value);
        // Parsedown auto-links bare URLs, and its escape list omits tilde.
        $value = preg_replace('~\b(https?):(?=//)~i', '$1&#x3a;', $value);
        return strtr($value, ['@' => '&#x40;', '~' => '&#x7e;']);
    }
}
