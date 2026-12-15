<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Email;
use Mautic\PluginBundle\Entity\Plugin;
use MauticPlugin\HousekeepingBundle\Entity\CleanedEmail;
use MauticPlugin\HousekeepingBundle\Service\DatabaseValue;
use MauticPlugin\HousekeepingBundle\Tests\Fixtures\FixtureHelper;

final class CleanedEmailsRecordTest extends MauticMysqlTestCase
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
     * Records, in batches, the closed email whose old rows the cleanup deleted, and not the open email whose rows it kept.
     *
     * @return void
     */
    public function testBatchedRunRecordsTheEmailsWhoseRowsItDeleted(): void
    {
        $this->fixtureHelper->enablePlugin();
        [$closed, $open] = $this->closedAndOpenEmailsWithOldRows('batched');

        $this->testSymfonyCommand('mautic:housekeeping', ['--days-old' => 30, '--email-stats' => true, '--batch-size' => 1]);

        $this->assertSame([(int) $closed->getId()], $this->recordedEmailIds());
        $this->assertNotContains((int) $open->getId(), $this->recordedEmailIds());
    }

    /**
     * Records, in a run without batches, the closed email whose old rows the cleanup deleted.
     *
     * @return void
     */
    public function testRunWithoutBatchesRecordsTheEmailsWhoseRowsItDeleted(): void
    {
        $this->fixtureHelper->enablePlugin();
        [$closed] = $this->closedAndOpenEmailsWithOldRows('at-once');

        $this->testSymfonyCommand('mautic:housekeeping', ['--days-old' => 30, '--email-stats' => true]);

        $this->assertSame([(int) $closed->getId()], $this->recordedEmailIds());
    }

    /**
     * Records nothing on a dry run, which deletes nothing.
     *
     * @return void
     */
    public function testDryRunRecordsNothing(): void
    {
        $this->fixtureHelper->enablePlugin();
        $this->closedAndOpenEmailsWithOldRows('dry-run');

        $this->testSymfonyCommand('mautic:housekeeping', ['--days-old' => 30, '--email-stats' => true, '--batch-size' => 1, '--dry-run' => true]);

        $this->assertSame([], $this->recordedEmailIds());
    }

    /**
     * Keeps the date an email was first recorded when a later run deletes more of its rows.
     *
     * @return void
     */
    public function testKeepsTheFirstDateOfAnEmailRecordedAgain(): void
    {
        $this->fixtureHelper->enablePlugin();
        [$closed] = $this->closedAndOpenEmailsWithOldRows('again');
        $this->em->getConnection()->insert(MAUTIC_TABLE_PREFIX.CleanedEmail::TABLE, ['email_id' => $closed->getId(), 'date_added' => '2026-01-02 03:04:05']);

        $this->testSymfonyCommand('mautic:housekeeping', ['--days-old' => 30, '--email-stats' => true, '--batch-size' => 1]);

        $this->assertSame('2026-01-02 03:04:05', $this->em->getConnection()->fetchOne('SELECT date_added FROM '.MAUTIC_TABLE_PREFIX.CleanedEmail::TABLE.' WHERE email_id = ?', [$closed->getId()]));
    }

    /**
     * Creates the table on Mautic's plugin reload, when the plugin is installed at 1.0.1, which had no such table.
     *
     * @return void
     */
    public function testPluginReloadFromVersion101CreatesTheTable(): void
    {
        $this->em->getConnection()->executeStatement('DROP TABLE IF EXISTS '.MAUTIC_TABLE_PREFIX.CleanedEmail::TABLE);
        $plugin = new Plugin();
        $plugin->setName('Mautic Housekeeping');
        $plugin->setBundle('HousekeepingBundle');
        $plugin->setVersion('1.0.1');
        $this->em->persist($plugin);
        $this->em->flush();

        $this->testSymfonyCommand('mautic:plugins:reload');

        $this->assertTrue($this->em->getConnection()->createSchemaManager()->tablesExist([MAUTIC_TABLE_PREFIX.CleanedEmail::TABLE]));
    }

    /**
     * Saves a closed and an open segment email, each with one row sent 400 days ago.
     *
     * @param string $name a name that keeps the test's contacts and segments apart
     *
     * @return array{0: Email, 1: Email} the closed email, then the open one
     */
    private function closedAndOpenEmailsWithOldRows(string $name): array
    {
        $closed = $this->fixtureHelper->createSegmentEmail('Closed '.$name, false, [$this->fixtureHelper->createSegment('closed-'.$name)]);
        $open   = $this->fixtureHelper->createSegmentEmail('Open '.$name, true, [$this->fixtureHelper->createSegment('open-'.$name)]);
        $this->fixtureHelper->createEmailStat($this->fixtureHelper->createContact('closed-'.$name.'@example.com'), $closed, $this->fixtureHelper->daysAgo(400));
        $this->fixtureHelper->createEmailStat($this->fixtureHelper->createContact('open-'.$name.'@example.com'), $open, $this->fixtureHelper->daysAgo(400));

        return [$closed, $open];
    }

    /**
     * Reads the IDs of the recorded emails, in ascending order.
     *
     * @return list<int> the IDs
     */
    private function recordedEmailIds(): array
    {
        return DatabaseValue::toIntList($this->em->getConnection()->fetchFirstColumn('SELECT email_id FROM '.MAUTIC_TABLE_PREFIX.CleanedEmail::TABLE.' ORDER BY email_id'));
    }
}
