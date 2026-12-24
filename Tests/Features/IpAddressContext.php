<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Features;

use Codeception\Attribute\Given;
use Codeception\Attribute\Then;
use Mautic\CoreBundle\Entity\IpAddress;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use PHPUnit\Framework\Assert;

final class IpAddressContext
{
    /**
     * Keeps the records of the scenario.
     *
     * @param ScenarioRecords $records the records of the scenario
     */
    public function __construct(
        private readonly ScenarioRecords $records,
    ) {
    }

    /**
     * Saves IP addresses with these IDs that no table uses.
     *
     * @param string $ids the IDs, separated by commas
     *
     * @return void
     */
    #[Given('unused IP addresses with the IDs :ids')]
    public function createUnusedAddresses(string $ids): void
    {
        foreach (array_map('intval', explode(',', $ids)) as $id) {
            $this->records->fixtures()->createIpAddressWithId($id, '192.0.2.'.($id % 250 + 1));
        }
    }

    /**
     * Saves an IP address with this ID and links it to the contact.
     *
     * @param string $contact the contact's name in the scenario
     * @param string $id      the address's ID
     *
     * @return void
     */
    #[Given(':contact used the IP address with the ID :id')]
    public function linkAddressToContact(string $contact, string $id): void
    {
        $this->records->fixtures()->createIpAddressWithId((int) $id);
        $address = $this->records->entityManager()->find(IpAddress::class, (int) $id);
        Assert::assertInstanceOf(IpAddress::class, $address);
        $this->records->fixtures()->addIpAddressToContact($this->records->contact($contact), $address);
    }

    /**
     * Checks that the IP address with this ID is still saved.
     *
     * @param string $id the address's ID
     *
     * @return void
     */
    #[Then('the IP address with the ID :id is kept')]
    public function checkAddressKept(string $id): void
    {
        Assert::assertSame(1, $this->addressRowCount($id), 'The IP address '.$id.' was deleted.');
    }

    /**
     * Checks that the IP address with this ID is no longer saved.
     *
     * @param string $id the address's ID
     *
     * @return void
     */
    #[Then('the IP address with the ID :id is deleted')]
    public function checkAddressDeleted(string $id): void
    {
        Assert::assertSame(0, $this->addressRowCount($id), 'The IP address '.$id.' was kept.');
    }

    /**
     * Creates the archive table of a Mautic table with the same columns and no index, as an older version of the plugin could leave it.
     *
     * @param string $table the Mautic table name without prefix
     *
     * @return void
     */
    #[Given('an archive of :table with no index on its address column')]
    public function createUnindexedArchive(string $table): void
    {
        $this->records->connection()->executeStatement('CREATE TABLE '.$this->archiveTableOf($table).' SELECT * FROM '.$this->records->table($table).' LIMIT 0');
    }

    /**
     * Checks that the archive table of a Mautic table has the index on its address column.
     *
     * @param string $table the Mautic table name without prefix
     *
     * @return void
     */
    #[Then('the archive of :table has an index on its address column')]
    public function checkArchiveIndexed(string $table): void
    {
        Assert::assertSame(1, $this->archiveIndexCount($table), 'The table '.$this->archiveTableOf($table).' has no index on ip_id.');
    }

    /**
     * Checks that the archive table of a Mautic table exists and has no index on its address column.
     *
     * @param string $table the Mautic table name without prefix
     *
     * @return void
     */
    #[Then('the archive of :table has no index on its address column')]
    public function checkArchiveNotIndexed(string $table): void
    {
        $archiveTable = $this->archiveTableOf($table);
        Assert::assertTrue($this->records->hasTable($archiveTable), 'The table '.$archiveTable.' does not exist.');
        Assert::assertSame(0, $this->archiveIndexCount($table), 'The table '.$archiveTable.' has an index on ip_id.');
    }

    /**
     * Checks that the command's output gives the statement that adds the index on the address column of the archive table of a Mautic table.
     *
     * @param string $table the Mautic table name without prefix
     *
     * @return void
     */
    #[Then('the output gives the statement that indexes the archive of :table')]
    public function checkOutputGivesIndexStatement(string $table): void
    {
        Assert::assertStringContainsString('ALTER TABLE `'.$this->archiveTableOf($table).'` ADD INDEX `housekeeping_ip_id` (`ip_id`), ALGORITHM=INPLACE, LOCK=NONE', $this->records->output);
    }

    /**
     * Counts the ip_addresses rows with this ID.
     *
     * @param string $id the address's ID
     *
     * @return int 1 when the address is saved, otherwise 0
     */
    private function addressRowCount(string $id): int
    {
        return $this->records->countOf(
            'SELECT COUNT(*) FROM '.$this->records->table('ip_addresses').' WHERE id = ?',
            [(int) $id],
        );
    }

    /**
     * Counts the index named housekeeping_ip_id on the archive table of a Mautic table, one row per column of the index.
     *
     * @param string $table the Mautic table name without prefix
     *
     * @return int 1 when the archive table has the index, otherwise 0
     */
    private function archiveIndexCount(string $table): int
    {
        return $this->records->countOf(
            "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = 'housekeeping_ip_id'",
            [$this->archiveTableOf($table)],
        );
    }

    /**
     * Returns the name of the archive table of a Mautic table, with the test prefix.
     *
     * @param string $table the Mautic table name without prefix
     *
     * @return string the archive table name
     */
    private function archiveTableOf(string $table): string
    {
        return $this->records->table(EventLogCleanup::ARCHIVE_PREFIX.$table);
    }
}
