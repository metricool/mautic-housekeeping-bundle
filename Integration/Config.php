<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Integration;

use Mautic\IntegrationsBundle\Exception\IntegrationNotFoundException;
use Mautic\IntegrationsBundle\Helper\IntegrationsHelper;
use Mautic\PluginBundle\Entity\Integration;

class Config
{
    /**
     * Sets up the settings on Mautic's integrations.
     *
     * @param IntegrationsHelper $integrationsHelper finds the plugin's integration
     */
    public function __construct(private readonly IntegrationsHelper $integrationsHelper)
    {
    }

    /**
     * Tells whether the plugin is published in Mautic's plugin management.
     *
     * @return bool true when it is published, false when it is not or cannot be found
     */
    public function isPublished(): bool
    {
        try {
            $integration = $this->getIntegrationEntity();

            return (bool) $integration->getIsPublished();
        } catch (IntegrationNotFoundException) {
            return false;
        }
    }

    /**
     * Reads the plugin's integration settings.
     *
     * @return Integration the settings
     *
     * @throws IntegrationNotFoundException
     */
    public function getIntegrationEntity(): Integration
    {
        $integrationObject = $this->integrationsHelper->getIntegration(HousekeepingIntegration::INTEGRATION_NAME);

        return $integrationObject->getIntegrationConfiguration();
    }
}
