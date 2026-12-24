<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupArchiveIndexTest extends TestCase
{
    use ScriptedConnection;

    private const HITS                     = 'prefix_table_page_hits WHERE date_hit < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';
    private const RANGE_HITS               = 'SELECT MIN(id), MAX(id) FROM prefix_table_page_hits';
    private const SELECT_HITS              = 'SELECT prefix_table_page_hits.id FROM '.self::HITS.' AND prefix_table_page_hits.id > :lastId ORDER BY prefix_table_page_hits.id LIMIT 2';
    private const KEYS_SQL                 = 'SELECT k.TABLE_NAME AS child_table, k.COLUMN_NAME AS child_column, k.REFERENCED_COLUMN_NAME AS referenced_column, r.DELETE_RULE AS delete_rule, k.CONSTRAINT_SCHEMA = DATABASE() AS same_schema FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :table ORDER BY k.TABLE_NAME, k.COLUMN_NAME';
    private const COLUMNS_SQL              = "SELECT CONCAT_WS(' ', COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, CHARACTER_SET_NAME, COLLATION_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table ORDER BY ORDINAL_POSITION";
    private const IP_COLUMNS_SQL           = 'SELECT DISTINCT k.COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE k WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = :table AND k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :addresses ORDER BY k.COLUMN_NAME';
    private const NAME_TYPES               = ['table' => \PDO::PARAM_STR];
    private const LIST_TYPES               = ['daysOld' => \PDO::PARAM_INT, 'lastId' => \PDO::PARAM_INT];
    private const NOTHING_ARCHIVED_MESSAGE = '0 page_hits rows have been deleted. Every deleted or changed row was copied to a housekeeping_archive_ table first.';

    /**
     * Defines an index on each column whose foreign key points at ip_addresses in the statement that creates each archive table, the cascade child's first.
     * One statement decides both, so a run never changes an archive table that another run created a moment before.
     *
     * @return void
     */
    public function testIndexesTheAddressColumnsInTheStatementThatCreatesEachArchiveTable(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::RANGE_HITS, [], [], [null, null]],
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_page_hits'], self::NAME_TYPES, [
                ['child_table' => 'prefix_table_hit_notes', 'child_column' => 'hit_id', 'referenced_column' => 'id', 'delete_rule' => 'CASCADE', 'same_schema' => '1'],
            ]],
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_hit_notes'], self::NAME_TYPES, []],
            ...self::archiveCreationCalls('hit_notes', ['ip_id'], ' (INDEX `housekeeping_ip_id` (`ip_id`))'),
            ...self::archiveCreationCalls('page_hits', ['ip_id', 'proxy_ip_id'], ' (INDEX `housekeeping_ip_id` (`ip_id`), INDEX `housekeeping_proxy_ip_id` (`proxy_ip_id`))'),
            ['query', self::SELECT_HITS, ['daysOld' => 4, 'lastId' => 0], self::LIST_TYPES, []],
        ], 0, 0, 0);

        $this->assertSame(
            self::NOTHING_ARCHIVED_MESSAGE,
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false), null, 2, null, true)
        );
    }

    /**
     * Quotes the index and column names, so a reserved word, a dash or a backtick in a column name is valid.
     *
     * @return void
     */
    public function testQuotesTheNamesOfAnArchiveIndexAndItsColumn(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::RANGE_HITS, [], [], [null, null]],
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_page_hits'], self::NAME_TYPES, []],
            ...self::archiveCreationCalls(
                'page_hits',
                ['key', 'odd`ip', 'visitor-ip'],
                ' (INDEX `housekeeping_key` (`key`), INDEX `housekeeping_odd``ip` (`odd``ip`), INDEX `housekeeping_visitor-ip` (`visitor-ip`))'
            ),
            ['query', self::SELECT_HITS, ['daysOld' => 4, 'lastId' => 0], self::LIST_TYPES, []],
        ], 0, 0, 0);

        $this->assertSame(
            self::NOTHING_ARCHIVED_MESSAGE,
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false), null, 2, null, true)
        );
    }

    /**
     * Shortens an index name only above the 64 characters MySQL allows, and ends it with a hash of its column,
     * so two address columns whose names begin with the same 51 characters get two index names.
     *
     * @return void
     */
    public function testGivesColumnsWithTheSameLongBeginningDistinctIndexNames(): void
    {
        $longestWholeColumn = str_repeat("\u{E9}", 51);
        $firstLongColumn    = $longestWholeColumn.'a';
        $secondLongColumn   = $longestWholeColumn."\u{E9}";
        $shortenedBeginning = 'housekeeping_'.str_repeat("\u{E9}", 42);
        $connection         = $this->scriptedConnection([
            ['query', self::RANGE_HITS, [], [], [null, null]],
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_page_hits'], self::NAME_TYPES, []],
            ...self::archiveCreationCalls(
                'page_hits',
                [$longestWholeColumn, $firstLongColumn, $secondLongColumn],
                ' (INDEX `housekeeping_'.$longestWholeColumn.'` (`'.$longestWholeColumn.'`), INDEX `'.$shortenedBeginning.'_fc8d1db3` (`'.$firstLongColumn.'`), INDEX `'.$shortenedBeginning.'_b3ad4581` (`'.$secondLongColumn.'`))'
            ),
            ['query', self::SELECT_HITS, ['daysOld' => 4, 'lastId' => 0], self::LIST_TYPES, []],
        ], 0, 0, 0);

        $this->assertSame(
            self::NOTHING_ARCHIVED_MESSAGE,
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false), null, 2, null, true)
        );
    }

    /**
     * Returns the calls that read the address columns of a table, create its archive table with their indexes, and compare its columns with its source.
     *
     * @param string       $table            the source table, without the prefix
     * @param list<string> $addressColumns   the columns the read finds
     * @param string       $indexDefinitions the index definitions in the statement that creates the archive table, with a space before them
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private static function archiveCreationCalls(string $table, array $addressColumns, string $indexDefinitions): array
    {
        return [
            ['query', self::IP_COLUMNS_SQL, ['table' => 'prefix_table_'.$table, 'addresses' => 'prefix_table_ip_addresses'], self::NAME_TYPES + ['addresses' => \PDO::PARAM_STR], $addressColumns],
            ['query', 'CREATE TABLE IF NOT EXISTS prefix_table_housekeeping_archive_'.$table.$indexDefinitions.' SELECT * FROM prefix_table_'.$table.' LIMIT 0', [], [], null],
            ['query', self::COLUMNS_SQL, ['table' => 'prefix_table_housekeeping_archive_'.$table], self::NAME_TYPES, ['id', 'ip_id']],
            ['query', self::COLUMNS_SQL, ['table' => 'prefix_table_'.$table], self::NAME_TYPES, ['id', 'ip_id']],
        ];
    }
}
