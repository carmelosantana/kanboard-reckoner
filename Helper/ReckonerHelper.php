<?php

namespace Kanboard\Plugin\Reckoner\Helper;

use Kanboard\Core\Base;

class ReckonerHelper extends Base
{
    public function harbor(): bool
    {
        return $this->harborAtLeast('2.5.0');
    }

    public function harborPanes(): bool
    {
        return $this->harborAtLeast('2.6.0');
    }

    private function harborAtLeast(string $version): bool
    {
        $harbor = $this->pluginLoader->getPlugins()['Harbor'] ?? null;
        return $harbor !== null && version_compare($harbor->getPluginVersion(), $version, '>=');
    }
}
