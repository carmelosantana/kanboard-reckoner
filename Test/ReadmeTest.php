<?php

namespace Kanboard\Plugin\Reckoner\Test;

use Kanboard\Plugin\Reckoner\Plugin;
use PHPUnit\Framework\TestCase;

final class ReadmeTest extends TestCase
{
    public function testDataForAgentsListsEachRegisteredRpcMethodOnce(): void
    {
        $section = $this->section('Data for agents');
        preg_match_all('/^\|\s*`([A-Za-z][A-Za-z0-9_]*)`\s*\|/m', $section, $rows);

        $this->assertEqualsCanonicalizing(Plugin::RPC_METHODS, $rows[1]);
    }

    public function testRequirementsRecommendHarbor250(): void
    {
        $section = $this->section('Requirements');

        $this->assertMatchesRegularExpression('/^.*\bHarbor\s+2\.5\.0\b.*\brecommended\b.*$/mi', $section);
    }

    private function section(string $heading): string
    {
        $readme = (string) file_get_contents(__DIR__ . '/../README.md');
        $pattern = '/^## ' . preg_quote($heading, '/') . '\h*\R(.*?)(?=^## |\z)/ms';

        $this->assertSame(1, preg_match($pattern, $readme, $matches), "Missing README section: {$heading}");

        return $matches[1];
    }
}
