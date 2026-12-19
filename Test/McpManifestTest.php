<?php

namespace Kanboard\Plugin\Reckoner\Test;

use Kanboard\Plugin\Reckoner\Model\Limits;
use Kanboard\Plugin\Reckoner\Plugin;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

// The wave contract's rules for mcp-tools.json. McpServer drops the whole manifest on a structural mistake.
class McpManifestTest extends TestCase
{
    private function manifest(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/../mcp-tools.json'), true, 32, JSON_THROW_ON_ERROR);
    }

    public function testVersionAndHandlersMatchThePlugin(): void
    {
        $manifest = $this->manifest();
        $plugin = new Plugin(new Container());
        $this->assertSame(['Reckoner', $plugin->getPluginVersion()], [$manifest['plugin'], $manifest['version']]);

        $declared = [];
        foreach ($manifest['tools'] as $tool) {
            array_push($declared, ...array_column($tool['actions'], 'handler'));
        }
        $handlers = $plugin->getMcpHandlers();
        $this->assertSame($declared, array_keys($handlers));
        $this->assertContainsOnlyInstancesOf(\Closure::class, $handlers);
    }

    public function testDescriptionsFitTheContract(): void
    {
        foreach ($this->manifest()['tools'] as $tool) {
            $this->assertMatchesRegularExpression('/^reckoner_[a-z_]{1,23}$/D', $tool['name']);
            $this->assertMatchesRegularExpression('/^[A-Z][A-Za-z -]{1,63}$/D', $tool['title']);

            $text = $tool['description'];
            $this->assertStringNotContainsString('—', $text);
            $this->assertGreaterThanOrEqual(200, strlen($text));
            $this->assertLessThanOrEqual(600, strlen($text));
            $sentences = preg_split('/(?<=\.)\s+/', $text);
            $this->assertGreaterThanOrEqual(2, count($sentences));
            $this->assertLessThanOrEqual(5, count($sentences));
            $this->assertLessThan(250, strlen($sentences[0]));
            $this->assertStringContainsString('Reckoner', $sentences[0]);

            $used = [];
            foreach ($tool['actions'] as $action) {
                $this->assertStringContainsStringIgnoringCase($action['name'], $text);
                array_push($used, ...$action['params']['required'], ...$action['params']['optional']);
            }
            $this->assertEqualsCanonicalizing(array_values(array_unique($used)), array_keys($tool['argumentSchemas']));
            foreach ($tool['argumentSchemas'] as $schema) {
                $this->assertLessThanOrEqual(160, strlen($schema['description'] ?? ''));
            }
            // McpServer adds "Used by …" to each argument; leave it plenty of room below 5,000 bytes.
            $this->assertLessThan(3500, strlen(json_encode($tool['argumentSchemas'])));
        }
    }

    // Catches opening the write tool to read-only tokens, and a schema limit that differs from the model's.
    public function testEffectsAndLimitsMatchTheModels(): void
    {
        [$read, $edit] = $this->manifest()['tools'];
        $this->assertSame([true, ['readOnlyHint' => true]], [$read['readTokens'], $read['annotations']]);
        $this->assertArrayNotHasKey('readTokens', $edit);
        $this->assertSame(['readOnlyHint' => false], $edit['annotations']);

        foreach ([$read, $edit] as $tool) {
            $lines = $tool['argumentSchemas']['lines'];
            $this->assertSame([Limits::SHEET_LINES_MAX, Limits::EXPRESSION_MAX_CHARS], [$lines['maxItems'], $lines['items']['maxLength']]);
        }
        $this->assertSame(Limits::TITLE_MAX_CHARS, $edit['argumentSchemas']['title']['maxLength']);
        $this->assertSame(Limits::SHEETS_PER_OWNER_MAX, $read['argumentSchemas']['limit']['maximum']);
    }
}
