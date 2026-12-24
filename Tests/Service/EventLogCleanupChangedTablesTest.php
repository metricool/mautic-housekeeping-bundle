<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use Doctrine\DBAL\ArrayParameterType;
use MauticPlugin\HousekeepingBundle\Integration\Config;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class EventLogCleanupChangedTablesTest extends TestCase
{
    use ScriptedConnection;

    private const DAYS          = ['daysOld' => \PDO::PARAM_INT];
    private const RANGE_TYPES   = ['daysOld' => \PDO::PARAM_INT, 'fromId' => \PDO::PARAM_INT, 'toId' => \PDO::PARAM_INT];
    private const BATCH_TYPES   = ['batchIds' => ArrayParameterType::INTEGER];
    private const HITS          = 'prefix_table_page_hits WHERE date_hit < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';
    private const DEVICES       = 'prefix_table_email_stats_devices WHERE prefix_table_email_stats_devices.date_opened < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';
    private const STATS         = 'prefix_table_email_stats LEFT JOIN prefix_table_emails ON prefix_table_email_stats.email_id = prefix_table_emails.id WHERE (prefix_table_emails.is_published = 0 OR prefix_table_emails.publish_down < DATE_SUB(NOW(),INTERVAL :daysOld DAY) OR prefix_table_email_stats.email_id IS NULL) AND prefix_table_email_stats.date_sent < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';
    private const KEYS_SQL      = 'SELECT k.TABLE_NAME AS child_table, k.COLUMN_NAME AS child_column, k.REFERENCED_COLUMN_NAME AS referenced_column, r.DELETE_RULE AS delete_rule, k.CONSTRAINT_SCHEMA = DATABASE() AS same_schema FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :table ORDER BY k.TABLE_NAME, k.COLUMN_NAME';
    private const LEAD_EVENTS   = 'DELETE LOW_PRIORITY prefix_table_lead_event_log FROM prefix_table_lead_event_log WHERE date_added < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';
    private const PAGE_HITS     = 'DELETE LOW_PRIORITY prefix_table_page_hits FROM prefix_table_page_hits WHERE date_hit < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';
    private const TOKENS        = 'UPDATE LOW_PRIORITY prefix_table_email_stats SET tokens = NULL WHERE date_sent < DATE_SUB(NOW(),INTERVAL :daysOld DAY) AND tokens IS NOT NULL';
    private const COUNT_HITS    = 'SELECT COUNT(1) as cnt FROM prefix_table_page_hits WHERE date_hit < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';
    private const BATCH_HITS    = 'prefix_table_page_hits WHERE prefix_table_page_hits.id IN (:batchIds)';
    private const OPTIMIZE      = 'OPTIMIZE TABLE `prefix_table_leads`, `prefix_table_page_hits`';
    private const OPTIMIZE_HITS = 'OPTIMIZE TABLE `prefix_table_page_hits`';

    /**
     * Lists the table of each operation that deleted rows, and leaves out an operation that deleted none.
     *
     * @return void
     */
    public function testListsTheTablesWhoseRowsTheRunDeleted(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::LEAD_EVENTS, ['daysOld' => 4], self::DAYS, 0],
            ['query', self::PAGE_HITS, ['daysOld' => 4], self::DAYS, 3],
        ], 1, 1, 0);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::LEAD_EVENTS => true, EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false));

        $this->assertSame(['prefix_table_page_hits'], $cleanup->changedTables());
    }

    /**
     * Lists email_stats for the tokens cleanup, whose rows it changes in that table.
     *
     * @return void
     */
    public function testListsEmailStatsForTheTokens(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::TOKENS, ['daysOld' => 4], self::DAYS, 2],
        ], 1, 1, 0);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::EMAIL_STATS_TOKENS => true], $this->scriptedOutput(false));

        $this->assertSame(['prefix_table_email_stats'], $cleanup->changedTables());
    }

    /**
     * Lists no table after a dry run, also when an earlier run of the same cleanup changed one.
     *
     * @return void
     */
    public function testListsNoTableAfterADryRun(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::PAGE_HITS, ['daysOld' => 4], self::DAYS, 3],
            ['query', self::COUNT_HITS, ['daysOld' => 4], self::DAYS, 3],
        ], 2, 2, 0);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false));
        $cleanup->deleteEventLogEntries(4, null, true, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false));

        $this->assertSame([], $cleanup->changedTables());
    }

    /**
     * Lists no table after a run with the plugin off, also when an earlier run of the same cleanup changed one.
     *
     * @return void
     */
    public function testListsNoTableAfterARunWithThePluginOff(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::PAGE_HITS, ['daysOld' => 4], self::DAYS, 3],
        ], 1, 1, 0);

        $config = $this->createStub(Config::class);
        $config->method('isPublished')->willReturnOnConsecutiveCalls(true, false);

        $cleanup = new EventLogCleanup($connection, 'prefix_table_', $config, $this->createStub(LoggerInterface::class));
        $cleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false));
        $cleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false));

        $this->assertSame([], $cleanup->changedTables());
    }

    /**
     * Counts, with cascade counting on, the rows each cascading child table loses with a batch, adds the counts of one table's keys, and lists only a table that lost rows.
     * A child whose key sets NULL is not counted.
     *
     * @return void
     */
    public function testListsTheTablesACountedBatchCascadeReached(): void
    {
        $range      = ['daysOld' => 4, 'fromId' => 3, 'toId' => 3];
        $batchIds   = ['batchIds' => [3]];
        $connection = $this->scriptedConnection([
            ['query', 'SELECT MIN(id), MAX(id) FROM prefix_table_page_hits', [], [], [null, null]],
            self::pageHitKeys(),
            self::keysOf('hit_details', []),
            self::keysOf('hit_details', []),
            self::keysOf('hit_tags', []),
            ['query', 'SELECT prefix_table_page_hits.id FROM '.self::HITS.' AND prefix_table_page_hits.id > :lastId ORDER BY prefix_table_page_hits.id LIMIT 2', ['daysOld' => 4, 'lastId' => 0], self::DAYS + ['lastId' => \PDO::PARAM_INT], ['3']],
            ['query', 'SELECT prefix_table_page_hits.id FROM '.self::HITS.' AND prefix_table_page_hits.id BETWEEN :fromId AND :toId ORDER BY prefix_table_page_hits.id FOR UPDATE', $range, self::RANGE_TYPES, ['3']],
            ['query', 'SELECT COUNT(*) FROM prefix_table_hit_details WHERE prefix_table_hit_details.hit_id IN (SELECT prefix_table_page_hits.id FROM '.self::BATCH_HITS.')', $batchIds, self::BATCH_TYPES, '1'],
            ['query', 'SELECT COUNT(*) FROM prefix_table_hit_details WHERE prefix_table_hit_details.parent_hit_id IN (SELECT prefix_table_page_hits.id FROM '.self::BATCH_HITS.')', $batchIds, self::BATCH_TYPES, '0'],
            ['query', 'SELECT COUNT(*) FROM prefix_table_hit_tags WHERE prefix_table_hit_tags.hit_id IN (SELECT prefix_table_page_hits.id FROM '.self::BATCH_HITS.')', $batchIds, self::BATCH_TYPES, '0'],
            ['query', 'DELETE LOW_PRIORITY prefix_table_page_hits FROM '.self::HITS.' AND prefix_table_page_hits.id BETWEEN :fromId AND :toId', $range, self::RANGE_TYPES, 1],
        ], 1, 1, 0);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->setCascadeCounting(true);
        $cleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false), null, 2);

        $this->assertSame(['prefix_table_page_hits', 'prefix_table_hit_details'], $cleanup->changedTables());
    }

    /**
     * Counts, with cascade counting on and no batch size, the rows each cascading child table loses with the single delete, before the delete.
     *
     * @return void
     */
    public function testListsTheTablesACountedCascadeReachedInARunWithoutBatches(): void
    {
        $connection = $this->scriptedConnection([
            self::pageHitKeys(),
            self::keysOf('hit_details', []),
            self::keysOf('hit_details', []),
            self::keysOf('hit_tags', []),
            ['query', 'SELECT COUNT(*) FROM prefix_table_hit_details WHERE prefix_table_hit_details.hit_id IN (SELECT prefix_table_page_hits.id FROM '.self::HITS.')', ['daysOld' => 4], self::DAYS, '1'],
            ['query', 'SELECT COUNT(*) FROM prefix_table_hit_details WHERE prefix_table_hit_details.parent_hit_id IN (SELECT prefix_table_page_hits.id FROM '.self::HITS.')', ['daysOld' => 4], self::DAYS, '0'],
            ['query', 'SELECT COUNT(*) FROM prefix_table_hit_tags WHERE prefix_table_hit_tags.hit_id IN (SELECT prefix_table_page_hits.id FROM '.self::HITS.')', ['daysOld' => 4], self::DAYS, '2'],
            ['query', self::PAGE_HITS, ['daysOld' => 4], self::DAYS, 3],
        ], 1, 1, 0);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->setCascadeCounting(true);
        $cleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false));

        $this->assertSame(['prefix_table_page_hits', 'prefix_table_hit_details', 'prefix_table_hit_tags'], $cleanup->changedTables());
    }

    /**
     * Counts the rows a cascade removes one level further down through the column its key points at, and counts nothing below a table that lost no rows.
     *
     * @return void
     */
    public function testCountsTheCascadeBelowATableThatLostRows(): void
    {
        $details    = 'prefix_table_hit_details WHERE prefix_table_hit_details.hit_id IN (SELECT prefix_table_page_hits.id FROM '.self::HITS.')';
        $connection = $this->scriptedConnection([
            self::keysOf('page_hits', [self::keyOf('hit_details', 'hit_id', 'CASCADE'), self::keyOf('hit_tags', 'hit_id', 'CASCADE')]),
            self::keysOf('hit_details', [self::keyOf('detail_notes', 'detail_code', 'CASCADE', 'code')]),
            self::keysOf('detail_notes', []),
            self::keysOf('hit_tags', [self::keyOf('tag_notes', 'tag_id', 'CASCADE')]),
            self::keysOf('tag_notes', []),
            ['query', 'SELECT COUNT(*) FROM '.$details, ['daysOld' => 4], self::DAYS, '2'],
            ['query', 'SELECT COUNT(*) FROM prefix_table_detail_notes WHERE prefix_table_detail_notes.detail_code IN (SELECT prefix_table_hit_details.code FROM '.$details.')', ['daysOld' => 4], self::DAYS, '3'],
            ['query', 'SELECT COUNT(*) FROM prefix_table_hit_tags WHERE prefix_table_hit_tags.hit_id IN (SELECT prefix_table_page_hits.id FROM '.self::HITS.')', ['daysOld' => 4], self::DAYS, '0'],
            ['query', self::PAGE_HITS, ['daysOld' => 4], self::DAYS, 3],
        ], 1, 1, 0);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->setCascadeCounting(true);
        $cleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false));

        $this->assertSame(['prefix_table_page_hits', 'prefix_table_hit_details', 'prefix_table_detail_notes'], $cleanup->changedTables());
    }

    /**
     * Leaves out a key from a table already on the way down, its own table and a table two levels up included, so a loop of cascading keys ends,
     * and still follows the keys after it.
     *
     * @return void
     */
    public function testLeavesOutAKeyThatLoopsBackUp(): void
    {
        $details    = 'prefix_table_hit_details WHERE prefix_table_hit_details.hit_id IN (SELECT prefix_table_page_hits.id FROM '.self::HITS.')';
        $connection = $this->scriptedConnection([
            self::keysOf('page_hits', [self::keyOf('hit_details', 'hit_id', 'CASCADE')]),
            self::keysOf('hit_details', [
                self::keyOf('detail_notes', 'detail_id', 'CASCADE'),
                self::keyOf('hit_details', 'parent_detail_id', 'CASCADE'),
                self::keyOf('page_hits', 'first_detail_id', 'CASCADE'),
                self::keyOf('visit_notes', 'detail_id', 'CASCADE'),
            ]),
            self::keysOf('detail_notes', [self::keyOf('hit_details', 'last_note_id', 'CASCADE')]),
            self::keysOf('visit_notes', []),
            ['query', 'SELECT COUNT(*) FROM '.$details, ['daysOld' => 4], self::DAYS, '1'],
            ['query', 'SELECT COUNT(*) FROM prefix_table_detail_notes WHERE prefix_table_detail_notes.detail_id IN (SELECT prefix_table_hit_details.id FROM '.$details.')', ['daysOld' => 4], self::DAYS, '1'],
            ['query', 'SELECT COUNT(*) FROM prefix_table_visit_notes WHERE prefix_table_visit_notes.detail_id IN (SELECT prefix_table_hit_details.id FROM '.$details.')', ['daysOld' => 4], self::DAYS, '1'],
            ['query', self::PAGE_HITS, ['daysOld' => 4], self::DAYS, 3],
        ], 1, 1, 0);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->setCascadeCounting(true);
        $cleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false));

        $this->assertSame(['prefix_table_page_hits', 'prefix_table_hit_details', 'prefix_table_detail_notes', 'prefix_table_visit_notes'], $cleanup->changedTables());
    }

    /**
     * Leaves out a key from another database that does not cascade, as the delete removes nothing through it.
     *
     * @return void
     */
    public function testLeavesOutAKeyFromAnotherDatabaseThatDoesNotCascade(): void
    {
        $connection = $this->scriptedConnection([
            self::keysOf('page_hits', [self::keyOf('hit_notes', 'hit_id', 'RESTRICT', 'id', '0'), self::keyOf('hit_tags', 'hit_id', 'CASCADE')]),
            self::keysOf('hit_tags', []),
            ['query', 'SELECT COUNT(*) FROM prefix_table_hit_tags WHERE prefix_table_hit_tags.hit_id IN (SELECT prefix_table_page_hits.id FROM '.self::HITS.')', ['daysOld' => 4], self::DAYS, '1'],
            ['query', self::PAGE_HITS, ['daysOld' => 4], self::DAYS, 3],
        ], 1, 1, 0);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->setCascadeCounting(true);
        $cleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false));

        $this->assertSame(['prefix_table_page_hits', 'prefix_table_hit_tags'], $cleanup->changedTables());
    }

    /**
     * Stops before the delete when a key from another database cascades, as its rows could not be counted here.
     *
     * @return void
     */
    public function testStopsOnACascadeFromAnotherDatabase(): void
    {
        $connection = $this->scriptedConnection([
            self::keysOf('page_hits', [self::keyOf('hit_notes', 'hit_id', 'CASCADE', 'id', '0')]),
        ], 1, 0, 0);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->setCascadeCounting(true);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot work on prefix_table_page_hits, because prefix_table_hit_notes in another database points at it.');

        $cleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false));
    }

    /**
     * Lists email_stats_devices once when the devices cleanup deleted its rows and the email_stats cascade removed more, and keeps the list in order after it.
     *
     * @return void
     */
    public function testListsATableOnceWhenItsRowsWentDirectlyAndThroughACascade(): void
    {
        $connection = $this->scriptedConnection([
            self::keysOf('email_stats_devices', []),
            ['query', 'DELETE LOW_PRIORITY prefix_table_email_stats_devices FROM '.self::DEVICES, ['daysOld' => 4], self::DAYS, 2],
            self::keysOf('email_stats', [self::keyOf('email_stats_devices', 'stat_id', 'CASCADE'), self::keyOf('email_stats_notes', 'stat_id', 'CASCADE')]),
            self::keysOf('email_stats_devices', []),
            self::keysOf('email_stats_notes', []),
            ['query', 'SELECT COUNT(*) FROM prefix_table_email_stats_devices WHERE prefix_table_email_stats_devices.stat_id IN (SELECT prefix_table_email_stats.id FROM '.self::STATS.')', ['daysOld' => 4], self::DAYS, '1'],
            ['query', 'SELECT COUNT(*) FROM prefix_table_email_stats_notes WHERE prefix_table_email_stats_notes.stat_id IN (SELECT prefix_table_email_stats.id FROM '.self::STATS.')', ['daysOld' => 4], self::DAYS, '1'],
            ['statement', 'SET TIMESTAMP = UNIX_TIMESTAMP()', [], [], 0],
            ['statement', 'INSERT IGNORE INTO prefix_table_housekeeping_cleaned_emails (email_id, date_added) SELECT DISTINCT prefix_table_email_stats.email_id, UTC_TIMESTAMP() FROM '.self::STATS.' AND prefix_table_email_stats.email_id IS NOT NULL', ['daysOld' => 4], self::DAYS, 2],
            ['query', 'DELETE LOW_PRIORITY prefix_table_email_stats FROM '.self::STATS, ['daysOld' => 4], self::DAYS, 3],
            ['statement', 'SET TIMESTAMP = DEFAULT', [], [], 0],
        ], 1, 1, 0);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->setCascadeCounting(true);
        $cleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::EMAIL_STATS => true], $this->scriptedOutput(false));

        $this->assertSame(['prefix_table_email_stats', 'prefix_table_email_stats_devices', 'prefix_table_email_stats_notes'], $cleanup->changedTables());
    }

    /**
     * Sends no count and reads no key with cascade counting off, which is the default, so the cascaded tables stay unlisted.
     *
     * @return void
     */
    public function testCountsNoCascadeByDefault(): void
    {
        $connection = $this->scriptedConnection([
            ['query', 'SELECT MIN(id), MAX(id) FROM prefix_table_page_hits', [], [], [null, null]],
            ['query', 'SELECT prefix_table_page_hits.id FROM '.self::HITS.' AND prefix_table_page_hits.id > :lastId ORDER BY prefix_table_page_hits.id LIMIT 2', ['daysOld' => 4, 'lastId' => 0], self::DAYS + ['lastId' => \PDO::PARAM_INT], ['3']],
            ['query', 'SELECT prefix_table_page_hits.id FROM '.self::HITS.' AND prefix_table_page_hits.id BETWEEN :fromId AND :toId ORDER BY prefix_table_page_hits.id FOR UPDATE', ['daysOld' => 4, 'fromId' => 3, 'toId' => 3], self::RANGE_TYPES, ['3']],
            ['query', 'DELETE LOW_PRIORITY prefix_table_page_hits FROM '.self::HITS.' AND prefix_table_page_hits.id BETWEEN :fromId AND :toId', ['daysOld' => 4, 'fromId' => 3, 'toId' => 3], self::RANGE_TYPES, 1],
        ], 1, 1, 0);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false), null, 2);

        $this->assertSame(['prefix_table_page_hits'], $cleanup->changedTables());
    }

    /**
     * Returns the key read of page_hits: hit_details cascades through two columns, hit_tags through one, and hit_refs sets NULL.
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed} the call
     */
    private static function pageHitKeys(): array
    {
        return self::keysOf('page_hits', [
            self::keyOf('hit_details', 'hit_id', 'CASCADE'),
            self::keyOf('hit_details', 'parent_hit_id', 'CASCADE'),
            self::keyOf('hit_refs', 'hit_id', 'SET NULL'),
            self::keyOf('hit_tags', 'hit_id', 'CASCADE'),
        ]);
    }

    /**
     * Returns the read of the foreign keys that point at a table.
     *
     * @param string                      $table the table pointed at, without the prefix
     * @param list<array<string, string>> $keys  the rows of the keys query
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed} the call
     */
    private static function keysOf(string $table, array $keys): array
    {
        return ['query', self::KEYS_SQL, ['table' => 'prefix_table_'.$table], ['table' => \PDO::PARAM_STR], $keys];
    }

    /**
     * Returns one row of the keys query.
     *
     * @param string $table      the table that points, without the prefix
     * @param string $column     its column that points
     * @param string $rule       what a delete does to its rows
     * @param string $referenced the column it points at
     * @param string $sameSchema 1 when the table is in the same database, 0 when not
     *
     * @return array<string, string> the row
     */
    private static function keyOf(string $table, string $column, string $rule, string $referenced = 'id', string $sameSchema = '1'): array
    {
        return ['child_table' => 'prefix_table_'.$table, 'child_column' => $column, 'referenced_column' => $referenced, 'delete_rule' => $rule, 'same_schema' => $sameSchema];
    }

    /**
     * Optimizes the given tables in one statement under the names given, reads its whole answer, and prints the statement when verbose.
     *
     * @return void
     */
    public function testOptimizesTheGivenTablesInOneStatement(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::OPTIMIZE, [], [], []],
        ], 0, 0, 0);

        $this->assertSame(
            'Optimized the 2 tables the run changed: prefix_table_leads, prefix_table_page_hits.',
            $this->cleanupOn($connection)->optimizeTables(['prefix_table_leads', 'prefix_table_page_hits'], $this->scriptedOutput(true))
        );
        $this->assertSame(['line: '.self::OPTIMIZE, 'query: '.self::OPTIMIZE], $this->events);
    }

    /**
     * Names one optimized table in the singular, and prints nothing when not verbose.
     *
     * @return void
     */
    public function testNamesOneOptimizedTable(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::OPTIMIZE_HITS, [], [], []],
        ], 0, 0, 0);

        $this->assertSame(
            'Optimized the table the run changed: prefix_table_page_hits.',
            $this->cleanupOn($connection)->optimizeTables(['prefix_table_page_hits'], $this->scriptedOutput(false))
        );
        $this->assertSame(['query: '.self::OPTIMIZE_HITS], $this->events);
    }

    /**
     * Leaves out a table without this installation's prefix, which a cascade can reach in a shared database, and still optimizes the Mautic table after it.
     *
     * @return void
     */
    public function testDoesNotOptimizeATableWithoutThePrefix(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::OPTIMIZE, [], [], []],
        ], 0, 0, 0);

        $this->assertSame(
            'Optimized the 2 tables the run changed: prefix_table_leads, prefix_table_page_hits.',
            $this->cleanupOn($connection)->optimizeTables(['prefix_table_leads', 'shop_customer_notes', 'prefix_table_page_hits'], $this->scriptedOutput(false))
        );
        $this->assertSame(['query: '.self::OPTIMIZE], $this->events);
    }

    /**
     * Optimizes every table the run changed when Mautic's tables have no prefix.
     *
     * @return void
     */
    public function testOptimizesEveryChangedTableWithoutATablePrefix(): void
    {
        $connection = $this->scriptedConnection([
            ['query', 'OPTIMIZE TABLE `page_hits`', [], [], []],
        ], 0, 0, 0);
        $cleanup = new EventLogCleanup($connection, null, $this->createStub(Config::class), $this->createStub(LoggerInterface::class));

        $this->assertSame('Optimized the table the run changed: page_hits.', $cleanup->optimizeTables(['page_hits'], $this->scriptedOutput(false)));
    }

    /**
     * Says so when the run changed no table, and sends nothing to the database.
     *
     * @return void
     */
    public function testOptimizesNothingWhenTheRunChangedNoTable(): void
    {
        $this->assertSame(
            'The run changed no table, so none was optimized.',
            $this->cleanupOn($this->scriptedConnection([], 0, 0, 0))->optimizeTables([], $this->scriptedOutput(true))
        );
        $this->assertSame([], $this->events);
    }

    /**
     * Logs a failed optimization and throws the error on.
     *
     * @return void
     */
    public function testLogsAFailedOptimizationAndThrowsItOn(): void
    {
        $error      = new \RuntimeException('Lost connection');
        $connection = $this->scriptedConnection([
            ['query', self::OPTIMIZE, [], [], $error],
        ], 0, 0, 0);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with('Table optimization failed: Lost connection');

        $this->expectExceptionObject($error);

        $this->cleanupOn($connection, true, $logger)->optimizeTables(['prefix_table_leads', 'prefix_table_page_hits'], $this->scriptedOutput(false));
    }
}
