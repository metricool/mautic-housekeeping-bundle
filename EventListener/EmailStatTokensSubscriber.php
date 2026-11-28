<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\EventListener;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\Event\EmailStatEvent;
use MauticPlugin\HousekeepingBundle\Integration\Config;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

class EmailStatTokensSubscriber implements EventSubscriberInterface
{
    public const PARAMETER = 'housekeeping_skip_email_stats_tokens';

    private ?bool $isEnabled = null;

    /**
     * Sets up the subscriber on Mautic's settings and the plugin's settings.
     *
     * @param CoreParametersHelper $coreParametersHelper reads the setting that skips the tokens
     * @param Config               $config               tells whether the plugin is published
     */
    public function __construct(
        private readonly CoreParametersHelper $coreParametersHelper,
        private readonly Config $config,
    ) {
    }

    /**
     * Listens to the save of email stats.
     * Uses the event name instead of EmailEvents::ON_EMAIL_STAT_PRE_SAVE, which does not exist on Mautic 5.0.
     *
     * @return array<string, string> the event and the method that handles it
     */
    public static function getSubscribedEvents(): array
    {
        return ['mautic.email.on_email_stat_pre_save' => 'onEmailStatPreSave'];
    }

    /**
     * Empties the tokens of every stat about to be saved, so they never reach email_stats.tokens.
     *
     * @param EmailStatEvent $event the stats about to be saved
     *
     * @return void
     */
    public function onEmailStatPreSave(EmailStatEvent $event): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        foreach ($event->getStats() as $stat) {
            $stat->setTokens([]);
        }
    }

    /**
     * Tells whether the tokens are skipped. The setting and the plugin's state are read once per process, because this runs for every saved stat.
     *
     * @return bool true when the setting is on and the plugin is published
     */
    private function isEnabled(): bool
    {
        return $this->isEnabled ??= (bool) $this->coreParametersHelper->get(self::PARAMETER) && $this->config->isPublished();
    }
}
