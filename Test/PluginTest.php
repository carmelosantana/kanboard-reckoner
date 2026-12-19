<?php

namespace Kanboard\Plugin\Reckoner\Test;

use JsonRPC\ProcedureHandler;
use JsonRPC\Server;
use Kanboard\Plugin\Reckoner\Plugin;
use PHPUnit\Framework\TestCase;
use Pimple\Container;

class PluginTest extends TestCase
{
    private function manifest(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/../plugin.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testVersionMatchesPluginJson(): void
    {
        $this->assertSame($this->manifest()['version'], (new Plugin(new Container()))->getPluginVersion());
    }

    public function testRegistersExactlyTheDocumentedRpcMethods(): void
    {
        $handler = new class extends ProcedureHandler {
            public function registeredNames(): array
            {
                return array_keys($this->callbacks);
            }
        };
        $container = new Container();
        $container['api'] = new Server(procedureHandler: $handler);

        (new Plugin($container))->initialize();

        $this->assertEqualsCanonicalizing(Plugin::RPC_METHODS, $handler->registeredNames());
    }

    public function testRecommendationsUseBareVersions(): void
    {
        $manifest = $this->manifest();
        $this->assertSame([], $manifest['requires']);
        $this->assertSame([[
            'plugin' => 'Harbor',
            'min_version' => '2.5.0',
            'reason' => 'floating stage, panes, action registry and phone Apps entry',
        ], [
            'plugin' => 'McpServer',
            'min_version' => '0.7.0',
            'reason' => 'lets agents read and write calculation sheets',
        ]], $manifest['recommends']);
    }
}
