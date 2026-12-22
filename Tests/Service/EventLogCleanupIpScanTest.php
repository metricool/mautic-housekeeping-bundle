<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use Doctrine\DBAL\ArrayParameterType;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupIpScanTest extends TestCase
{
    use ScriptedConnection;

    private const IP_KEYS_SQL    = 'SELECT k.TABLE_SCHEMA = k.REFERENCED_TABLE_SCHEMA AS same_database, k.TABLE_SCHEMA AS child_schema, k.TABLE_NAME AS child_table, k.COLUMN_NAME AS child_column, k.REFERENCED_COLUMN_NAME AS referenced_column FROM information_schema.KEY_COLUMN_USAGE k WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :table';
    private const IP_TABLES_SQL  = "SELECT c.TABLE_NAME AS table_name, c.COLUMN_NAME AS column_name FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE' AND c.COLUMN_NAME IN (:columns)";
    private const IP_INDEXES_SQL = 'SELECT DISTINCT TABLE_NAME AS table_name, COLUMN_NAME AS column_name FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND SEQ_IN_INDEX = 1 AND COLUMN_NAME IN (:columns)';
    private const MAX_SQL        = 'SELECT MAX(id) FROM prefix_table_ip_addresses';
    private const KEYED          = ['prefix_table_email_stats', 'prefix_table_page_hits'];
    private const ARCHIVES       = ['prefix_table_housekeeping_archive_email_stats', 'prefix_table_housekeeping_archive_page_hits'];
    private const LOCK_SQL       = 'SELECT id FROM prefix_table_ip_addresses WHERE id IN (:batchIds) ORDER BY id FOR UPDATE SKIP LOCKED';
    private const DELETE_SQL     = 'DELETE LOW_PRIORITY FROM prefix_table_ip_addresses WHERE prefix_table_ip_addresses.id IN (:batchIds)';
    private const ISOLATION_SQL  = 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED';
    private const WAITS_SQL      = 'SELECT @@SESSION.innodb_lock_wait_timeout, @@SESSION.lock_wait_timeout';
    private const LIMIT_SQL      = 'SET SESSION innodb_lock_wait_timeout = 30, lock_wait_timeout = 30';
    private const RESTORE_SQL    = 'SET SESSION innodb_lock_wait_timeout = 50, lock_wait_timeout = 3600';
    private const WINDOW_TYPES   = ['lastId' => \PDO::PARAM_INT, 'toId' => \PDO::PARAM_INT];
    private const BATCH_TYPES    = ['batchIds' => ArrayParameterType::INTEGER];
    private const ALTER_STATS    = 'ALTER TABLE `prefix_table_housekeeping_archive_email_stats` ADD INDEX `housekeeping_ip_id` (`ip_id`), ALGORITHM=INPLACE, LOCK=NONE';
    private const ALTER_HITS     = 'ALTER TABLE `prefix_table_housekeeping_archive_page_hits` ADD INDEX `housekeeping_ip_id` (`ip_id`), ALGORITHM=INPLACE, LOCK=NONE';

    /**
     * Puts the lock waits back when a batch of a later range fails, although they were lowered in an earlier range.
     *
     * @return void
     */
    public function testPutsBackTheLockWaitsWhenALaterRangeFails(): void
    {
        $error  = new \RuntimeException('Lost connection');
        $select = self::selectSql(self::KEYED, 2);
        $calls  = [
            ...self::usersRead(self::KEYED),
            ['query', self::MAX_SQL, [], [], '1125000'],
            ['query', $select, ['lastId' => 0, 'toId' => 10000], self::WINDOW_TYPES, ['10']],
            ['query', self::WAITS_SQL, [], [], ['50', '3600']],
            ['statement', self::LIMIT_SQL, [], [], 0],
            ['statement', self::ISOLATION_SQL, [], [], 0],
            ['query', self::LOCK_SQL, ['batchIds' => [10]], self::BATCH_TYPES, ['10']],
            ['query', self::checkSql(self::KEYED), ['batchIds' => [10]], self::BATCH_TYPES, ['10']],
            ...self::usersRead(self::KEYED),
            ['query', self::DELETE_SQL, ['batchIds' => [10]], self::BATCH_TYPES, 1],
        ];

        for ($lastId = 10000; $lastId < 100000; $lastId += 10000) {
            $calls[] = ['query', $select, ['lastId' => $lastId, 'toId' => $lastId + 10000], self::WINDOW_TYPES, []];
        }

        $calls[] = ['query', $select, ['lastId' => 100000, 'toId' => 110000], self::WINDOW_TYPES, ['100005']];
        $calls[] = ['statement', self::ISOLATION_SQL, [], [], 0];
        $calls[] = ['query', self::LOCK_SQL, ['batchIds' => [100005]], self::BATCH_TYPES, $error];
        $calls[] = ['statement', self::RESTORE_SQL, [], [], 0];

        $connection = $this->scriptedConnection($calls, 2, 1, 1);

        try {
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(false), null, 2);
            $this->fail('The run did not stop on the failed batch.');
        } catch (\RuntimeException $caught) {
            $this->assertSame($error, $caught);
        }

        $this->assertSame(['begin', 'query: '.self::LOCK_SQL, 'rollBack', 'statement: '.self::RESTORE_SQL], array_slice($this->events, -4));
    }

    /**
     * Prints the plan of a dry run once, before the windows are counted, and one line for the range.
     *
     * @return void
     */
    public function testPrintsTheDryRunPlanOnceAndALinePerRange(): void
    {
        $count      = 'SELECT COUNT(*) FROM prefix_table_ip_addresses a WHERE a.id > :lastId AND a.id <= :toId AND '.self::unused(self::KEYED);
        $connection = $this->scriptedConnection([
            ...self::usersRead(self::KEYED),
            ['query', self::MAX_SQL, [], [], '1025000'],
            ['query', $count, ['lastId' => 0, 'toId' => 10000], self::WINDOW_TYPES, '2'],
            ['query', $count, ['lastId' => 10000, 'toId' => 20000], self::WINDOW_TYPES, 0],
            ['query', $count, ['lastId' => 20000, 'toId' => 25000], self::WINDOW_TYPES, '1'],
        ], 0, 0, 0);

        $this->assertSame(
            '3 ip_addresses rows would have been deleted. This is a dry run. The ip_addresses cleanup checked every ID up to 25000 and left out the newest 1000000 IDs.',
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, true, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(true))
        );
        $this->assertSame([
            'query: '.self::IP_KEYS_SQL,
            'query: '.self::IP_TABLES_SQL,
            'line: Tables that can hold an ip_addresses ID: prefix_table_email_stats.ip_id, prefix_table_page_hits.ip_id',
            'query: '.self::MAX_SQL,
            'line: Checking ip_addresses IDs up to 25000, slice 1 of 1, in blocks of 100000. The newest 1000000 IDs are left out.',
            'line: '.$count,
            'query: '.$count,
            'query: '.$count,
            'query: '.$count,
            'line: IDs 1 to 25000: 3 would be deleted.',
        ], $this->events);
    }

    /**
     * Stops a real run before it reads the highest ID when two archive tables have no index, names both in sorted order with the statement for each, and adds no index.
     *
     * @return void
     */
    public function testStopsARealRunOnEveryArchiveTableWithNoIndex(): void
    {
        $users      = ['prefix_table_email_stats', ...self::ARCHIVES, 'prefix_table_page_hits'];
        $connection = $this->scriptedConnection([
            ...self::usersRead($users),
            ['query', self::IP_INDEXES_SQL, ['columns' => ['ip_id']], ['columns' => ArrayParameterType::STRING], self::rows(self::KEYED)],
        ], 0, 0, 0);

        try {
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(true), null, 2);
            $this->fail('The run did not stop on the archive tables with no index.');
        } catch (\RuntimeException $caught) {
            $this->assertSame(
                'Cannot clean prefix_table_ip_addresses, because the address column of these archive tables has no index: prefix_table_housekeeping_archive_email_stats.ip_id, prefix_table_housekeeping_archive_page_hits.ip_id. Without it, each address check reads the whole table. Run each statement below once, then run the command again:'."\n".self::ALTER_STATS."\n".self::ALTER_HITS,
                $caught->getMessage()
            );
        }

        $this->assertSame(['query: '.self::IP_KEYS_SQL, 'query: '.self::IP_TABLES_SQL, 'query: '.self::IP_INDEXES_SQL], $this->events);
    }

    /**
     * Quotes the names in the statement a stopped run gives, so it also runs for an address column named with a reserved word.
     *
     * @return void
     */
    public function testQuotesAReservedColumnNameInTheIndexStatement(): void
    {
        $columnRows = [
            ['table_name' => 'prefix_table_page_hits', 'column_name' => 'key'],
            ['table_name' => 'prefix_table_housekeeping_archive_page_hits', 'column_name' => 'key'],
        ];
        $connection = $this->scriptedConnection([
            ['query', self::IP_KEYS_SQL, ['table' => 'prefix_table_ip_addresses'], ['table' => \PDO::PARAM_STR], [
                ['same_database' => '1', 'child_schema' => 'mautic', 'child_table' => 'prefix_table_page_hits', 'child_column' => 'key', 'referenced_column' => 'id'],
            ]],
            ['query', self::IP_TABLES_SQL, ['columns' => ['key']], ['columns' => ArrayParameterType::STRING], $columnRows],
            ['query', self::IP_INDEXES_SQL, ['columns' => ['key']], ['columns' => ArrayParameterType::STRING], [$columnRows[0]]],
        ], 0, 0, 0);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("\n".'ALTER TABLE `prefix_table_housekeeping_archive_page_hits` ADD INDEX `housekeeping_key` (`key`), ALGORITHM=INPLACE, LOCK=NONE');

        $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(false), null, 2);
    }

    /**
     * Prints, on a dry run, the two archive tables with no index in sorted order and the statement for each, before it counts, and adds no index.
     *
     * @return void
     */
    public function testPrintsEveryArchiveTableWithNoIndexOnADryRun(): void
    {
        $users      = ['prefix_table_email_stats', ...self::ARCHIVES, 'prefix_table_page_hits'];
        $count      = 'SELECT COUNT(*) FROM prefix_table_ip_addresses a WHERE a.id > :lastId AND a.id <= :toId AND '.self::unused($users);
        $connection = $this->scriptedConnection([
            ...self::usersRead($users),
            ['query', self::IP_INDEXES_SQL, ['columns' => ['ip_id']], ['columns' => ArrayParameterType::STRING], self::rows(self::KEYED)],
            ['query', self::MAX_SQL, [], [], null],
        ], 0, 0, 0);

        $this->assertSame(
            '0 ip_addresses rows would have been deleted. This is a dry run. The ip_addresses cleanup checked no IDs, because none is older than the newest 1000000.',
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, true, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(true))
        );
        $this->assertSame([
            'query: '.self::IP_KEYS_SQL,
            'query: '.self::IP_TABLES_SQL,
            'query: '.self::IP_INDEXES_SQL,
            'line: <comment>Warning: the address column of these archive tables has no index: prefix_table_housekeeping_archive_email_stats.ip_id, prefix_table_housekeeping_archive_page_hits.ip_id. Without it, each address check reads the whole table, and the real run stops. Run each statement below once before the real run:</comment>',
            'line: '.self::ALTER_STATS,
            'line: '.self::ALTER_HITS,
            'line: Tables that can hold an ip_addresses ID: '.implode(', ', array_map(static fn (string $table): string => $table.'.ip_id', $users)),
            'query: '.self::MAX_SQL,
            'line: '.$count,
        ], $this->events);
    }

    /**
     * Prints no warning on a dry run when every archive table has an index on its address column.
     *
     * @return void
     */
    public function testPrintsNoWarningOnADryRunWhenEveryArchiveTableHasAnIndex(): void
    {
        $users      = ['prefix_table_email_stats', ...self::ARCHIVES, 'prefix_table_page_hits'];
        $connection = $this->scriptedConnection([
            ...self::usersRead($users),
            ['query', self::IP_INDEXES_SQL, ['columns' => ['ip_id']], ['columns' => ArrayParameterType::STRING], self::rows($users)],
            ['query', self::MAX_SQL, [], [], null],
        ], 0, 0, 0);

        $this->assertSame(
            '0 ip_addresses rows would have been deleted. This is a dry run. The ip_addresses cleanup checked no IDs, because none is older than the newest 1000000.',
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, true, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(false))
        );
        $this->assertSame(['query: '.self::IP_KEYS_SQL, 'query: '.self::IP_TABLES_SQL, 'query: '.self::IP_INDEXES_SQL, 'query: '.self::MAX_SQL], $this->events);
    }

    /**
     * Checks no ID when the run's slice starts past the highest ID to check, and says which slice it checked.
     *
     * @return void
     */
    public function testChecksNoIdWhenTheSliceStartsPastTheHighestId(): void
    {
        $connection = $this->scriptedConnection([
            ...self::usersRead(self::KEYED),
            ['query', self::MAX_SQL, [], [], '1025000'],
        ], 0, 0, 0);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->setIpSlice(2, 2);

        $this->assertSame(
            '0 ip_addresses rows have been deleted. The ip_addresses cleanup checked slice 2 of 2 of the IDs up to 25000 and left out the newest 1000000 IDs.',
            $cleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(false), null, 2)
        );
    }

    /**
     * Returns the calls that read the keys to ip_addresses, from the tables with a key, and the tables with the address column.
     *
     * @param list<string> $tables the tables with the address column, keyed or archive, in sorted order
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private static function usersRead(array $tables): array
    {
        $keys = array_map(static fn (string $table): array => ['same_database' => '1', 'child_schema' => 'mautic', 'child_table' => $table, 'child_column' => 'ip_id', 'referenced_column' => 'id'], self::KEYED);

        return [
            ['query', self::IP_KEYS_SQL, ['table' => 'prefix_table_ip_addresses'], ['table' => \PDO::PARAM_STR], $keys],
            ['query', self::IP_TABLES_SQL, ['columns' => ['ip_id']], ['columns' => ArrayParameterType::STRING], self::rows($tables)],
        ];
    }

    /**
     * Returns the rows that list these tables with the address column.
     *
     * @param list<string> $tables the tables
     *
     * @return list<array{table_name: string, column_name: string}> the rows
     */
    private static function rows(array $tables): array
    {
        return array_map(static fn (string $table): array => ['table_name' => $table, 'column_name' => 'ip_id'], $tables);
    }

    /**
     * Returns the condition that keeps every address one of these tables uses.
     *
     * @param list<string> $tables the tables with the address column, in sorted order
     *
     * @return string the condition
     */
    private static function unused(array $tables): string
    {
        return implode(' AND ', array_map(static fn (string $table): string => 'NOT EXISTS (SELECT 1 FROM '.$table.' u WHERE u.ip_id = a.id)', $tables));
    }

    /**
     * Returns the select of the unused addresses of one window.
     *
     * @param list<string> $tables the tables with the address column, in sorted order
     * @param int          $limit  the most IDs one select returns
     *
     * @return string the select
     */
    private static function selectSql(array $tables, int $limit): string
    {
        return 'SELECT a.id FROM prefix_table_ip_addresses a WHERE a.id > :lastId AND a.id <= :toId AND '.self::unused($tables).' ORDER BY a.id LIMIT '.$limit;
    }

    /**
     * Returns the check that keeps only the locked addresses that are still unused.
     *
     * @param list<string> $tables the tables with the address column, in sorted order
     *
     * @return string the check
     */
    private static function checkSql(array $tables): string
    {
        return 'SELECT a.id FROM prefix_table_ip_addresses a WHERE a.id IN (:batchIds) AND '.self::unused($tables).' ORDER BY a.id';
    }
}
