<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use Doctrine\DBAL\ArrayParameterType;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupIpPlanRowLimitTest extends TestCase
{
    use ScriptedConnection;

    private const IP_KEYS     = 'SELECT k.TABLE_SCHEMA = k.REFERENCED_TABLE_SCHEMA AS same_database, k.TABLE_SCHEMA AS child_schema, k.TABLE_NAME AS child_table, k.COLUMN_NAME AS child_column, k.REFERENCED_COLUMN_NAME AS referenced_column FROM information_schema.KEY_COLUMN_USAGE k WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :table';
    private const IP_TABLES   = "SELECT c.TABLE_NAME AS table_name, c.COLUMN_NAME AS column_name FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE' AND c.COLUMN_NAME IN (:columns)";
    private const UNUSED      = 'NOT EXISTS (SELECT 1 FROM prefix_table_page_hits u WHERE u.ip_id = a.id)';
    private const BATCH_TYPES = ['batchIds' => ArrayParameterType::INTEGER];

    /**
     * Stops at the row limit inside the first block of IDs, reads none of the later blocks, and says at which ID it stopped.
     *
     * @return void
     */
    public function testLeavesTheLaterBlocksUnreadOnceTheRowLimitIsReached(): void
    {
        $connection = $this->scriptedConnection([
            ...self::addressUserCalls(),
            ['query', 'SELECT MAX(id) FROM prefix_table_ip_addresses', [], [], '1150000'],
            ['query', 'SELECT a.id FROM prefix_table_ip_addresses a WHERE a.id > :lastId AND a.id <= :toId AND '.self::UNUSED.' ORDER BY a.id LIMIT 1', ['lastId' => 0, 'toId' => 10000], ['lastId' => \PDO::PARAM_INT, 'toId' => \PDO::PARAM_INT], ['10']],
            ['query', 'SELECT @@SESSION.innodb_lock_wait_timeout, @@SESSION.lock_wait_timeout', [], [], ['50', '3600']],
            ['statement', 'SET SESSION innodb_lock_wait_timeout = 30, lock_wait_timeout = 30', [], [], 0],
            ['statement', 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED', [], [], 0],
            ['query', 'SELECT id FROM prefix_table_ip_addresses WHERE id IN (:batchIds) ORDER BY id FOR UPDATE SKIP LOCKED', ['batchIds' => [10]], self::BATCH_TYPES, ['10']],
            ['query', 'SELECT a.id FROM prefix_table_ip_addresses a WHERE a.id IN (:batchIds) AND '.self::UNUSED.' ORDER BY a.id', ['batchIds' => [10]], self::BATCH_TYPES, ['10']],
            ...self::addressUserCalls(),
            ['query', 'DELETE LOW_PRIORITY FROM prefix_table_ip_addresses WHERE prefix_table_ip_addresses.id IN (:batchIds)', ['batchIds' => [10]], self::BATCH_TYPES, 1],
            ['statement', 'SET SESSION innodb_lock_wait_timeout = 50, lock_wait_timeout = 3600', [], [], 0],
        ], 1, 1, 0);

        $this->assertSame(
            '1 ip_addresses rows have been deleted. Stopped at the limit of 1 rows for this run. Any rows left wait for the next run. The ip_addresses cleanup stopped at ID 10, before it checked every ID up to 150000.',
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(true), null, 2, 1)
        );
        $this->assertSame(
            ['line: IDs 1 to 10: 1 deleted, 0 kept for a later run.'],
            array_values(array_filter($this->events, static fn (string $event): bool => str_starts_with($event, 'line: IDs ')))
        );
    }

    /**
     * Returns the calls that find page_hits as the only table that uses an address.
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private static function addressUserCalls(): array
    {
        return [
            ['query', self::IP_KEYS, ['table' => 'prefix_table_ip_addresses'], ['table' => \PDO::PARAM_STR], [
                ['same_database' => '1', 'child_schema' => 'mautic', 'child_table' => 'prefix_table_page_hits', 'child_column' => 'ip_id', 'referenced_column' => 'id'],
            ]],
            ['query', self::IP_TABLES, ['columns' => ['ip_id']], ['columns' => ArrayParameterType::STRING], [
                ['table_name' => 'prefix_table_page_hits', 'column_name' => 'ip_id'],
            ]],
        ];
    }
}
