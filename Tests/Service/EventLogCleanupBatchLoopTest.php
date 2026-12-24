<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupBatchLoopTest extends TestCase
{
    use ScriptedConnection;

    private const HITS        = 'prefix_table_page_hits WHERE date_hit < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';
    private const RANGE_HITS  = 'SELECT MIN(id), MAX(id) FROM prefix_table_page_hits';
    private const PROBE_HITS  = 'SELECT date_hit >= DATE_SUB(NOW(),INTERVAL :daysOld DAY) FROM prefix_table_page_hits WHERE id >= :probeId ORDER BY id LIMIT 1';
    private const KEYS_SQL    = 'SELECT k.TABLE_NAME AS child_table, k.COLUMN_NAME AS child_column, k.REFERENCED_COLUMN_NAME AS referenced_column, r.DELETE_RULE AS delete_rule, k.CONSTRAINT_SCHEMA = DATABASE() AS same_schema FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :table ORDER BY k.TABLE_NAME, k.COLUMN_NAME';
    private const COLUMNS_SQL = "SELECT CONCAT_WS(' ', COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, CHARACTER_SET_NAME, COLLATION_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table ORDER BY ORDINAL_POSITION";
    private const IP_COLUMNS  = 'SELECT DISTINCT k.COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE k WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = :table AND k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :addresses ORDER BY k.COLUMN_NAME';
    private const CREATE      = 'CREATE TABLE IF NOT EXISTS prefix_table_housekeeping_archive_page_hits SELECT * FROM prefix_table_page_hits LIMIT 0';
    private const DELETE      = 'DELETE LOW_PRIORITY prefix_table_page_hits FROM '.self::HITS.' AND prefix_table_page_hits.id BETWEEN :fromId AND :toId';
    private const MATCH       = 'SELECT prefix_table_page_hits.id FROM '.self::HITS.' AND prefix_table_page_hits.id BETWEEN :fromId AND :toId ORDER BY prefix_table_page_hits.id FOR UPDATE';
    private const PROBE_TYPES = ['daysOld' => \PDO::PARAM_INT, 'probeId' => \PDO::PARAM_INT];
    private const LIST_TYPES  = ['daysOld' => \PDO::PARAM_INT, 'lastId' => \PDO::PARAM_INT];
    private const RANGE_TYPES = ['daysOld' => \PDO::PARAM_INT, 'fromId' => \PDO::PARAM_INT, 'toId' => \PDO::PARAM_INT];
    private const NAME_TYPES  = ['table' => \PDO::PARAM_STR];

    /**
     * Searches for the first newer row before it creates the archive tables, and prints the select and the write before the first select.
     *
     * @return void
     */
    public function testProbesBeforeTheArchiveAndPrintsBeforeTheFirstSelect(): void
    {
        $select     = self::selectSql(' AND prefix_table_page_hits.id < 1').'2';
        $connection = $this->scriptedConnection([
            ['query', self::RANGE_HITS, [], [], ['1', '2']],
            ['query', self::PROBE_HITS, ['daysOld' => 4, 'probeId' => 1], self::PROBE_TYPES, '1'],
            ['query', self::PROBE_HITS, ['daysOld' => 4, 'probeId' => 1], self::PROBE_TYPES, '1'],
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_page_hits'], self::NAME_TYPES, []],
            ['query', self::IP_COLUMNS, ['table' => 'prefix_table_page_hits', 'addresses' => 'prefix_table_ip_addresses'], ['table' => \PDO::PARAM_STR, 'addresses' => \PDO::PARAM_STR], []],
            ['query', self::CREATE, [], [], null],
            ['query', self::COLUMNS_SQL, ['table' => 'prefix_table_housekeeping_archive_page_hits'], self::NAME_TYPES, ['id']],
            ['query', self::COLUMNS_SQL, ['table' => 'prefix_table_page_hits'], self::NAME_TYPES, ['id']],
            ['query', $select, ['daysOld' => 4, 'lastId' => 0], self::LIST_TYPES, []],
        ], 0, 0, 0);

        $this->assertSame(
            '0 page_hits rows have been deleted. Every deleted or changed row was copied to a housekeeping_archive_ table first.',
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(true), null, 2, null, true)
        );
        $this->assertSame([
            'query: '.self::RANGE_HITS,
            'query: '.self::PROBE_HITS,
            'query: '.self::PROBE_HITS,
            'query: '.self::KEYS_SQL,
            'query: '.self::IP_COLUMNS,
            'query: '.self::CREATE,
            'query: '.self::COLUMNS_SQL,
            'query: '.self::COLUMNS_SQL,
            'line: '.$select,
            'line: '.self::DELETE,
            'query: '.$select,
        ], $this->events);
    }

    /**
     * Selects no more rows than the row limit has left, while the verbose line shows the batch size.
     *
     * @return void
     */
    public function testShrinksTheSelectToTheRowsLeftUnderALimit(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::RANGE_HITS, [], [], [null, null]],
            ['query', self::selectSql().'2', ['daysOld' => 4, 'lastId' => 0], self::LIST_TYPES, ['10', '11']],
            ['query', self::MATCH, ['daysOld' => 4, 'fromId' => 10, 'toId' => 11], self::RANGE_TYPES, ['10', '11']],
            ['query', self::DELETE, ['daysOld' => 4, 'fromId' => 10, 'toId' => 11], self::RANGE_TYPES, 2],
            ['query', self::selectSql().'1', ['daysOld' => 4, 'lastId' => 11], self::LIST_TYPES, ['12']],
            ['query', self::MATCH, ['daysOld' => 4, 'fromId' => 12, 'toId' => 12], self::RANGE_TYPES, ['12']],
            ['query', self::DELETE, ['daysOld' => 4, 'fromId' => 12, 'toId' => 12], self::RANGE_TYPES, 1],
        ], 2, 2, 0);

        $this->assertSame(
            '3 page_hits rows have been deleted. Stopped at the limit of 3 rows for this run. Any rows left wait for the next run.',
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(true), null, 2, 3)
        );
        $this->assertContains('line: '.self::selectSql().'2', $this->events);
    }

    /**
     * Starts the next select after the end of the selected window, even when the last row of the window stopped matching.
     *
     * @return void
     */
    public function testStartsTheNextSelectAfterTheSelectedWindow(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::RANGE_HITS, [], [], [null, null]],
            ['query', self::selectSql().'2', ['daysOld' => 4, 'lastId' => 0], self::LIST_TYPES, ['10', '20']],
            ['query', self::MATCH, ['daysOld' => 4, 'fromId' => 10, 'toId' => 20], self::RANGE_TYPES, ['10', '15']],
            ['query', self::DELETE, ['daysOld' => 4, 'fromId' => 10, 'toId' => 20], self::RANGE_TYPES, 2],
            ['query', self::selectSql().'2', ['daysOld' => 4, 'lastId' => 20], self::LIST_TYPES, []],
        ], 1, 1, 0);

        $this->assertSame(
            '2 page_hits rows have been deleted.',
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false), null, 2)
        );
    }

    /**
     * Stops between the windows of one select once the row limit is reached.
     *
     * @return void
     */
    public function testStopsBetweenWindowsAtTheRowLimit(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::RANGE_HITS, [], [], [null, null]],
            ['query', self::selectSql().'3', ['daysOld' => 4, 'lastId' => 0], self::LIST_TYPES, ['10', '20', '60010']],
            ['query', self::MATCH, ['daysOld' => 4, 'fromId' => 10, 'toId' => 20], self::RANGE_TYPES, ['10', '15', '20']],
            ['query', self::DELETE, ['daysOld' => 4, 'fromId' => 10, 'toId' => 20], self::RANGE_TYPES, 3],
        ], 1, 1, 0);

        $this->assertSame(
            '3 page_hits rows have been deleted. Stopped at the limit of 3 rows for this run. Any rows left wait for the next run.',
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false), null, 3, 3)
        );
    }

    /**
     * Returns the select of the page_hits batches, up to its LIMIT keyword.
     *
     * @param string $bound the bound where the newer rows begin, or nothing
     *
     * @return string the select without its limit
     */
    private static function selectSql(string $bound = ''): string
    {
        return 'SELECT prefix_table_page_hits.id FROM '.self::HITS.' AND prefix_table_page_hits.id > :lastId'.$bound.' ORDER BY prefix_table_page_hits.id LIMIT ';
    }
}
