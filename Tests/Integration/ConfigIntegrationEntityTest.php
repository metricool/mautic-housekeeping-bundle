<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Integration;

use Mautic\IntegrationsBundle\Exception\IntegrationNotFoundException;
use Mautic\IntegrationsBundle\Helper\IntegrationsHelper;
use Mautic\PluginBundle\Entity\Integration;
use MauticPlugin\HousekeepingBundle\Integration\Config;
use MauticPlugin\HousekeepingBundle\Integration\HousekeepingIntegration;
use PHPUnit\Framework\TestCase;

final class ConfigIntegrationEntityTest extends TestCase
{
    /**
     * Returns the settings that Mautic's integrations helper holds for the housekeeping integration.
     *
     * @return void
     */
    public function testReturnsTheSettingsOfTheHousekeepingIntegration(): void
    {
        $settings    = new Integration();
        $integration = new HousekeepingIntegration();
        $integration->setIntegrationConfiguration($settings);

        $integrationsHelper = $this->createMock(IntegrationsHelper::class);
        $integrationsHelper->expects($this->once())
            ->method('getIntegration')
            ->with('housekeeping')
            ->willReturn($integration);

        $this->assertSame($settings, (new Config($integrationsHelper))->getIntegrationEntity());
    }

    /**
     * Passes on the error that Mautic's integrations helper throws when the housekeeping integration is not registered.
     *
     * @return void
     */
    public function testPassesOnTheErrorWhenTheIntegrationIsNotRegistered(): void
    {
        $notFoundException = new IntegrationNotFoundException('housekeeping either doesn\'t exist or has not been tagged with mautic.basic_integration');

        $integrationsHelper = $this->createMock(IntegrationsHelper::class);
        $integrationsHelper->method('getIntegration')
            ->willThrowException($notFoundException);

        $this->expectExceptionObject($notFoundException);

        (new Config($integrationsHelper))->getIntegrationEntity();
    }
}
