<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Functional;

use Doctrine\DBAL\DriverManager;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use MauticPlugin\HousekeepingBundle\Service\DatabaseValue;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Fixtures\FixtureHelper;

final class IpAddressesCleanupCommandTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    private FixtureHelper $fixtureHelper;

    /**
     * Enables the plugin before each test.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtureHelper = new FixtureHelper($this->em);
        $this->fixtureHelper->enablePlugin();
    }

    /**
     * Deletes the address no table uses and keeps the ones a page hit, a device row and a contact use.
     *
     * @return void
     */
    public function testDeletesOnlyTheAddressesNoTableUses(): void
    {
        $contact = $this->fixtureHelper->createContact('ip-users@test.com');
        $recent  = $this->fixtureHelper->daysAgo(10);
        $hit     = $this->fixtureHelper->createPageHit($contact, $recent);
        $device  = $this->fixtureHelper->createEmailStatDevice($this->fixtureHelper->createEmailStat($contact, null, $recent), $recent);
        $linked  = $this->fixtureHelper->createIpAddress('192.0.2.10');
        $this->fixtureHelper->addIpAddressToContact($contact, $linked);

        $unused = $this->fixtureHelper->createIpAddress('192.0.2.11');
        $this->keepNewestPast();

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--ip-addresses' => true,
            '--batch-size'   => 10,
        ]);

        $this->assertTrue($this->addressExists(self::addressIdOf($hit->getIpAddress())));
        $this->assertTrue($this->addressExists(self::addressIdOf($device->getIpAddress())));
        $this->assertTrue($this->addressExists((int) $linked->getId()));
        $this->assertFalse($this->addressExists((int) $unused->getId()));

        $this->assertStringContainsString('1 ip_addresses rows have been deleted.', $commandTester->getDisplay());
        $this->assertSame(0, $commandTester->getStatusCode());
    }

    /**
     * Leaves the newest addresses alone, even when no table uses them.
     * The highest ID depends on the tests run before, because a rollback does not take back an auto-increment value, so the expected message is worked out from it.
     *
     * @return void
     */
    public function testKeepsTheNewestAddresses(): void
    {
        $unusedId = (int) $this->fixtureHelper->createIpAddress('192.0.2.12')->getId();
        $upper    = $this->maxAddressId() - EventLogCleanup::IP_KEEP_NEWEST;

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--ip-addresses' => true,
            '--batch-size'   => 10,
        ]);

        $this->assertGreaterThan($upper, $unusedId);
        $this->assertTrue($this->addressExists($unusedId));
        $this->assertStringContainsString(
            $upper >= 1 ? 'checked every ID up to '.$upper.' and left out the newest '.EventLogCleanup::IP_KEEP_NEWEST.' IDs.' : 'checked no IDs',
            $commandTester->getDisplay()
        );
        $this->assertSame(0, $commandTester->getStatusCode());
    }

    /**
     * Keeps an address that only an archived page hit uses, through the index the archive run adds to the archive table it creates, and lets the hit be put back.
     *
     * @return void
     */
    public function testKeepsAnAddressOnlyAnArchivedRowUses(): void
    {
        $this->dropArchiveTables();

        try {
            $contact = $this->fixtureHelper->createContact('ip-archived@test.com');
            $hit     = $this->fixtureHelper->createPageHit($contact, $this->fixtureHelper->daysAgo(400));
            $hitId   = (int) $hit->getId();
            $hitIp   = self::addressIdOf($hit->getIpAddress());
            $unused  = $this->fixtureHelper->createIpAddress('192.0.2.13');

            $archiveRun = $this->testSymfonyCommand('mautic:housekeeping', [
                '--days-old'   => 30,
                '--page-hits'  => true,
                '--batch-size' => 1,
                '--archive'    => true,
            ]);

            $this->assertStringContainsString('1 page_hits rows have been deleted.', $archiveRun->getDisplay());
            $this->assertSame(1, $this->archiveIndexCount('page_hits'));

            $this->keepNewestPast();

            $ipRun = $this->testSymfonyCommand('mautic:housekeeping', [
                '--ip-addresses' => true,
                '--batch-size'   => 10,
            ]);

            $this->assertSame(0, $ipRun->getStatusCode());
            $this->assertTrue($this->addressExists($hitIp));
            $this->assertFalse($this->addressExists((int) $unused->getId()));

            $this->assertSame(1, (int) $this->em->getConnection()->executeStatement(
                'INSERT INTO '.MAUTIC_TABLE_PREFIX.'page_hits SELECT * FROM '.self::archiveTableOf('page_hits').' WHERE id = :id',
                ['id' => $hitId]
            ));
        } finally {
            $this->dropArchiveTables();
        }
    }

    /**
     * Adds no index to an archive table that exists before the archive run, and adds it once the run creates the table itself.
     *
     * @return void
     */
    public function testArchiveRunIndexesOnlyAnArchiveTableItCreates(): void
    {
        $this->dropArchiveTables();

        try {
            $contact = $this->fixtureHelper->createContact('ip-new-archive@test.com');
            $this->createUnindexedArchive('page_hits');
            $this->fixtureHelper->createPageHit($contact, $this->fixtureHelper->daysAgo(400));

            $runOnExistingTable = $this->testSymfonyCommand('mautic:housekeeping', ['--days-old' => 30, '--page-hits' => true, '--batch-size' => 1, '--archive' => true]);

            $this->assertSame(0, $runOnExistingTable->getStatusCode());
            $this->assertStringContainsString('1 page_hits rows have been deleted.', $runOnExistingTable->getDisplay());
            $this->assertSame(0, $this->archiveIndexCount('page_hits'));

            $this->dropArchiveTables();
            $this->fixtureHelper->createPageHit($contact, $this->fixtureHelper->daysAgo(400));

            $runCreatingTable = $this->testSymfonyCommand('mautic:housekeeping', ['--days-old' => 30, '--page-hits' => true, '--batch-size' => 1, '--archive' => true]);

            $this->assertSame(0, $runCreatingTable->getStatusCode());
            $this->assertStringContainsString('1 page_hits rows have been deleted.', $runCreatingTable->getDisplay());
            $this->assertSame(1, $this->archiveIndexCount('page_hits'));
        } finally {
            $this->dropArchiveTables();
        }
    }

    /**
     * Archives a plugin table whose address columns are named with a dash and a reserved word, and indexes both in the archive table it creates.
     *
     * @return void
     */
    public function testArchiveRunIndexesAddressColumnsWhoseNamesNeedQuotes(): void
    {
        $connection   = $this->em->getConnection();
        $hitNoteTable = MAUTIC_TABLE_PREFIX.'housekeeping_test_hit_notes';
        $archiveTable = self::archiveTableOf('housekeeping_test_hit_notes');

        $this->dropArchiveTables();
        $connection->executeStatement('DROP TABLE IF EXISTS '.$hitNoteTable.', '.$archiveTable);
        $connection->executeStatement('CREATE TABLE '.$hitNoteTable.' ENGINE=InnoDB SELECT id AS hit_id, ip_id AS `visitor-ip`, ip_id AS `key` FROM '.MAUTIC_TABLE_PREFIX.'page_hits LIMIT 0');
        $connection->executeStatement('ALTER TABLE '.$hitNoteTable.' ADD FOREIGN KEY (hit_id) REFERENCES '.MAUTIC_TABLE_PREFIX.'page_hits (id) ON DELETE CASCADE, ADD FOREIGN KEY (`visitor-ip`) REFERENCES '.MAUTIC_TABLE_PREFIX.'ip_addresses (id), ADD FOREIGN KEY (`key`) REFERENCES '.MAUTIC_TABLE_PREFIX.'ip_addresses (id)');

        try {
            $hit = $this->fixtureHelper->createPageHit($this->fixtureHelper->createContact('ip-quoted@test.com'), $this->fixtureHelper->daysAgo(400));
            $connection->executeStatement('INSERT INTO '.$hitNoteTable.' SELECT id, ip_id, ip_id FROM '.MAUTIC_TABLE_PREFIX.'page_hits WHERE id = :id', ['id' => $hit->getId()]);

            $commandTester = $this->testSymfonyCommand('mautic:housekeeping', ['--days-old' => 30, '--page-hits' => true, '--batch-size' => 1, '--archive' => true]);

            $this->assertSame(0, $commandTester->getStatusCode());
            $this->assertStringContainsString('1 page_hits rows have been deleted.', $commandTester->getDisplay());
            $this->assertSame(1, DatabaseValue::toInt($connection->fetchOne('SELECT COUNT(*) FROM '.$archiveTable)));
            $this->assertSame(['housekeeping_key', 'housekeeping_visitor-ip'], $connection->fetchFirstColumn(
                'SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table ORDER BY INDEX_NAME',
                ['table' => $archiveTable]
            ));
        } finally {
            $connection->executeStatement('DROP TABLE IF EXISTS '.$hitNoteTable.', '.$archiveTable);
            $this->dropArchiveTables();
        }
    }

    /**
     * Prints, on a dry run, the archive table with no index on its address column and the statement that adds it, adds no index, and deletes nothing.
     *
     * @return void
     */
    public function testDryRunReportsAnArchiveTableWithNoIndexAndAddsNone(): void
    {
        $this->dropArchiveTables();

        try {
            $this->createUnindexedArchive('page_hits');
            $unused = $this->fixtureHelper->createIpAddress('192.0.2.26');
            $this->keepNewestPast();

            $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
                '--ip-addresses' => true,
                '--dry-run'      => true,
                '--batch-size'   => 10,
            ]);

            $this->assertSame(0, $commandTester->getStatusCode());
            $this->assertStringContainsString('Warning: the address column of these archive tables has no index: '.self::archiveTableOf('page_hits').'.ip_id.', $commandTester->getDisplay());
            $this->assertStringContainsString(self::archiveIndexStatementOf('page_hits'), $commandTester->getDisplay());
            $this->assertStringContainsString('1 ip_addresses rows would have been deleted. This is a dry run.', $commandTester->getDisplay());
            $this->assertSame(0, $this->archiveIndexCount('page_hits'));
            $this->assertTrue($this->addressExists((int) $unused->getId()));
        } finally {
            $this->dropArchiveTables();
        }
    }

    /**
     * Stops a real run before it deletes any address when an archive table has no index on its address column, names the statement that adds it, and adds no index.
     *
     * @return void
     */
    public function testRealRunStopsOnAnArchiveTableWithNoIndex(): void
    {
        $this->dropArchiveTables();

        try {
            $this->createUnindexedArchive('page_hits');
            $unused = $this->fixtureHelper->createIpAddress('192.0.2.27');
            $this->keepNewestPast();

            $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
                '--ip-addresses' => true,
                '--batch-size'   => 10,
            ]);

            $this->assertSame(1, $commandTester->getStatusCode());
            $this->assertStringContainsString('Cannot clean '.MAUTIC_TABLE_PREFIX.'ip_addresses, because the address column of these archive tables has no index: '.self::archiveTableOf('page_hits').'.ip_id.', $commandTester->getDisplay());
            $this->assertStringContainsString(self::archiveIndexStatementOf('page_hits'), $commandTester->getDisplay());
            $this->assertSame(0, $this->archiveIndexCount('page_hits'));
            $this->assertTrue($this->addressExists((int) $unused->getId()));
        } finally {
            $this->dropArchiveTables();
        }
    }

    /**
     * Counts a table as a user through its foreign key, even when the key cascades on delete.
     *
     * @return void
     */
    public function testCountsATableWithAnyKeyToIpAddresses(): void
    {
        $connection = $this->em->getConnection();
        $table      = MAUTIC_TABLE_PREFIX.'housekeeping_test_ip_user';
        $idType     = DatabaseValue::toText($connection->fetchOne(
            "SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = 'id'",
            ['table' => MAUTIC_TABLE_PREFIX.'ip_addresses']
        ));

        $connection->executeStatement('DROP TABLE IF EXISTS '.$table);
        $connection->executeStatement('CREATE TABLE '.$table.' (id INT UNSIGNED AUTO_INCREMENT NOT NULL PRIMARY KEY, ip_id '.$idType.' NOT NULL, CONSTRAINT '.$table.'_ip_id FOREIGN KEY (ip_id) REFERENCES '.MAUTIC_TABLE_PREFIX.'ip_addresses (id) ON DELETE CASCADE) ENGINE=InnoDB');

        try {
            $used   = $this->fixtureHelper->createIpAddress('192.0.2.14');
            $unused = $this->fixtureHelper->createIpAddress('192.0.2.15');
            $connection->insert($table, ['ip_id' => $used->getId()]);
            $this->keepNewestPast();

            $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
                '--ip-addresses' => true,
                '--batch-size'   => 10,
            ]);

            $this->assertSame(0, $commandTester->getStatusCode());
            $this->assertTrue($this->addressExists((int) $used->getId()));
            $this->assertFalse($this->addressExists((int) $unused->getId()));
            $this->assertSame(1, DatabaseValue::toInt($connection->fetchOne('SELECT COUNT(*) FROM '.$table)));
        } finally {
            $connection->executeStatement('DROP TABLE IF EXISTS '.$table);
        }
    }

    /**
     * Stops before it deletes any address when a table that is not an archive has the address column with no foreign key, even with an index on it.
     *
     * @return void
     */
    public function testRejectsATableWithAnAddressColumnButNoForeignKey(): void
    {
        $connection = $this->em->getConnection();
        $table      = MAUTIC_TABLE_PREFIX.'housekeeping_test_ip_copy';

        $connection->executeStatement('DROP TABLE IF EXISTS '.$table);
        $connection->executeStatement('CREATE TABLE '.$table.' (ip_id INT UNSIGNED NULL, KEY housekeeping_test_ip_id (ip_id)) ENGINE=InnoDB');

        try {
            $unused = $this->fixtureHelper->createIpAddress('192.0.2.16');
            $this->keepNewestPast();

            $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
                '--ip-addresses' => true,
                '--batch-size'   => 10,
            ]);

            $this->assertSame(1, $commandTester->getStatusCode());
            $this->assertStringContainsString('has no foreign key to it, so a row added there would not wait for the delete', $commandTester->getDisplay());
            $this->assertTrue($this->addressExists((int) $unused->getId()));
        } finally {
            $connection->executeStatement('DROP TABLE IF EXISTS '.$table);
        }
    }

    /**
     * Skips an address that an open transaction of another connection is linking to a contact, and deletes the rest.
     *
     * @return void
     */
    public function testSkipsAnAddressThatALiveTransactionIsUsing(): void
    {
        $contact = $this->fixtureHelper->createContact('ip-live@test.com');
        $live    = $this->fixtureHelper->createIpAddress('192.0.2.17');
        $unused  = $this->fixtureHelper->createIpAddress('192.0.2.18');
        $this->keepNewestPast();

        $other = DriverManager::getConnection($this->em->getConnection()->getParams());

        try {
            $other->beginTransaction();
            $other->insert(MAUTIC_TABLE_PREFIX.'lead_ips_xref', ['lead_id' => $contact->getId(), 'ip_id' => $live->getId()]);

            $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
                '--ip-addresses' => true,
                '--batch-size'   => 10,
            ]);

            $this->assertSame(0, $commandTester->getStatusCode());
            $this->assertTrue($this->addressExists((int) $live->getId()));
            $this->assertFalse($this->addressExists((int) $unused->getId()));
            $this->assertStringContainsString('1 ip_addresses rows were in use or locked', $commandTester->getDisplay());
        } finally {
            if ($other->isTransactionActive()) {
                $other->rollBack();
            }

            $other->close();
        }
    }

    /**
     * Deletes in each slice only the addresses of its own blocks, and names the slice.
     *
     * @return void
     */
    public function testSliceOnlyTouchesItsOwnBlocks(): void
    {
        $block  = intdiv($this->maxAddressId(), EventLogCleanup::IP_SLICE_BLOCK) + 1;
        $first  = $block * EventLogCleanup::IP_SLICE_BLOCK + 5;
        $second = ($block + 1) * EventLogCleanup::IP_SLICE_BLOCK + 5;
        $slice  = $block % 2 + 1;

        $this->fixtureHelper->createIpAddressWithId($first);
        $this->fixtureHelper->createIpAddressWithId($second, '192.0.2.2');
        $this->keepNewestPast();

        $firstRun = $this->testSymfonyCommand('mautic:housekeeping', [
            '--ip-addresses' => true,
            '--ip-slice'     => $slice.'/2',
            '--batch-size'   => 10,
        ]);

        $this->assertFalse($this->addressExists($first));
        $this->assertTrue($this->addressExists($second));
        $this->assertStringContainsString('checked slice '.$slice.' of 2 of the IDs', $firstRun->getDisplay());

        $secondRun = $this->testSymfonyCommand('mautic:housekeeping', [
            '--ip-addresses' => true,
            '--ip-slice'     => (3 - $slice).'/2',
            '--batch-size'   => 10,
        ]);

        $this->assertFalse($this->addressExists($second));
        $this->assertStringContainsString('checked slice '.(3 - $slice).' of 2 of the IDs', $secondRun->getDisplay());
    }

    /**
     * Counts the unused addresses on a dry run and deletes none.
     *
     * @return void
     */
    public function testDryRunCountsWithoutDeleting(): void
    {
        $unused = $this->fixtureHelper->createIpAddress('192.0.2.19');
        $this->keepNewestPast();

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--ip-addresses' => true,
            '--dry-run'      => true,
            '--batch-size'   => 10,
        ]);

        $this->assertTrue($this->addressExists((int) $unused->getId()));
        $this->assertStringContainsString('1 ip_addresses rows would have been deleted. This is a dry run.', $commandTester->getDisplay());
        $this->assertSame(0, $commandTester->getStatusCode());
    }

    /**
     * Copies every address it deletes to the archive table.
     *
     * @return void
     */
    public function testArchiveKeepsACopyOfEveryDeletedAddress(): void
    {
        $this->dropArchiveTables();

        try {
            $first  = $this->fixtureHelper->createIpAddress('192.0.2.20');
            $second = $this->fixtureHelper->createIpAddress('192.0.2.21');
            $this->keepNewestPast();

            $before        = $this->addressIds();
            $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
                '--ip-addresses' => true,
                '--batch-size'   => 10,
                '--archive'      => true,
            ]);
            $deleted = array_values(array_diff($before, $this->addressIds()));

            $this->assertContains((int) $first->getId(), $deleted);
            $this->assertContains((int) $second->getId(), $deleted);
            $this->assertSame($deleted, $this->archivedAddressIds());
            $this->assertStringContainsString('Every deleted or changed row was copied to a housekeeping_archive_ table first.', $commandTester->getDisplay());
            $this->assertSame(0, $commandTester->getStatusCode());
        } finally {
            $this->dropArchiveTables();
        }
    }

    /**
     * Deletes the lowest unused addresses up to the row limit, leaves the rest, and says the ID it stopped at.
     *
     * @return void
     */
    public function testStopsAtTheRowLimit(): void
    {
        $first  = $this->fixtureHelper->createIpAddress('192.0.2.22');
        $second = $this->fixtureHelper->createIpAddress('192.0.2.23');
        $third  = $this->fixtureHelper->createIpAddress('192.0.2.24');
        $this->keepNewestPast();

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--ip-addresses' => true,
            '--batch-size'   => 5,
            '--max-rows'     => 2,
        ]);

        $this->assertFalse($this->addressExists((int) $first->getId()));
        $this->assertFalse($this->addressExists((int) $second->getId()));
        $this->assertTrue($this->addressExists((int) $third->getId()));
        $this->assertStringContainsString('Stopped at the limit of 2 rows for this run.', $commandTester->getDisplay());
        $this->assertStringContainsString('The ip_addresses cleanup stopped at ID '.$second->getId().', before it checked every ID up to', $commandTester->getDisplay());
        $this->assertStringNotContainsString('cleanup checked every ID', $commandTester->getDisplay());
        $this->assertSame(0, $commandTester->getStatusCode());
    }

    /**
     * Leaves unused addresses alone when the run names another cleanup.
     *
     * @return void
     */
    public function testOtherCleanupsLeaveIpAddressesAlone(): void
    {
        $unused = $this->fixtureHelper->createIpAddress('192.0.2.25');
        $this->keepNewestPast();

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', ['--page-hits' => true]);

        $this->assertTrue($this->addressExists((int) $unused->getId()));
        $this->assertStringNotContainsString('ip_addresses', $commandTester->getDisplay());
        $this->assertSame(0, $commandTester->getStatusCode());
    }

    /**
     * Adds an address far above every other, so a run checks every address made before it.
     *
     * @return void
     */
    private function keepNewestPast(): void
    {
        $this->fixtureHelper->createIpAddressWithId($this->maxAddressId() + EventLogCleanup::IP_KEEP_NEWEST + 1, '192.0.2.250');
    }

    /**
     * Returns the highest ID in ip_addresses.
     *
     * @return int the highest ID, 0 when the table is empty
     */
    private function maxAddressId(): int
    {
        return DatabaseValue::toNullableInt($this->em->getConnection()->fetchOne('SELECT MAX(id) FROM '.MAUTIC_TABLE_PREFIX.'ip_addresses')) ?? 0;
    }

    /**
     * Reads the ID of an address that a test row points at.
     *
     * @param IpAddress|null $address the address
     *
     * @return int the address's ID
     */
    private static function addressIdOf(?IpAddress $address): int
    {
        self::assertNotNull($address);

        return (int) $address->getId();
    }

    /**
     * Tells whether ip_addresses holds a row with this ID.
     *
     * @param int $id the ID to look for
     *
     * @return bool true when the row exists
     */
    private function addressExists(int $id): bool
    {
        return false !== $this->em->getConnection()->fetchOne('SELECT id FROM '.MAUTIC_TABLE_PREFIX.'ip_addresses WHERE id = :id', ['id' => $id]);
    }

    /**
     * Lists every ID in ip_addresses.
     *
     * @return list<int> the IDs in order
     */
    private function addressIds(): array
    {
        return DatabaseValue::toIntList($this->em->getConnection()->fetchFirstColumn('SELECT id FROM '.MAUTIC_TABLE_PREFIX.'ip_addresses ORDER BY id'));
    }

    /**
     * Lists every ID in the archive table of ip_addresses.
     *
     * @return list<int> the IDs in order
     */
    private function archivedAddressIds(): array
    {
        return DatabaseValue::toIntList($this->em->getConnection()->fetchFirstColumn('SELECT id FROM '.MAUTIC_TABLE_PREFIX.EventLogCleanup::ARCHIVE_PREFIX.'ip_addresses ORDER BY id'));
    }

    /**
     * Creates the archive table of a Mautic table with the same columns and no index, as an older version of the plugin could leave it.
     *
     * @param string $table the Mautic table, without the prefix
     *
     * @return void
     */
    private function createUnindexedArchive(string $table): void
    {
        $this->em->getConnection()->executeStatement('CREATE TABLE '.self::archiveTableOf($table).' SELECT * FROM '.MAUTIC_TABLE_PREFIX.$table.' LIMIT 0');
    }

    /**
     * Counts the indexes named housekeeping_ip_id on the archive table of a Mautic table, one row per column of the index.
     *
     * @param string $table the Mautic table, without the prefix
     *
     * @return int 1 when the archive table has the index, otherwise 0
     */
    private function archiveIndexCount(string $table): int
    {
        return DatabaseValue::toInt($this->em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND INDEX_NAME = 'housekeeping_ip_id'",
            ['table' => self::archiveTableOf($table)]
        ));
    }

    /**
     * Returns the name of the archive table of a Mautic table.
     *
     * @param string $table the Mautic table, without the prefix
     *
     * @return string the archive table, with the prefix
     */
    private static function archiveTableOf(string $table): string
    {
        return MAUTIC_TABLE_PREFIX.EventLogCleanup::ARCHIVE_PREFIX.$table;
    }

    /**
     * Returns the statement the command gives to add the index on the address column of the archive table of a Mautic table.
     *
     * @param string $table the Mautic table, without the prefix
     *
     * @return string the statement
     */
    private static function archiveIndexStatementOf(string $table): string
    {
        return 'ALTER TABLE `'.self::archiveTableOf($table).'` ADD INDEX `housekeeping_ip_id` (`ip_id`), ALGORITHM=INPLACE, LOCK=NONE';
    }

    /**
     * Drops the archive tables these tests can create.
     *
     * @return void
     */
    private function dropArchiveTables(): void
    {
        foreach (['page_hits', 'email_stats', 'email_stats_devices', 'email_stat_replies', 'ip_addresses'] as $table) {
            $this->em->getConnection()->executeStatement('DROP TABLE IF EXISTS '.MAUTIC_TABLE_PREFIX.EventLogCleanup::ARCHIVE_PREFIX.$table);
        }
    }
}
