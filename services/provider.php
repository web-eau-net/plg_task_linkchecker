<?php

/**
 * @package     WebEau.Plugin
 * @subpackage  Task.LinkChecker
 *
 * @copyright   (C) 2026 web-eau.net
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

\defined('_JEXEC') or die;

use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Event\DispatcherInterface;
use WebEau\Plugin\Task\LinkChecker\Extension\LinkChecker;

return new class () implements ServiceProviderInterface {
    public function register(Container $container)
    {
        $container->set(
            PluginInterface::class,
            function (Container $container) {
                // Signature compatible Joomla 4.4, 5 et 6
                $dispatcher = $container->get(DispatcherInterface::class);
                $plugin     = new LinkChecker($dispatcher, (array) PluginHelper::getPlugin('task', 'linkchecker'));
                $plugin->setApplication(Factory::getApplication());
                $plugin->setDatabase($container->get(DatabaseInterface::class));

                return $plugin;
            }
        );
    }
};
