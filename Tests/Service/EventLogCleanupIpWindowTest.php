<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupIpWindowTest extends TestCase
{
    use ScriptedConnection;

    private const IP_KEYS      = 'SELECT k.TABLE_SCHEMA = k.REFERENCED_TABLE_SCHEMA AS same_database, k.TABLE_SCHEMA AS child_schema, k.TABLE_NAME AS child_table, k.COLUMN_NAME AS child_column, k.REFERENCED_COLUMN_NAME AS referenced_column FROM information_schema.KEY_COLUMN_USAGE k WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :table';
    private const IP_TABLES    = "SELECT c.TABLE_NAME AS table_name, c.COLUMN_NAME AS column_name FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE' AND c.COLUMN_NAME IN (:columns)";
    private const HITS_UNUSED  = 'NOT EXISTS (SELECT 1 FROM prefix_table_page_hits u WHERE u.ip_id = a.id)';
    private const BOTH_UNUSED  = 'NOT EXISTS (SELECT 1 FROM prefix_table_lead_ips_xref u WHERE u.ip_id = a.id) AND '.self::HITS_UNUSED;
    private const LOCK_SQL     = 'SELECT id FROM prefix_table_ip_addresses WHERE id IN (:batchIds) ORDER BY id FOR UPDATE SKIP LOCKED';
    private const DELETE_SQL   = 'DELETE LOW_PRIORITY FROM prefix_table_ip_addresses WHERE prefix_table_ip_addresses.id IN (:batchIds)';
    private const ISOLATION    = 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED';
    private const WINDOW_TYPES = ['lastId' => \PDO::PARAM_INT, 'toId' => \PDO::PARAM_INT];
    private const BATCH_TYPES  = ['batchIds' => ArrayParameterType::INTEGER];
    private const CHECKED_IDS  = 'The ip_addresses cleanup checked every ID up to 25000 and left out the newest 1000000 IDs.';

    /**
     * Adds up the rows every batch of a window kept for a later run, so rows a batch found locked still count after a later batch of the window deletes all of its rows.
     *
     * @return void
     */
    public function testAddsUpTheRowsKeptAcrossTheBatchesOfAWindow(): void
    {
        $this->assertSame(
            '1 ip_addresses rows have been deleted. '.self::CHECKED_IDS.' 2 ip_addresses rows were in use or locked when their batch ran, so they were kept for a later run.',
            $this->cleanupOn($this->lockedThenFreeConnection())->deleteEventLogEntries(4, null, false, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(false), null, 2)
        );
    }

    /**
     * Prints nothing on a run that is not verbose, neither the plan of the IDs it checks nor any statement.
     *
     * @return void
     */
    public function testPrintsNothingOnARunThatIsNotVerbose(): void
    {
        $this->cleanupOn($this->lockedThenFreeConnection())->deleteEventLogEntries(4, null, false, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(false), null, 2);

        $this->assertSame([], array_values(array_filter($this->events, static fn (string $event): bool => str_starts_with($event, 'line: '))));
    }

    /**
     * Writes a batch when the database lists the same foreign keys to ip_addresses in another order than at the start of the run.
     *
     * @return void
     */
    public function testTakesTheSameKeysInAnotherOrderAsUnchanged(): void
    {
        $hitsKey  = self::keyRow('prefix_table_page_hits');
        $leadsKey = self::keyRow('prefix_table_lead_ips_xref');
        $columns  = [
            ['table_name' => 'prefix_table_page_hits', 'column_name' => 'ip_id'],
            ['table_name' => 'prefix_table_lead_ips_xref', 'column_name' => 'ip_id'],
        ];

        $connection = $this->scriptedConnection([
            ...self::addressUserCalls([$hitsKey, $leadsKey], $columns),
            ['query', 'SELECT MAX(id) FROM prefix_table_ip_addresses', [], [], '1025000'],
            self::selectCall(self::BOTH_UNUSED, 0, 10000, ['10']),
            ...self::lockWaitCalls(),
            ['statement', self::ISOLATION, [], [], 0],
            ['query', self::LOCK_SQL, ['batchIds' => [10]], self::BATCH_TYPES, ['10']],
            self::checkCall(self::BOTH_UNUSED, [10], ['10']),
            ...self::addressUserCalls([$leadsKey, $hitsKey], array_reverse($columns)),
            ['query', self::DELETE_SQL, ['batchIds' => [10]], self::BATCH_TYPES, 1],
            self::selectCall(self::BOTH_UNUSED, 10000, 20000, []),
            self::selectCall(self::BOTH_UNUSED, 20000, 25000, []),
            ['statement', 'SET SESSION innodb_lock_wait_timeout = 50, lock_wait_timeout = 3600', [], [], 0],
        ], 1, 1, 0);

        $this->assertSame(
            '1 ip_addresses rows have been deleted. '.self::CHECKED_IDS,
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(false), null, 2)
        );
    }

    /**
     * Asks for the tables with the address columns by the column names in sorted order, whatever order the database lists the keys in.
     *
     * @return void
     */
    public function testAsksForTheAddressColumnsInSortedOrder(): void
    {
        $connection = $this->scriptedConnection([
            ...self::addressUserCalls(
                [self::keyRow('prefix_table_page_hits'), self::keyRow('prefix_table_visits', 'address_id')],
                [['table_name' => 'prefix_table_page_hits', 'column_name' => 'ip_id'], ['table_name' => 'prefix_table_visits', 'column_name' => 'address_id']],
                ['address_id', 'ip_id']
            ),
            ['query', 'SELECT MAX(id) FROM prefix_table_ip_addresses', [], [], '1000000'],
        ], 0, 0, 0);

        $this->assertSame(
            '0 ip_addresses rows would have been deleted. This is a dry run. The ip_addresses cleanup checked no IDs, because none is older than the newest 1000000.',
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, true, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(false))
        );
    }

    /**
     * Returns a connection for a run whose first window has two batches: the first finds both of its rows locked, the second deletes its one row.
     *
     * @return Connection the connection
     */
    private function lockedThenFreeConnection(): Connection
    {
        $hitsUsers = [[self::keyRow('prefix_table_page_hits')], [['table_name' => 'prefix_table_page_hits', 'column_name' => 'ip_id']]];

        return $this->scriptedConnection([
            ...self::addressUserCalls(...$hitsUsers),
            ['query', 'SELECT MAX(id) FROM prefix_table_ip_addresses', [], [], '1025000'],
            self::selectCall(self::HITS_UNUSED, 0, 10000, ['10', '12']),
            ...self::lockWaitCalls(),
            ['statement', self::ISOLATION, [], [], 0],
            ['query', self::LOCK_SQL, ['batchIds' => [10, 12]], self::BATCH_TYPES, []],
            self::selectCall(self::HITS_UNUSED, 12, 10000, ['14']),
            ['statement', self::ISOLATION, [], [], 0],
            ['query', self::LOCK_SQL, ['batchIds' => [14]], self::BATCH_TYPES, ['14']],
            self::checkCall(self::HITS_UNUSED, [14], ['14']),
            ...self::addressUserCalls(...$hitsUsers),
            ['query', self::DELETE_SQL, ['batchIds' => [14]], self::BATCH_TYPES, 1],
            self::selectCall(self::HITS_UNUSED, 10000, 20000, []),
            self::selectCall(self::HITS_UNUSED, 20000, 25000, []),
            ['statement', 'SET SESSION innodb_lock_wait_timeout = 50, lock_wait_timeout = 3600', [], [], 0],
        ], 2, 2, 0);
    }

    /**
     * Returns the row of a foreign key from this table's column to the id of ip_addresses, in this database.
     *
     * @param string $childTable  the table the key comes from
     * @param string $childColumn the column of that table the key is on
     *
     * @return array<string, string> the row
     */
    private static function keyRow(string $childTable, string $childColumn = 'ip_id'): array
    {
        return ['same_database' => '1', 'child_schema' => 'mautic', 'child_table' => $childTable, 'child_column' => $childColumn, 'referenced_column' => 'id'];
    }

    /**
     * Returns the calls that read the foreign keys to ip_addresses and the tables with their columns.
     *
     * @param list<array<string, string>> $keys        the key rows, in the order the database lists them
     * @param list<array<string, string>> $columns     the table and column rows, in the order the database lists them
     * @param list<string>                $columnNames the column names the read of the tables asks for
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private static function addressUserCalls(array $keys, array $columns, array $columnNames = ['ip_id']): array
    {
        return [
            ['query', self::IP_KEYS, ['table' => 'prefix_table_ip_addresses'], ['table' => \PDO::PARAM_STR], $keys],
            ['query', self::IP_TABLES, ['columns' => $columnNames], ['columns' => ArrayParameterType::STRING], $columns],
        ];
    }

    /**
     * Returns the calls that read the session's lock waits and lower them before the first batch.
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private static function lockWaitCalls(): array
    {
        return [
            ['query', 'SELECT @@SESSION.innodb_lock_wait_timeout, @@SESSION.lock_wait_timeout', [], [], ['50', '3600']],
            ['statement', 'SET SESSION innodb_lock_wait_timeout = 30, lock_wait_timeout = 30', [], [], 0],
        ];
    }

    /**
     * Returns the select of the next unused IDs of a window, in batches of 2.
     *
     * @param string       $unused the conditions that leave out the IDs a table uses
     * @param int          $lastId the ID after which the select starts
     * @param int          $toId   the last ID of the window
     * @param list<string> $ids    the IDs the select finds
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed} the call
     */
    private static function selectCall(string $unused, int $lastId, int $toId, array $ids): array
    {
        return ['query', 'SELECT a.id FROM prefix_table_ip_addresses a WHERE a.id > :lastId AND a.id <= :toId AND '.$unused.' ORDER BY a.id LIMIT 2', ['lastId' => $lastId, 'toId' => $toId], self::WINDOW_TYPES, $ids];
    }

    /**
     * Returns the check that the locked IDs are still unused.
     *
     * @param string       $unused the conditions that leave out the IDs a table uses
     * @param list<int>    $ids    the locked IDs
     * @param list<string> $free   the IDs still unused
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed} the call
     */
    private static function checkCall(string $unused, array $ids, array $free): array
    {
        return ['query', 'SELECT a.id FROM prefix_table_ip_addresses a WHERE a.id IN (:batchIds) AND '.$unused.' ORDER BY a.id', ['batchIds' => $ids], self::BATCH_TYPES, $free];
    }
}
