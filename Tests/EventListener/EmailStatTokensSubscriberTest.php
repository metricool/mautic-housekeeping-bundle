<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\EventListener;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Event\EmailStatEvent;
use MauticPlugin\HousekeepingBundle\EventListener\EmailStatTokensSubscriber;
use MauticPlugin\HousekeepingBundle\Integration\Config;
use PHPUnit\Framework\TestCase;

final class EmailStatTokensSubscriberTest extends TestCase
{
    /**
     * Listens to the event fired before an email stat is saved.
     *
     * @return void
     */
    public function testSubscribesToTheStatPreSaveEvent(): void
    {
        $this->assertArrayHasKey(EmailEvents::ON_EMAIL_STAT_PRE_SAVE, EmailStatTokensSubscriber::getSubscribedEvents());
    }

    /**
     * Empties the tokens of every stat in the event when the option is on and the plugin is published.
     *
     * @return void
     */
    public function testEmptiesTokensWhenTheOptionIsOnAndThePluginIsPublished(): void
    {
        $firstStat  = $this->createStat();
        $secondStat = $this->createStat();

        $this->createSubscriber(true, true)->onEmailStatPreSave(new EmailStatEvent([$firstStat, $secondStat]));

        $this->assertSame([], $firstStat->getTokens());
        $this->assertSame([], $secondStat->getTokens());
    }

    /**
     * Keeps the tokens of a stat when the plugin is not published.
     *
     * @return void
     */
    public function testKeepsTokensWhenThePluginIsNotPublished(): void
    {
        $stat = $this->createStat();

        $this->createSubscriber(true, false)->onEmailStatPreSave(new EmailStatEvent([$stat]));

        $this->assertSame(['{subject}' => 'Hello'], $stat->getTokens());
    }

    /**
     * Keeps the tokens of a stat and never asks whether the plugin is published when the option is off.
     *
     * @return void
     */
    public function testKeepsTokensAndSkipsThePluginCheckWhenTheOptionIsOff(): void
    {
        $stat = $this->createStat();

        $coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $coreParametersHelper->method('get')
            ->with(EmailStatTokensSubscriber::PARAMETER)
            ->willReturn(false);

        $config = $this->createMock(Config::class);
        $config->expects($this->never())
            ->method('isPublished');

        (new EmailStatTokensSubscriber($coreParametersHelper, $config))->onEmailStatPreSave(new EmailStatEvent([$stat]));

        $this->assertSame(['{subject}' => 'Hello'], $stat->getTokens());
    }

    /**
     * Reads the option and checks whether the plugin is published only once across several events.
     *
     * @return void
     */
    public function testChecksThePluginOnlyOnce(): void
    {
        $coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $coreParametersHelper->expects($this->once())
            ->method('get')
            ->willReturn(true);

        $config = $this->createMock(Config::class);
        $config->expects($this->once())
            ->method('isPublished')
            ->willReturn(true);

        $subscriber = new EmailStatTokensSubscriber($coreParametersHelper, $config);
        $subscriber->onEmailStatPreSave(new EmailStatEvent([$this->createStat()]));
        $subscriber->onEmailStatPreSave(new EmailStatEvent([$this->createStat()]));
    }

    /**
     * Creates the subscriber with the option and the plugin's published state given.
     *
     * @param bool $isOptionOn  whether the option to empty the tokens is on
     * @param bool $isPublished whether the plugin is published
     *
     * @return EmailStatTokensSubscriber the subscriber under test
     */
    private function createSubscriber(bool $isOptionOn, bool $isPublished): EmailStatTokensSubscriber
    {
        $coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $coreParametersHelper->method('get')
            ->with(EmailStatTokensSubscriber::PARAMETER)
            ->willReturn($isOptionOn);

        $config = $this->createMock(Config::class);
        $config->method('isPublished')
            ->willReturn($isPublished);

        return new EmailStatTokensSubscriber($coreParametersHelper, $config);
    }

    /**
     * Creates an email stat that holds a subject token.
     *
     * @return Stat the stat with its token
     */
    private function createStat(): Stat
    {
        $stat = new Stat();
        $stat->setTokens(['{subject}' => 'Hello']);

        return $stat;
    }
}
