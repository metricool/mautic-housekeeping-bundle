<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupRunGuardSkippedCountsTest extends TestCase
{
    use ScriptedConnection;

    private const CAMPAIGN_LOG    = 'prefix_table_campaign_lead_event_log WHERE (prefix_table_campaign_lead_event_log.id NOT IN (SELECT maxId FROM (SELECT MAX(clel2.id) as maxId FROM prefix_table_campaign_lead_event_log clel2 GROUP BY lead_id, campaign_id) as maxIds) AND prefix_table_campaign_lead_event_log.date_triggered < DATE_SUB(NOW(),INTERVAL :daysOld DAY))';
    private const HITS            = 'prefix_table_page_hits WHERE date_hit < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';
    private const KEYS_SQL        = 'SELECT k.TABLE_NAME AS child_table, k.COLUMN_NAME AS child_column, k.REFERENCED_COLUMN_NAME AS referenced_column, r.DELETE_RULE AS delete_rule, k.CONSTRAINT_SCHEMA = DATABASE() AS same_schema FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :table ORDER BY k.TABLE_NAME, k.COLUMN_NAME';
    private const CONTACT_COLUMNS = 'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table';
    private const IDENTIFIERS     = "SELECT alias FROM prefix_table_lead_fields WHERE object = 'lead' AND is_unique_identifer = 1";
    private const NAME_TYPES      = ['table' => \PDO::PARAM_STR];
    private const LIST_TYPES      = ['daysOld' => \PDO::PARAM_INT, 'lastId' => \PDO::PARAM_INT];
    private const RANGE_TYPES     = ['daysOld' => \PDO::PARAM_INT, 'fromId' => \PDO::PARAM_INT, 'toId' => \PDO::PARAM_INT];
    private const LIMIT_NOTE      = ' Stopped at the limit of 1 rows for this run. Any rows left wait for the next run.';

    /**
     * Lists every operation that the row limit kept from starting with 0 rows, when the campaign log, first in the console's order, used the limit up.
     *
     * @return void
     */
    public function testListsTheOperationsTheRowLimitKeptFromStartingWithNoRows(): void
    {
        $operations = [
            EventLogCleanup::CAMPAIGN_LEAD_EVENTS => true,
            EventLogCleanup::LEAD_EVENTS          => true,
            EventLogCleanup::EMAIL_STATS          => true,
            EventLogCleanup::EMAIL_STATS_TOKENS   => false,
            EventLogCleanup::PAGE_HITS            => true,
            EventLogCleanup::ANONYMOUS_CONTACTS   => true,
            EventLogCleanup::IP_ADDRESSES         => false,
        ];
        $connection = $this->scriptedConnection([
            ['query', self::CONTACT_COLUMNS, ['table' => 'prefix_table_leads'], self::NAME_TYPES, ['id', 'email']],
            ['query', self::IDENTIFIERS, [], [], []],
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_leads'], self::NAME_TYPES, []],
            ...self::firstRowDeleteCalls('campaign_lead_event_log', self::CAMPAIGN_LOG, 7),
        ], 1, 1, 0);

        $this->assertSame(
            '1 campaign_lead_event_log, 0 lead_event_log, 0 page_hits, 0 leads, 0 email_stats_devices and 0 email_stats rows have been deleted.'.self::LIMIT_NOTE,
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, $operations, $this->scriptedOutput(false), null, 5, 1)
        );
    }

    /**
     * Lists an operation that comes after page hits in the run's order with 0 rows, when page hits used the row limit up.
     *
     * @dataProvider afterPageHitsProvider
     *
     * @param string $operation the operation that comes after page hits
     * @param string $message   the run's message
     *
     * @return void
     */
    #[DataProvider('afterPageHitsProvider')]
    public function testListsAnOperationAfterPageHitsWithNoRows(string $operation, string $message): void
    {
        $connection = $this->scriptedConnection([
            ['query', 'SELECT MIN(id), MAX(id) FROM prefix_table_page_hits', [], [], [null, null]],
            ...self::firstRowDeleteCalls('page_hits', self::HITS, 3),
        ], 1, 1, 0);

        $this->assertSame(
            $message,
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true, $operation => true], $this->scriptedOutput(false), null, 5, 1)
        );
    }

    /**
     * Returns the operations that the console runs before page hits, each placed after page hits here, with the message of a run that page hits stopped at its limit.
     *
     * @return \Generator<string, array{string, string}>
     */
    public static function afterPageHitsProvider(): \Generator
    {
        yield 'the campaign log' => [EventLogCleanup::CAMPAIGN_LEAD_EVENTS, '1 page_hits and 0 campaign_lead_event_log rows have been deleted.'.self::LIMIT_NOTE];
        yield 'the tokens' => [EventLogCleanup::EMAIL_STATS_TOKENS, '1 page_hits rows have been deleted. 0 email_stats_tokens have been set to NULL.'.self::LIMIT_NOTE];
    }

    /**
     * Returns the calls of a batched operation whose first select, limited to one row, finds a row that its batch deletes.
     *
     * @param string $table the operation's table, without the prefix
     * @param string $rows  the operation's table and conditions, with the prefix
     * @param int    $id    the ID of the row
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private static function firstRowDeleteCalls(string $table, string $rows, int $id): array
    {
        $idColumn = 'prefix_table_'.$table.'.id';
        $range    = ['daysOld' => 4, 'fromId' => $id, 'toId' => $id];

        return [
            ['query', 'SELECT '.$idColumn.' FROM '.$rows.' AND '.$idColumn.' > :lastId ORDER BY '.$idColumn.' LIMIT 1', ['daysOld' => 4, 'lastId' => 0], self::LIST_TYPES, [$id]],
            ['query', 'SELECT '.$idColumn.' FROM '.$rows.' AND '.$idColumn.' BETWEEN :fromId AND :toId ORDER BY '.$idColumn.' FOR UPDATE', $range, self::RANGE_TYPES, [$id]],
            ['query', 'DELETE LOW_PRIORITY prefix_table_'.$table.' FROM '.$rows.' AND '.$idColumn.' BETWEEN :fromId AND :toId', $range, self::RANGE_TYPES, 1],
        ];
    }
}
