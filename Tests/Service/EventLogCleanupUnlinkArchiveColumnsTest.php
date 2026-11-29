<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupUnlinkArchiveColumnsTest extends TestCase
{
    use ScriptedConnection;

    private const COLUMNS_SQL   = "SELECT CONCAT_WS(' ', COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, CHARACTER_SET_NAME, COLLATION_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table ORDER BY ORDINAL_POSITION";
    private const NAME_TYPES    = ['table' => \PDO::PARAM_STR];
    private const ARCHIVE_TABLE = 'prefix_table_housekeeping_archive_email_list_xref';
    private const LINKS_TABLE   = 'prefix_table_email_list_xref';

    /**
     * Rejects an archive table for the removed segment links whose columns no longer match email_list_xref, before any batch begins.
     *
     * @dataProvider changedColumnsProvider
     *
     * @param list<string> $archiveColumns the columns of the archive table
     * @param list<string> $sourceColumns  the columns of email_list_xref
     *
     * @return void
     */
    #[DataProvider('changedColumnsProvider')]
    public function testRejectsAnArchiveTableWhoseColumnsNoLongerMatch(array $archiveColumns, array $sourceColumns): void
    {
        $connection = $this->scriptedConnection([
            ['query', 'CREATE TABLE IF NOT EXISTS '.self::ARCHIVE_TABLE.' SELECT * FROM '.self::LINKS_TABLE.' LIMIT 0', [], [], null],
            ['query', self::COLUMNS_SQL, ['table' => self::ARCHIVE_TABLE], self::NAME_TYPES, $archiveColumns],
            ['query', self::COLUMNS_SQL, ['table' => self::LINKS_TABLE], self::NAME_TYPES, $sourceColumns],
        ], 0, 0, 0);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->setUnlinkSegments(true);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/\A'.preg_quote('Cannot keep the removed segment links in '.self::ARCHIVE_TABLE.', because its columns no longer match '.self::LINKS_TABLE.'. Rename or drop it, and the next run makes a new one.', '/').'\z/');

        $cleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::EMAIL_STATS => true], $this->scriptedOutput(false), null, 2);
    }

    /**
     * Returns archive tables whose columns differ from email_list_xref, each with the columns of both tables.
     *
     * @return \Generator<string, array{list<string>, list<string>}> the columns of the archive table, then those of email_list_xref
     */
    public static function changedColumnsProvider(): \Generator
    {
        yield 'a column added to email_list_xref since' => [['email_id int unsigned NO', 'leadlist_id int unsigned NO'], ['email_id int unsigned NO', 'leadlist_id int unsigned NO', 'date_added datetime YES']];
        yield 'a column dropped from email_list_xref since' => [['email_id int unsigned NO', 'leadlist_id int unsigned NO', 'date_added datetime YES'], ['email_id int unsigned NO', 'leadlist_id int unsigned NO']];
        yield 'a column whose type changed' => [['email_id int NO', 'leadlist_id int unsigned NO'], ['email_id int unsigned NO', 'leadlist_id int unsigned NO']];
        yield 'a column whose nullability changed' => [['email_id int unsigned YES', 'leadlist_id int unsigned NO'], ['email_id int unsigned NO', 'leadlist_id int unsigned NO']];
        yield 'the same columns in another order' => [['leadlist_id int unsigned NO', 'email_id int unsigned NO'], ['email_id int unsigned NO', 'leadlist_id int unsigned NO']];
    }
}
