<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Stat as EmailStat;
use Mautic\EmailBundle\Entity\StatDevice;
use Mautic\LeadBundle\Entity\LeadEventLog;
use Mautic\PageBundle\Entity\Hit;
use MauticPlugin\HousekeepingBundle\Service\DatabaseValue;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Fixtures\FixtureHelper;
use PHPUnit\Framework\Attributes\DataProvider;

final class BatchedCleanupCommandTest extends MauticMysqlTestCase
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
     * Deletes old page hits batch by batch and keeps the hits of an excluded email and the recent ones.
     *
     * @return void
     */
    public function testPageHitsKeepsExcludedEmailsAcrossBatches(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('batched-hits@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $excludedEmail = $this->fixtureHelper->createEmail('Batched Excluded Email');
        $otherEmail    = $this->fixtureHelper->createEmail('Batched Other Email');

        $this->fixtureHelper->createPageHit($contact, $oldDate);
        $excludedHit = $this->fixtureHelper->createPageHit($contact, $oldDate, $excludedEmail);
        $this->fixtureHelper->createPageHit($contact, $oldDate, $otherEmail);
        $this->fixtureHelper->createPageHit($contact, $oldDate);
        $recentHit = $this->fixtureHelper->createPageHit($contact, $this->fixtureHelper->daysAgo(10));

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'       => 30,
            '--page-hits'      => true,
            '--exclude-emails' => (string) $excludedEmail->getId(),
            '--batch-size'     => 1,
        ]);

        $this->em->clear();

        $hits = $this->em->getRepository(Hit::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(2, $hits);

        $hitIds = array_map(static fn (Hit $hit): int => (int) $hit->getId(), $hits);
        $this->assertContains((int) $excludedHit->getId(), $hitIds);
        $this->assertContains((int) $recentHit->getId(), $hitIds);

        $this->assertStringContainsString('3 page_hits', $commandTester->getDisplay());
        $this->assertSame(0, $commandTester->getStatusCode());
    }

    /**
     * Stops the batched delete at the first recent page hit and keeps the old hit that comes after it.
     *
     * @return void
     */
    public function testStopsAtTheFirstNewerRowAndLeavesLaterOldRowsForALaterRun(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('batched-bound@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $this->fixtureHelper->createPageHit($contact, $oldDate);
        $recentHit   = $this->fixtureHelper->createPageHit($contact, $this->fixtureHelper->daysAgo(10));
        $laterOldHit = $this->fixtureHelper->createPageHit($contact, $oldDate);

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'   => 30,
            '--page-hits'  => true,
            '--batch-size' => 1,
        ]);

        $this->em->clear();

        $hits = $this->em->getRepository(Hit::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(2, $hits);

        $hitIds = array_map(static fn (Hit $hit): int => (int) $hit->getId(), $hits);
        $this->assertContains((int) $recentHit->getId(), $hitIds);
        $this->assertContains((int) $laterOldHit->getId(), $hitIds);

        $this->assertStringContainsString('1 page_hits', $commandTester->getDisplay());
        $this->assertSame(0, $commandTester->getStatusCode());
    }

    /**
     * Stops after the row limit of the run and keeps the old page hits beyond it.
     *
     * @return void
     */
    public function testStopsAtTheRowLimitAndLeavesTheRestForTheNextRun(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('batched-limit@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $this->fixtureHelper->createPageHit($contact, $oldDate);
        $this->fixtureHelper->createPageHit($contact, $oldDate);
        $leftHit   = $this->fixtureHelper->createPageHit($contact, $oldDate);
        $recentHit = $this->fixtureHelper->createPageHit($contact, $this->fixtureHelper->daysAgo(10));

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'   => 30,
            '--page-hits'  => true,
            '--batch-size' => 5,
            '--max-rows'   => 2,
        ]);

        $this->em->clear();

        $hits = $this->em->getRepository(Hit::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(2, $hits);

        $hitIds = array_map(static fn (Hit $hit): int => (int) $hit->getId(), $hits);
        $this->assertContains((int) $leftHit->getId(), $hitIds);
        $this->assertContains((int) $recentHit->getId(), $hitIds);

        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('2 page_hits', $output);
        $this->assertStringContainsString('Stopped at the limit of 2 rows for this run.', $output);
        $this->assertSame(0, $commandTester->getStatusCode());
    }

    /**
     * Copies a deleted email stat and every device row its cascade removes to the archive tables.
     *
     * @return void
     */
    public function testArchiveKeepsACopyOfEveryDeletedRowAndOfTheRowsItsCascadeRemoves(): void
    {
        $this->fixtureHelper->enablePlugin();
        $this->dropArchiveTables();

        $contact = $this->fixtureHelper->createContact('batched-archive@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $closedEmail  = $this->fixtureHelper->createEmail('Batched Archive Closed Email', false);
        $closedStat   = $this->fixtureHelper->createEmailStat($contact, $closedEmail, $oldDate);
        $oldDevice    = $this->fixtureHelper->createEmailStatDevice($closedStat, $oldDate);
        $recentDevice = $this->fixtureHelper->createEmailStatDevice($closedStat, $this->fixtureHelper->daysAgo(10));

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'    => 30,
            '--email-stats' => true,
            '--batch-size'  => 1,
            '--archive'     => true,
        ]);

        $this->em->clear();

        $this->assertNull($this->em->getRepository(EmailStat::class)->find($closedStat->getId()));
        $this->assertCount(0, $this->em->getRepository(StatDevice::class)->findBy(['stat' => $closedStat->getId()]));
        $this->assertSame([(int) $closedStat->getId()], $this->archivedIds('email_stats'));
        $this->assertSame([(int) $oldDevice->getId(), (int) $recentDevice->getId()], $this->archivedIds('email_stats_devices'));

        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('1 email_stats_devices and 1 email_stats rows have been deleted.', $output);
        $this->assertStringContainsString('Every deleted or changed row was copied to a housekeeping_archive_ table first.', $output);
        $this->assertSame(0, $commandTester->getStatusCode());

        $this->dropArchiveTables();
    }

    /**
     * Optimizes email_stats_devices too when only the cascade of the email_stats delete removed its rows, in batches with or without the archive and in one delete.
     *
     * @dataProvider cascadeRunProvider
     *
     * @param array<string, mixed> $options the options of the run besides the cleanup and the optimization
     *
     * @return void
     */
    #[DataProvider('cascadeRunProvider')]
    public function testOptimizesTheTableOnlyTheCascadeChanged(array $options): void
    {
        $this->fixtureHelper->enablePlugin();
        $this->dropArchiveTables();

        $contact      = $this->fixtureHelper->createContact('batched-cascade@test.com');
        $closedEmail  = $this->fixtureHelper->createEmail('Batched Cascade Closed Email', false);
        $closedStat   = $this->fixtureHelper->createEmailStat($contact, $closedEmail, $this->fixtureHelper->daysAgo(400));
        $recentDevice = $this->fixtureHelper->createEmailStatDevice($closedStat, $this->fixtureHelper->daysAgo(10));

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'        => 30,
            '--email-stats'     => true,
            '--optimize-tables' => true,
        ] + $options);

        $this->em->clear();

        $this->assertNull($this->em->getRepository(StatDevice::class)->find($recentDevice->getId()));
        $this->assertStringContainsString('Optimized the 2 tables the run changed: '.MAUTIC_TABLE_PREFIX.'email_stats, '.MAUTIC_TABLE_PREFIX.'email_stats_devices.', $commandTester->getDisplay());
        $this->assertSame(0, $commandTester->getStatusCode());

        $this->dropArchiveTables();
    }

    /**
     * Returns the ways a run deletes: in batches with the archive, in batches without it, and in one delete.
     *
     * @return \Generator<string, array{array<string, mixed>}>
     */
    public static function cascadeRunProvider(): \Generator
    {
        yield 'batches with the archive' => [['--batch-size' => 1, '--archive' => true]];
        yield 'batches' => [['--batch-size' => 1]];
        yield 'one delete' => [[]];
    }

    /**
     * Optimizes only the table the run changed, and leaves the rows and the free space of another application's table in the same database.
     *
     * @dataProvider otherApplicationTableProvider
     *
     * @param string $otherTable the full name of the other application's table
     *
     * @return void
     */
    #[DataProvider('otherApplicationTableProvider')]
    public function testDoesNotOptimizeATableOfAnotherApplication(string $otherTable): void
    {
        $this->fixtureHelper->enablePlugin();
        $this->fixtureHelper->createOtherApplicationTable($otherTable);

        try {
            $contact = $this->fixtureHelper->createContact('batched-shared@test.com');
            $this->fixtureHelper->createLeadEventLog($contact, $this->fixtureHelper->daysAgo(400));

            $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
                '--days-old'        => 30,
                '--lead'            => true,
                '--optimize-tables' => true,
            ]);

            $this->assertStringContainsString('Optimized the table the run changed: '.MAUTIC_TABLE_PREFIX.'lead_event_log.', $commandTester->getDisplay());
            $this->assertSame(0, $commandTester->getStatusCode());
            $this->assertGreaterThan(0, $this->fixtureHelper->freeSpaceOf($otherTable), 'The table '.$otherTable.' was optimized.');
            $this->assertSame(2, DatabaseValue::toInt($this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM '.$otherTable)));
        } finally {
            $this->em->getConnection()->executeStatement('DROP TABLE '.$otherTable);
        }
    }

    /**
     * Returns table names of another application: a Mautic table name without this installation's prefix, and one with a prefix of its own.
     *
     * @return \Generator<string, array{string}>
     */
    public static function otherApplicationTableProvider(): \Generator
    {
        yield 'a Mautic table name without the prefix' => ['lead_event_log'];
        yield 'a prefix of its own' => ['shop_lead_event_log'];
    }

    /**
     * Optimizes only the Mautic table when the delete also removes rows of another application's table through a cascading key.
     *
     * @return void
     */
    public function testDoesNotOptimizeATableOfAnotherApplicationThatACascadeChanged(): void
    {
        $connection    = $this->em->getConnection();
        $pageHitsTable = MAUTIC_TABLE_PREFIX.'page_hits';

        $this->fixtureHelper->enablePlugin();
        $connection->executeStatement('CREATE TABLE shop_customer_notes ENGINE = InnoDB SELECT id AS hit_id FROM '.$pageHitsTable.' LIMIT 0');

        try {
            $connection->executeStatement('ALTER TABLE shop_customer_notes ADD FOREIGN KEY (hit_id) REFERENCES '.$pageHitsTable.' (id) ON DELETE CASCADE');
            $hit = $this->fixtureHelper->createPageHit($this->fixtureHelper->createContact('batched-shared-cascade@test.com'), $this->fixtureHelper->daysAgo(400));
            $connection->insert('shop_customer_notes', ['hit_id' => $hit->getId()]);

            $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
                '--days-old'        => 30,
                '--page-hits'       => true,
                '--optimize-tables' => true,
            ]);

            $this->assertStringContainsString('Optimized the table the run changed: '.$pageHitsTable.'.', $commandTester->getDisplay());
            $this->assertSame(0, $commandTester->getStatusCode());
            $this->assertSame(0, DatabaseValue::toInt($connection->fetchOne('SELECT COUNT(*) FROM shop_customer_notes')));
        } finally {
            $connection->executeStatement('DROP TABLE shop_customer_notes');
        }
    }

    /**
     * Deletes old event log rows of the listed object batch by batch and keeps rows of other objects and recent ones.
     *
     * @return void
     */
    public function testLeadObjectKeepsOtherObjectsAcrossBatches(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('batched-objects@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $this->fixtureHelper->createLeadEventLog($contact, $oldDate, 'lead', 'segment');
        $importLog = $this->fixtureHelper->createLeadEventLog($contact, $oldDate, 'lead', 'import');
        $this->fixtureHelper->createLeadEventLog($contact, $oldDate, 'lead', 'segment');
        $recentLog = $this->fixtureHelper->createLeadEventLog($contact, $this->fixtureHelper->daysAgo(10), 'lead', 'segment');

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'    => 30,
            '--lead-object' => 'segment',
            '--batch-size'  => 1,
        ]);

        $this->em->clear();

        $logs = $this->em->getRepository(LeadEventLog::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(2, $logs);

        $logIds = array_map(static fn (LeadEventLog $log): int => (int) $log->getId(), $logs);
        $this->assertContains((int) $importLog->getId(), $logIds);
        $this->assertContains((int) $recentLog->getId(), $logIds);

        $this->assertStringContainsString('2 lead_event_log', $commandTester->getDisplay());
        $this->assertSame(0, $commandTester->getStatusCode());
    }

    /**
     * Deletes old email stats of closed and expired emails batch by batch and keeps those of excluded and open emails.
     *
     * @return void
     */
    public function testEmailStatsKeepsExcludedAndOpenEmailsAcrossBatches(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('batched-stats@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $excludedEmail = $this->fixtureHelper->createEmail('Batched Excluded Unpublished Email', false);
        $closedEmail   = $this->fixtureHelper->createEmail('Batched Closed Email', false);
        $expiredEmail  = $this->fixtureHelper->createEmail('Batched Expired Email', true, $oldDate);
        $openEmail     = $this->fixtureHelper->createEmail('Batched Open Email');

        $excludedStat = $this->fixtureHelper->createEmailStat($contact, $excludedEmail, $oldDate);
        $closedStat   = $this->fixtureHelper->createEmailStat($contact, $closedEmail, $oldDate);
        $this->fixtureHelper->createEmailStat($contact, $expiredEmail, $oldDate);
        $openStat = $this->fixtureHelper->createEmailStat($contact, $openEmail, $oldDate);

        $this->fixtureHelper->createEmailStatDevice($excludedStat, $oldDate);
        $this->fixtureHelper->createEmailStatDevice($closedStat, $oldDate);

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'       => 30,
            '--email-stats'    => true,
            '--exclude-emails' => (string) $excludedEmail->getId(),
            '--batch-size'     => 1,
        ]);

        $this->em->clear();

        $stats = $this->em->getRepository(EmailStat::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(2, $stats);

        $statIds = array_map(static fn (EmailStat $stat): int => (int) $stat->getId(), $stats);
        $this->assertContains((int) $excludedStat->getId(), $statIds);
        $this->assertContains((int) $openStat->getId(), $statIds);

        $this->assertCount(1, $this->em->getRepository(StatDevice::class)->findBy(['stat' => $excludedStat->getId()]));

        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('1 email_stats_devices', $output);
        $this->assertStringContainsString('2 email_stats ', $output);
        $this->assertSame(0, $commandTester->getStatusCode());
    }

    /**
     * Returns the IDs held in the archive table of a table, in order.
     *
     * @param string $table the archived table without the prefix
     *
     * @return list<int>
     */
    private function archivedIds(string $table): array
    {
        return DatabaseValue::toIntList($this->em->getConnection()->fetchFirstColumn('SELECT id FROM '.MAUTIC_TABLE_PREFIX.EventLogCleanup::ARCHIVE_PREFIX.$table.' ORDER BY id'));
    }

    /**
     * Drops the archive tables of email stats, their devices and their replies.
     *
     * @return void
     */
    private function dropArchiveTables(): void
    {
        foreach (['email_stats', 'email_stats_devices', 'email_stat_replies'] as $table) {
            $this->em->getConnection()->executeStatement('DROP TABLE IF EXISTS '.MAUTIC_TABLE_PREFIX.EventLogCleanup::ARCHIVE_PREFIX.$table);
        }
    }
}
