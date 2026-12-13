<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use MauticPlugin\HousekeepingBundle\Integration\Config;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class EventLogCleanupChangedTablesTest extends TestCase
{
    use ScriptedConnection;

    private const DAYS          = ['daysOld' => \PDO::PARAM_INT];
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
