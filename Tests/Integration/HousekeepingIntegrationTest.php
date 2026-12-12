<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Integration;

use MauticPlugin\HousekeepingBundle\HousekeepingBundle;
use MauticPlugin\HousekeepingBundle\Integration\HousekeepingIntegration;
use PHPUnit\Framework\TestCase;

final class HousekeepingIntegrationTest extends TestCase
{
    /**
     * The integration has the name Mautic stores and the name it shows.
     *
     * @return void
     */
    public function testNamesTheIntegration(): void
    {
        $integration = new HousekeepingIntegration();

        $this->assertSame('Housekeeping', $integration->getName());
        $this->assertSame('Mautic Housekeeping', $integration->getDisplayName());
    }

    /**
     * The integration's name is the one Mautic's plugin scanner gives its row, the class name without "Integration".
     *
     * @return void
     */
    public function testNameMatchesTheNameThePluginScannerGivesTheRow(): void
    {
        $className = (new \ReflectionClass(HousekeepingIntegration::class))->getShortName();

        $this->assertSame(substr($className, 0, -strlen('Integration')), (new HousekeepingIntegration())->getName());
    }

    /**
     * The icon path points to a file inside this plugin's folder.
     *
     * @return void
     */
    public function testIconIsAFileOfThisPlugin(): void
    {
        $prefix = 'plugins/HousekeepingBundle/';
        $icon   = (new HousekeepingIntegration())->getIcon();

        $this->assertStringStartsWith($prefix, $icon);
        $this->assertFileExists(dirname(__DIR__, 2).'/'.substr($icon, strlen($prefix)));
    }

    /**
     * Composer installs the plugin into the folder Mautic expects for the bundle class.
     *
     * @return void
     */
    public function testComposerInstallsIntoTheBundleFolder(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($composer);
        $this->assertIsArray($composer['extra']);
        $this->assertSame('metricool/mautic-housekeeping-bundle', $composer['name']);
        $this->assertSame((new \ReflectionClass(HousekeepingBundle::class))->getShortName(), $composer['extra']['install-directory-name']);
    }

    /**
     * Mautic lists the plugin as Mautic Housekeeping.
     *
     * @return void
     */
    public function testPluginConfigNamesThePluginMauticHousekeeping(): void
    {
        $config = require dirname(__DIR__, 2).'/Config/config.php';

        $this->assertIsArray($config);
        $this->assertSame('Mautic Housekeeping', $config['name']);
        $this->assertSame('Metricool', $config['author']);
    }
}
