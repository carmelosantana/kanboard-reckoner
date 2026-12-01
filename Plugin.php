<?php

namespace Kanboard\Plugin\Reckoner;

use Kanboard\Core\Plugin\Base;

class Plugin extends Base
{
    public function initialize()
    {
    }

    public function getPluginName()
    {
        return 'Reckoner';
    }

    public function getPluginVersion()
    {
        return '1.0.0';
    }

    public function getPluginAuthor()
    {
        return 'Carmelo Santana';
    }

    public function getPluginDescription()
    {
        return t('A calculator and calculation sheets for tasks and projects.');
    }

    public function getPluginHomepage()
    {
        return 'https://github.com/carmelosantana/kanboard-reckoner';
    }

    public function getPluginLicense()
    {
        return 'MIT';
    }

    public function getCompatibleVersion()
    {
        return '>=1.2.47';
    }
}
