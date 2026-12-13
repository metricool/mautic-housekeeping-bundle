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

        $this->assertSame(['page_hits'], $cleanup->changedTables());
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

        $this->assertSame(['email_stats'], $cleanup->changedTables());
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
        $connection = $this->scriptedConnection([
            ['query', 'SELECT MIN(id), MAX(id) FROM prefix_table_page_hits', [], [], [null, null]],
            self::pageHitKeys(),
            ['query', 'SELECT prefix_table_page_hits.id FROM '.self::HITS.' AND prefix_table_page_hits.id > :lastId ORDER BY prefix_table_page_hits.id LIMIT 2', ['daysOld' => 4, 'lastId' => 0], self::DAYS + ['lastId' => \PDO::PARAM_INT], ['3']],
            ['query', 'SELECT prefix_table_page_hits.id FROM '.self::HITS.' AND prefix_table_page_hits.id BETWEEN :fromId AND :toId ORDER BY prefix_table_page_hits.id FOR UPDATE', $range, self::RANGE_TYPES, ['3']],
            ['query', 'SELECT COUNT(*) FROM prefix_table_hit_details WHERE hit_id IN (:batchIds)', ['batchIds' => [3]], self::BATCH_TYPES, '1'],
            ['query', 'SELECT COUNT(*) FROM prefix_table_hit_details WHERE parent_hit_id IN (:batchIds)', ['batchIds' => [3]], self::BATCH_TYPES, '0'],
            ['query', 'SELECT COUNT(*) FROM prefix_table_hit_tags WHERE hit_id IN (:batchIds)', ['batchIds' => [3]], self::BATCH_TYPES, '0'],
            ['query', 'DELETE LOW_PRIORITY prefix_table_page_hits FROM '.self::HITS.' AND prefix_table_page_hits.id BETWEEN :fromId AND :toId', $range, self::RANGE_TYPES, 1],
        ], 1, 1, 0);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->setCascadeCounting(true);
        $cleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false), null, 2);

        $this->assertSame(['page_hits', 'hit_details'], $cleanup->changedTables());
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
            ['query', 'SELECT COUNT(*) FROM prefix_table_hit_details WHERE hit_id IN (SELECT prefix_table_page_hits.id FROM '.self::HITS.')', ['daysOld' => 4], self::DAYS, '1'],
            ['query', 'SELECT COUNT(*) FROM prefix_table_hit_details WHERE parent_hit_id IN (SELECT prefix_table_page_hits.id FROM '.self::HITS.')', ['daysOld' => 4], self::DAYS, '0'],
            ['query', 'SELECT COUNT(*) FROM prefix_table_hit_tags WHERE hit_id IN (SELECT prefix_table_page_hits.id FROM '.self::HITS.')', ['daysOld' => 4], self::DAYS, '2'],
            ['query', self::PAGE_HITS, ['daysOld' => 4], self::DAYS, 3],
        ], 1, 1, 0);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->setCascadeCounting(true);
        $cleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false));

        $this->assertSame(['page_hits', 'hit_details', 'hit_tags'], $cleanup->changedTables());
    }

    /**
     * Lists email_stats_devices once when the devices cleanup deleted its rows and the email_stats cascade removed more, and keeps the list in order after it.
     *
     * @return void
     */
    public function testListsATableOnceWhenItsRowsWentDirectlyAndThroughACascade(): void
    {
        $key        = static fn (string $table): array => ['child_table' => 'prefix_table_'.$table, 'child_column' => 'stat_id', 'referenced_column' => 'id', 'delete_rule' => 'CASCADE', 'same_schema' => '1'];
        $connection = $this->scriptedConnection([
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_email_stats_devices'], ['table' => \PDO::PARAM_STR], []],
            ['query', 'DELETE LOW_PRIORITY prefix_table_email_stats_devices FROM '.self::DEVICES, ['daysOld' => 4], self::DAYS, 2],
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_email_stats'], ['table' => \PDO::PARAM_STR], [$key('email_stats_devices'), $key('email_stats_notes')]],
            ['query', 'SELECT COUNT(*) FROM prefix_table_email_stats_devices WHERE stat_id IN (SELECT prefix_table_email_stats.id FROM '.self::STATS.')', ['daysOld' => 4], self::DAYS, '1'],
            ['query', 'SELECT COUNT(*) FROM prefix_table_email_stats_notes WHERE stat_id IN (SELECT prefix_table_email_stats.id FROM '.self::STATS.')', ['daysOld' => 4], self::DAYS, '1'],
            ['query', 'DELETE LOW_PRIORITY prefix_table_email_stats FROM '.self::STATS, ['daysOld' => 4], self::DAYS, 3],
        ], 1, 1, 0);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->setCascadeCounting(true);
        $cleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::EMAIL_STATS => true], $this->scriptedOutput(false));

        $this->assertSame(['email_stats', 'email_stats_devices', 'email_stats_notes'], $cleanup->changedTables());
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

        $this->assertSame(['page_hits'], $cleanup->changedTables());
    }

    /**
     * Returns the key read of page_hits: hit_details cascades through two columns, hit_tags through one, and hit_refs sets NULL.
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed} the call
     */
    private static function pageHitKeys(): array
    {
        $key = static fn (string $table, string $column, string $rule): array => ['child_table' => 'prefix_table_'.$table, 'child_column' => $column, 'referenced_column' => 'id', 'delete_rule' => $rule, 'same_schema' => '1'];

        return ['query', self::KEYS_SQL, ['table' => 'prefix_table_page_hits'], ['table' => \PDO::PARAM_STR], [
            $key('hit_details', 'hit_id', 'CASCADE'),
            $key('hit_details', 'parent_hit_id', 'CASCADE'),
            $key('hit_refs', 'hit_id', 'SET NULL'),
            $key('hit_tags', 'hit_id', 'CASCADE'),
        ]];
    }

    /**
     * Optimizes the given tables in one statement with the table prefix, reads its whole answer, and prints the statement when verbose.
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
            $this->cleanupOn($connection)->optimizeTables(['leads', 'page_hits'], $this->scriptedOutput(true))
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
            $this->cleanupOn($connection)->optimizeTables(['page_hits'], $this->scriptedOutput(false))
        );
        $this->assertSame(['query: '.self::OPTIMIZE_HITS], $this->events);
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

        $this->cleanupOn($connection, true, $logger)->optimizeTables(['leads', 'page_hits'], $this->scriptedOutput(false));
    }
}
