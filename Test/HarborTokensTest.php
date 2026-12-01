<?php

namespace Kanboard\Plugin\Reckoner\Test;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class HarborTokensTest extends TestCase
{
    private const KIT_TOKENS = ['muted-foreground'];

    public function testOwnCssColoursOnlyAsTokenFallbacks(): void
    {
        $css = file_get_contents(__DIR__.'/../Assets/css/reckoner.css');
        $css = preg_replace('~/\*.*?\*/~s', '', $css);
        $tokens = implode('|', self::KIT_TOKENS);
        $outsideFallbacks = preg_replace("~var\\(--(?:$tokens),[^()]*(?:\\([^()]*\\)[^()]*)*\\)~", 'var()', $css);
        $this->assertDoesNotMatchRegularExpression(
            '~#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?|hwb|(?:ok)?lab|(?:ok)?lch|color)\(~i',
            $outsideFallbacks
        );

        $harbor = PLUGINS_DIR.'/Harbor/Assets/css/tokens.css';
        if (is_readable($harbor)) {
            $palette = file_get_contents($harbor);
            foreach (self::KIT_TOKENS as $token) {
                $this->assertMatchesRegularExpression('/--'.preg_quote($token, '/').'\s*:/', $palette);
            }
        }
    }

    public function testTemplatesHaveNoStaticStyle(): void
    {
        $templates = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(__DIR__.'/../Template', FilesystemIterator::SKIP_DOTS)
        );
        foreach ($templates as $file) {
            if ($file->getExtension() === 'php') {
                $this->assertDoesNotMatchRegularExpression(
                    '/\sstyle\s*=\s*(?!["\']--[\w-]+:\s*<\?=)/i',
                    file_get_contents($file->getPathname()),
                    $file->getPathname()
                );
            }
        }
    }
}
