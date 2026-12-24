<?php

declare(strict_types=1);

use Mautic\CoreBundle\DependencyInjection\MauticCoreExtension;
use MauticPlugin\HousekeepingBundle\EventListener\EmailReopenFlushListener;
use MauticPlugin\HousekeepingBundle\Integration\Config;
use MauticPlugin\HousekeepingBundle\Integration\HousekeepingIntegration;
use MauticPlugin\HousekeepingBundle\Integration\Support\ConfigSupport;
use MauticPlugin\HousekeepingBundle\Service\EmailReopenGuard;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\expr;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $configurator): void {
    $services = $configurator->services()
        ->defaults()
        ->autowire()
        ->autoconfigure()
        ->public();

    $excludes = [
        'Service/EventLogCleanup.php',
        'Service/DatabaseValue.php',
    ];
    $tablePrefix = expr("constant('MAUTIC_TABLE_PREFIX')");

    $services->load('MauticPlugin\\HousekeepingBundle\\', '../')
        ->exclude('../{'.implode(',', array_merge(MauticCoreExtension::DEFAULT_EXCLUDES, $excludes)).'}');

    $services->get(HousekeepingIntegration::class)
        ->tag('mautic.integration')
        ->tag('mautic.basic_integration');
    $services->get(ConfigSupport::class)
        ->tag('mautic.config_integration');

    $services->alias('mautic.integration.housekeeping', HousekeepingIntegration::class);

    $services->get(EmailReopenGuard::class)
        ->arg('$tablePrefix', $tablePrefix);
    $services->get(EmailReopenFlushListener::class)
        ->tag('doctrine.event_listener', ['event' => 'onFlush', 'lazy' => true])
        ->tag('doctrine.event_listener', ['event' => 'preUpdate', 'lazy' => true])
        ->tag('doctrine.event_listener', ['event' => 'postPersist', 'lazy' => true]);

    $services->set(EventLogCleanup::class)
        ->autowire(false)
        ->args([
            service('doctrine.dbal.default_connection'),
            $tablePrefix,
            service(Config::class),
            service('monolog.logger.mautic'),
        ]);
};
