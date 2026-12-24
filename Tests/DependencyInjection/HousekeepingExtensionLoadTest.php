<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\DependencyInjection;

use MauticPlugin\HousekeepingBundle\Command\EventLogCleanupCommand;
use MauticPlugin\HousekeepingBundle\DependencyInjection\HousekeepingExtension;
use MauticPlugin\HousekeepingBundle\Integration\Config;
use MauticPlugin\HousekeepingBundle\Integration\HousekeepingIntegration;
use MauticPlugin\HousekeepingBundle\Integration\Support\ConfigSupport;
use MauticPlugin\HousekeepingBundle\Service\EmailReopenGuard;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Alias;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ExpressionConfigurator;
use Symfony\Component\DependencyInjection\Reference;

final class HousekeepingExtensionLoadTest extends TestCase
{
    private const TABLE_PREFIX_EXPRESSION = "constant('MAUTIC_TABLE_PREFIX')";

    /**
     * Registers the cleanup as a public service with its connection, table prefix, plugin config and logger, and without autowiring.
     *
     * @return void
     */
    public function testRegistersTheCleanupWithItsArguments(): void
    {
        $cleanupDefinition = $this->loadedContainer()->getDefinition(EventLogCleanup::class);

        $this->assertFalse($cleanupDefinition->isAutowired());
        $this->assertTrue($cleanupDefinition->isPublic());
        $this->assertEquals(
            [new Reference('doctrine.dbal.default_connection'), new ExpressionConfigurator(self::TABLE_PREFIX_EXPRESSION), new Reference(Config::class), new Reference('monolog.logger.mautic')],
            $cleanupDefinition->getArguments()
        );
    }

    /**
     * Registers the integration under its Mautic tags and its public alias, and the integration's config support under its tag.
     *
     * @return void
     */
    public function testRegistersTheIntegrationForMautic(): void
    {
        $container = $this->loadedContainer();

        $this->assertSame(['mautic.integration', 'mautic.basic_integration'], array_keys($container->getDefinition(HousekeepingIntegration::class)->getTags()));
        $this->assertSame(['mautic.config_integration'], array_keys($container->getDefinition(ConfigSupport::class)->getTags()));
        $this->assertEquals(new Alias(HousekeepingIntegration::class, true), $container->getAlias('mautic.integration.housekeeping'));
    }

    /**
     * Registers the plugin's classes, such as the cleanup command, as autowired, autoconfigured and public services.
     *
     * @return void
     */
    public function testRegistersThePluginClassesAsServices(): void
    {
        $commandDefinition = $this->loadedContainer()->getDefinition(EventLogCleanupCommand::class);

        $this->assertTrue($commandDefinition->isAutowired());
        $this->assertTrue($commandDefinition->isAutoconfigured());
        $this->assertTrue($commandDefinition->isPublic());
    }

    /**
     * Gives the prefix of Mautic's own queries, set in config/local.php or in the environment, only to constructors that accept null, the value Mautic's installer writes when the tables have no prefix.
     *
     * @return void
     */
    public function testGivesTheTablePrefixOnlyToServicesThatAcceptNone(): void
    {
        $isNullAccepted = [];

        foreach ($this->loadedContainer()->getDefinitions() as $id => $definition) {
            foreach ($definition->getArguments() as $key => $argument) {
                if ($argument instanceof ExpressionConfigurator && self::TABLE_PREFIX_EXPRESSION === (string) $argument) {
                    $parameter           = new \ReflectionParameter([$id, '__construct'], is_int($key) ? $key : ltrim($key, '$'));
                    $isNullAccepted[$id] = $parameter->allowsNull();
                }
            }
        }

        ksort($isNullAccepted);

        $this->assertSame([EmailReopenGuard::class => true, EventLogCleanup::class => true], $isNullAccepted);
    }

    /**
     * Returns a container after the extension loaded the plugin's services into it.
     *
     * @return ContainerBuilder the container
     */
    private function loadedContainer(): ContainerBuilder
    {
        $container = new ContainerBuilder();

        (new HousekeepingExtension())->load([], $container);

        return $container;
    }
}
