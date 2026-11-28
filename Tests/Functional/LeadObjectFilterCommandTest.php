<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\LeadEventLog;
use Mautic\PageBundle\Entity\Hit;
use MauticPlugin\HousekeepingBundle\Tests\Fixtures\FixtureHelper;

final class LeadObjectFilterCommandTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    private FixtureHelper $fixtureHelper;

    /**
     * Prepares the fixture helper for each test.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtureHelper = new FixtureHelper($this->em);
    }

    /**
     * Deletes old event log rows of the listed object and keeps rows of other objects and recent ones.
     *
     * @return void
     */
    public function testDeletesOnlyTheListedObject(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('lead-object@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $this->fixtureHelper->createLeadEventLog($contact, $oldDate, 'lead', 'segment');
        $importLog = $this->fixtureHelper->createLeadEventLog($contact, $oldDate, 'lead', 'import');
        $recentLog = $this->fixtureHelper->createLeadEventLog($contact, $this->fixtureHelper->daysAgo(10), 'lead', 'segment');

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'    => 30,
            '--lead-object' => 'segment',
        ]);

        $this->em->clear();

        $logs = $this->em->getRepository(LeadEventLog::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(2, $logs);

        $logIds = array_map(static fn (LeadEventLog $log): int => (int) $log->getId(), $logs);
        $this->assertContains((int) $importLog->getId(), $logIds);
        $this->assertContains((int) $recentLog->getId(), $logIds);

        $this->assertStringContainsString('1 lead_event_log', $commandTester->getDisplay());
        $this->assertSame(0, $commandTester->getStatusCode());
    }

    /**
     * Deletes old event log rows of every object in a comma separated list and keeps rows of other objects.
     *
     * @return void
     */
    public function testAcceptsSeveralObjects(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('lead-objects@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $this->fixtureHelper->createLeadEventLog($contact, $oldDate, 'lead', 'segment');
        $this->fixtureHelper->createLeadEventLog($contact, $oldDate, 'lead', 'import');
        $keptLog = $this->fixtureHelper->createLeadEventLog($contact, $oldDate, 'campaign', 'action');

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'    => 30,
            '--lead-object' => 'segment, import',
        ]);

        $this->em->clear();

        $logs = $this->em->getRepository(LeadEventLog::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(1, $logs);
        $this->assertEquals($keptLog->getId(), $logs[0]->getId());
    }

    /**
     * Cleans only the lead event log when the object option is given, and keeps old page hits.
     *
     * @return void
     */
    public function testImpliesOnlyTheLeadEventLog(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('lead-object-only@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $this->fixtureHelper->createLeadEventLog($contact, $oldDate, 'lead', 'segment');
        $this->fixtureHelper->createPageHit($contact, $oldDate);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'    => 30,
            '--lead-object' => 'segment',
        ]);

        $this->em->clear();

        $this->assertCount(0, $this->em->getRepository(LeadEventLog::class)->findBy(['lead' => $contact->getId()]));
        $this->assertCount(1, $this->em->getRepository(Hit::class)->findBy(['lead' => $contact->getId()]));
    }

    /**
     * Counts only the rows of the listed object in a dry run and deletes nothing.
     *
     * @return void
     */
    public function testDryRunCountsOnlyTheListedObject(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('lead-object-dryrun@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $this->fixtureHelper->createLeadEventLog($contact, $oldDate, 'lead', 'segment');
        $this->fixtureHelper->createLeadEventLog($contact, $oldDate, 'lead', 'import');

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'    => 30,
            '--lead-object' => 'segment',
            '--dry-run'     => true,
        ]);

        $this->em->clear();

        $this->assertCount(2, $this->em->getRepository(LeadEventLog::class)->findBy(['lead' => $contact->getId()]));
        $this->assertStringContainsString('1 lead_event_log', $commandTester->getDisplay());
        $this->assertStringContainsString('This is a dry run', $commandTester->getDisplay());
    }

    /**
     * Rejects an object option that holds no object name and deletes nothing.
     *
     * @return void
     */
    public function testEmptyValueStopsWithoutDeleting(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('lead-object-empty@test.com');
        $this->fixtureHelper->createLeadEventLog($contact, $this->fixtureHelper->daysAgo(400), 'lead', 'segment');

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'    => 30,
            '--lead-object' => ' , ',
        ]);

        $this->em->clear();

        $this->assertCount(1, $this->em->getRepository(LeadEventLog::class)->findBy(['lead' => $contact->getId()]));
        $this->assertStringContainsString('--lead-object needs at least one object name', $commandTester->getDisplay());
        $this->assertSame(1, $commandTester->getStatusCode());
    }
}
