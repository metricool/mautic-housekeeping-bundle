<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use Doctrine\DBAL\ArrayParameterType;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupIpRangeTotalsTest extends TestCase
{
    use ScriptedConnection;

    private const IP_KEYS_SQL          = 'SELECT k.TABLE_SCHEMA = k.REFERENCED_TABLE_SCHEMA AS same_database, k.TABLE_SCHEMA AS child_schema, k.TABLE_NAME AS child_table, k.COLUMN_NAME AS child_column, k.REFERENCED_COLUMN_NAME AS referenced_column FROM information_schema.KEY_COLUMN_USAGE k WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :table';
    private const IP_TABLES_SQL        = "SELECT c.TABLE_NAME AS table_name, c.COLUMN_NAME AS column_name FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE' AND c.COLUMN_NAME IN (:columns)";
    private const MAX_SQL              = 'SELECT MAX(id) FROM prefix_table_ip_addresses';
    private const UNUSED_CONDITION     = 'NOT EXISTS (SELECT 1 FROM prefix_table_page_hits u WHERE u.ip_id = a.id)';
    private const COUNT_SQL            = 'SELECT COUNT(*) FROM prefix_table_ip_addresses a WHERE a.id > :lastId AND a.id <= :toId AND '.self::UNUSED_CONDITION;
    private const SELECT_SQL           = 'SELECT a.id FROM prefix_table_ip_addresses a WHERE a.id > :lastId AND a.id <= :toId AND '.self::UNUSED_CONDITION.' ORDER BY a.id LIMIT 2';
    private const WAITS_SQL            = 'SELECT @@SESSION.innodb_lock_wait_timeout, @@SESSION.lock_wait_timeout';
    private const LIMIT_SQL            = 'SET SESSION innodb_lock_wait_timeout = 30, lock_wait_timeout = 30';
    private const RESTORE_SQL          = 'SET SESSION innodb_lock_wait_timeout = 50, lock_wait_timeout = 3600';
    private const ISOLATION_SQL        = 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED';
    private const LOCK_SQL             = 'SELECT id FROM prefix_table_ip_addresses WHERE id IN (:batchIds) ORDER BY id FOR UPDATE SKIP LOCKED';
    private const CHECK_SQL            = 'SELECT a.id FROM prefix_table_ip_addresses a WHERE a.id IN (:batchIds) AND '.self::UNUSED_CONDITION.' ORDER BY a.id';
    private const DELETE_SQL           = 'DELETE LOW_PRIORITY FROM prefix_table_ip_addresses WHERE prefix_table_ip_addresses.id IN (:batchIds)';
    private const WINDOW_TYPES         = ['lastId' => \PDO::PARAM_INT, 'toId' => \PDO::PARAM_INT];
    private const BATCH_TYPES          = ['batchIds' => ArrayParameterType::INTEGER];
    private const CHECKED_IDS_SENTENCE = 'The ip_addresses cleanup checked every ID up to 105000 and left out the newest 1000000 IDs.';

    /**
     * Adds the rows a dry run counts in each of two ranges into the total of its message, and prints each range's own count.
     *
     * @return void
     */
    public function testAddsTheRowsCountedInEveryRangeToTheDryRunTotal(): void
    {
        $calls = [...self::addressUserCalls(), ['query', self::MAX_SQL, [], [], '1105000']];

        for ($lastId = 0; $lastId < 100000; $lastId += 10000) {
            $calls[] = self::windowCall(self::COUNT_SQL, $lastId, $lastId + 10000, match ($lastId) {
                0       => '1',
                50000   => '2',
                default => '0',
            });
        }

        $calls[] = self::windowCall(self::COUNT_SQL, 100000, 105000, '2');

        $connection = $this->scriptedConnection($calls, 0, 0, 0);

        $this->assertSame(
            '5 ip_addresses rows would have been deleted. This is a dry run. '.self::CHECKED_IDS_SENTENCE,
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, true, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(true))
        );
        $this->assertSame(
            ['line: IDs 1 to 100000: 3 would be deleted.', 'line: IDs 100001 to 105000: 2 would be deleted.'],
            array_values(array_filter($this->events, static fn (string $event): bool => str_starts_with($event, 'line: IDs ')))
        );
    }

    /**
     * Adds the rows a run deletes in each of two ranges into the total of its message, one row in the first range and one in the second.
     *
     * @return void
     */
    public function testAddsTheRowsDeletedInEveryRangeToTheRunTotal(): void
    {
        $calls = [
            ...self::addressUserCalls(),
            ['query', self::MAX_SQL, [], [], '1105000'],
            self::windowCall(self::SELECT_SQL, 0, 10000, ['10']),
            ['query', self::WAITS_SQL, [], [], ['50', '3600']],
            ['statement', self::LIMIT_SQL, [], [], 0],
            ...self::batchCalls(10),
        ];

        for ($lastId = 10000; $lastId < 100000; $lastId += 10000) {
            $calls[] = self::windowCall(self::SELECT_SQL, $lastId, $lastId + 10000, []);
        }

        $calls[] = self::windowCall(self::SELECT_SQL, 100000, 105000, ['100005']);
        $calls   = [...$calls, ...self::batchCalls(100005)];
        $calls[] = ['statement', self::RESTORE_SQL, [], [], 0];

        $connection = $this->scriptedConnection($calls, 2, 2, 0);

        $this->assertSame(
            '2 ip_addresses rows have been deleted. '.self::CHECKED_IDS_SENTENCE,
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(false), null, 2)
        );
    }

    /**
     * Returns the calls that read the foreign key from page_hits to ip_addresses and the one table with its column.
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private static function addressUserCalls(): array
    {
        return [
            ['query', self::IP_KEYS_SQL, ['table' => 'prefix_table_ip_addresses'], ['table' => \PDO::PARAM_STR], [
                ['same_database' => '1', 'child_schema' => 'mautic', 'child_table' => 'prefix_table_page_hits', 'child_column' => 'ip_id', 'referenced_column' => 'id'],
            ]],
            ['query', self::IP_TABLES_SQL, ['columns' => ['ip_id']], ['columns' => ArrayParameterType::STRING], [
                ['table_name' => 'prefix_table_page_hits', 'column_name' => 'ip_id'],
            ]],
        ];
    }

    /**
     * Returns the count or the select of one window, with its answer.
     *
     * @param string $sql    the count or the select of the window
     * @param int    $lastId the ID after which the window starts
     * @param int    $toId   the last ID of the window
     * @param mixed  $answer the count, or the IDs the select finds
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed} the call
     */
    private static function windowCall(string $sql, int $lastId, int $toId, mixed $answer): array
    {
        return ['query', $sql, ['lastId' => $lastId, 'toId' => $toId], self::WINDOW_TYPES, $answer];
    }

    /**
     * Returns the calls of a batch that locks, checks and deletes this one unused ID.
     *
     * @param int $id the ID the batch deletes
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private static function batchCalls(int $id): array
    {
        return [
            ['statement', self::ISOLATION_SQL, [], [], 0],
            ['query', self::LOCK_SQL, ['batchIds' => [$id]], self::BATCH_TYPES, [$id]],
            ['query', self::CHECK_SQL, ['batchIds' => [$id]], self::BATCH_TYPES, [$id]],
            ...self::addressUserCalls(),
            ['query', self::DELETE_SQL, ['batchIds' => [$id]], self::BATCH_TYPES, 1],
        ];
    }
}
