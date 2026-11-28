<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Stat;
use MauticPlugin\HousekeepingBundle\Tests\Fixtures\FixtureHelper;

final class EmailStatTokensDefaultTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    /**
     * Keeps the tokens of a saved email stat when the option to empty them is left at its default.
     *
     * @return void
     */
    public function testTokensAreStoredByDefault(): void
    {
        $fixtureHelper = new FixtureHelper($this->em);
        $fixtureHelper->enablePlugin();

        $contact = $fixtureHelper->createContact('tokens-default@test.com');
        $email   = $fixtureHelper->createEmail('Default Tokens Email');
        $stat    = $fixtureHelper->createEmailStat($contact, $email, new \DateTime(), ['{subject}' => 'Hello']);

        static::getContainer()->get('mautic.email.model.email')->saveEmailStat($stat);

        $this->em->clear();

        $stats = $this->em->getRepository(Stat::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(1, $stats);
        $this->assertSame(['{subject}' => 'Hello'], $stats[0]->getTokens());
    }
}
