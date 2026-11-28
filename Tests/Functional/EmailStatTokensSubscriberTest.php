<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Model\EmailModel;
use MauticPlugin\HousekeepingBundle\EventListener\EmailStatTokensSubscriber;
use MauticPlugin\HousekeepingBundle\Tests\Fixtures\FixtureHelper;

final class EmailStatTokensSubscriberTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    private FixtureHelper $fixtureHelper;

    /**
     * Turns the option to empty the tokens on and prepares the fixture helper for each test.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->configParams[EmailStatTokensSubscriber::PARAMETER] = true;

        parent::setUp();

        $this->fixtureHelper = new FixtureHelper($this->em);
    }

    /**
     * Saves a new email stat without its tokens when the plugin is published.
     *
     * @return void
     */
    public function testNewStatIsSavedWithoutTokens(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('tokens-new@test.com');
        $email   = $this->fixtureHelper->createEmail('New Stat Email');

        $stat = new Stat();
        $stat->setLead($contact);
        $stat->setEmail($email);
        $stat->setEmailAddress('tokens-new@test.com');
        $stat->setDateSent(new \DateTime());
        $stat->setTrackingHash(bin2hex(random_bytes(16)));
        $stat->setTokens(['{subject}' => 'Hello']);

        $this->getEmailModel()->saveEmailStat($stat);

        $this->em->clear();

        $stats = $this->em->getRepository(Stat::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(1, $stats);
        $this->assertSame([], $stats[0]->getTokens());
    }

    /**
     * Empties the tokens of a stored email stat when it is saved again.
     *
     * @return void
     */
    public function testExistingStatLosesItsTokensWhenSavedAgain(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('tokens-existing@test.com');
        $email   = $this->fixtureHelper->createEmail('Existing Stat Email');
        $stat    = $this->fixtureHelper->createEmailStat($contact, $email, new \DateTime(), ['{subject}' => 'Hello']);

        $this->getEmailModel()->saveEmailStat($stat);

        $this->em->clear();

        $stats = $this->em->getRepository(Stat::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(1, $stats);
        $this->assertSame([], $stats[0]->getTokens());
    }

    /**
     * Keeps the tokens of a saved email stat when the plugin is not published.
     *
     * @return void
     */
    public function testTokensAreKeptWhenThePluginIsNotPublished(): void
    {
        $contact = $this->fixtureHelper->createContact('tokens-unpublished@test.com');
        $email   = $this->fixtureHelper->createEmail('Unpublished Plugin Email');
        $stat    = $this->fixtureHelper->createEmailStat($contact, $email, new \DateTime(), ['{subject}' => 'Hello']);

        $this->getEmailModel()->saveEmailStat($stat);

        $this->em->clear();

        $stats = $this->em->getRepository(Stat::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(1, $stats);
        $this->assertSame(['{subject}' => 'Hello'], $stats[0]->getTokens());
    }

    /**
     * Returns the email model from the container.
     *
     * @return EmailModel the model that saves email stats
     */
    private function getEmailModel(): EmailModel
    {
        return static::getContainer()->get('mautic.email.model.email');
    }
}
