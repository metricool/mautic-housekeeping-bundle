<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests;

use Mautic\IntegrationsBundle\Bundle\AbstractPluginBundle;
use MauticPlugin\HousekeepingBundle\HousekeepingBundle;
use PHPUnit\Framework\TestCase;

final class HousekeepingBundleTest extends TestCase
{
    /**
     * The bundle's parent is the integrations base class, through which Mautic 5.2 runs the plugin's migrations on update.
     *
     * @return void
     */
    public function testParentIsTheBaseClassThatRunsMigrationsOnMautic52(): void
    {
        $parentClass = (new \ReflectionClass(HousekeepingBundle::class))->getParentClass();

        $this->assertNotFalse($parentClass);
        $this->assertSame(AbstractPluginBundle::class, $parentClass->getName());
    }
}
