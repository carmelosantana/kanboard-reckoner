<?php

namespace Kanboard\Plugin\Reckoner\Helper;

use Kanboard\Core\Base;

class ReckonerHelper extends Base
{
    public function harbor(): bool
    {
        $harbor = $this->pluginLoader->getPlugins()['Harbor'] ?? null;
        return $harbor !== null && version_compare($harbor->getPluginVersion(), '2.5.0', '>=');
    }
}
