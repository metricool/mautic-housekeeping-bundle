<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Integration;

use Mautic\IntegrationsBundle\Integration\BasicIntegration;
use Mautic\IntegrationsBundle\Integration\ConfigurationTrait;
use Mautic\IntegrationsBundle\Integration\Interfaces\BasicInterface;

class HousekeepingIntegration extends BasicIntegration implements BasicInterface
{
    use ConfigurationTrait;

    public const INTEGRATION_NAME = 'housekeeping';
    public const DISPLAY_NAME     = 'Mautic Housekeeping';

    /**
     * Names the integration in Mautic.
     *
     * @return string the integration's name
     */
    public function getName(): string
    {
        return self::INTEGRATION_NAME;
    }

    /**
     * Names the plugin in Mautic's plugin management.
     *
     * @return string the name shown
     */
    public function getDisplayName(): string
    {
        return self::DISPLAY_NAME;
    }

    /**
     * Points at the plugin's icon.
     *
     * @return string the icon's path from Mautic's root
     */
    public function getIcon(): string
    {
        return 'plugins/HousekeepingBundle/Assets/img/icon.png';
    }
}
