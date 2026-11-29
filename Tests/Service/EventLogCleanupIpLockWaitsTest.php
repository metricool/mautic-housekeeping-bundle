<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use Doctrine\DBAL\ArrayParameterType;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupIpLockWaitsTest extends TestCase
{
    use ScriptedConnection;

    private const IP_KEYS      = 'SELECT k.TABLE_SCHEMA = k.REFERENCED_TABLE_SCHEMA AS same_database, k.TABLE_SCHEMA AS child_schema, k.TABLE_NAME AS child_table, k.COLUMN_NAME AS child_column, k.REFERENCED_COLUMN_NAME AS referenced_column FROM information_schema.KEY_COLUMN_USAGE k WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :table';
    private const IP_TABLES    = "SELECT c.TABLE_NAME AS table_name, c.COLUMN_NAME AS column_name FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE' AND c.COLUMN_NAME IN (:columns)";
    private const UNUSED       = 'NOT EXISTS (SELECT 1 FROM prefix_table_page_hits u WHERE u.ip_id = a.id)';
    private const SELECT_SQL   = 'SELECT a.id FROM prefix_table_ip_addresses a WHERE a.id > :lastId AND a.id <= :toId AND '.self::UNUSED.' ORDER BY a.id LIMIT 2';
    private const LOCK_SQL     = 'SELECT id FROM prefix_table_ip_addresses WHERE id IN (:batchIds) ORDER BY id FOR UPDATE SKIP LOCKED';
    private const CHECK_SQL    = 'SELECT a.id FROM prefix_table_ip_addresses a WHERE a.id IN (:batchIds) AND '.self::UNUSED.' ORDER BY a.id';
    private const DELETE_SQL   = 'DELETE LOW_PRIORITY FROM prefix_table_ip_addresses WHERE prefix_table_ip_addresses.id IN (:batchIds)';
    private const WAITS_SQL    = 'SELECT @@SESSION.innodb_lock_wait_timeout, @@SESSION.lock_wait_timeout';
    private const LOWER_SQL    = 'SET SESSION innodb_lock_wait_timeout = 30, lock_wait_timeout = 30';
    private const RESTORE_SQL  = 'SET SESSION innodb_lock_wait_timeout = 50, lock_wait_timeout = 3600';
    private const WINDOW_TYPES = ['lastId' => \PDO::PARAM_INT, 'toId' => \PDO::PARAM_INT];
    private const BATCH_TYPES  = ['batchIds' => ArrayParameterType::INTEGER];

    /**
     * Prints, on a verbose run, the statement that lowers the session's lock waits and the one that puts them back, each just before it is sent.
     *
     * @return void
     */
    public function testPrintsEachLockWaitStatementBeforeItIsSent(): void
    {
        $connection = $this->scriptedConnection([
            ...self::addressUserCalls(),
            ['query', 'SELECT MAX(id) FROM prefix_table_ip_addresses', [], [], '1025000'],
            ['query', self::SELECT_SQL, ['lastId' => 0, 'toId' => 10000], self::WINDOW_TYPES, ['10']],
            ['query', self::WAITS_SQL, [], [], ['50', '3600']],
            ['statement', self::LOWER_SQL, [], [], 0],
            ['statement', 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED', [], [], 0],
            ['query', self::LOCK_SQL, ['batchIds' => [10]], self::BATCH_TYPES, ['10']],
            ['query', self::CHECK_SQL, ['batchIds' => [10]], self::BATCH_TYPES, ['10']],
            ...self::addressUserCalls(),
            ['query', self::DELETE_SQL, ['batchIds' => [10]], self::BATCH_TYPES, 1],
            ['query', self::SELECT_SQL, ['lastId' => 10000, 'toId' => 20000], self::WINDOW_TYPES, []],
            ['query', self::SELECT_SQL, ['lastId' => 20000, 'toId' => 25000], self::WINDOW_TYPES, []],
            ['statement', self::RESTORE_SQL, [], [], 0],
        ], 1, 1, 0);

        $this->assertSame(
            '1 ip_addresses rows have been deleted. The ip_addresses cleanup checked every ID up to 25000 and left out the newest 1000000 IDs.',
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(true), null, 2)
        );
        $this->assertSame(
            ['line: '.self::LOWER_SQL, 'statement: '.self::LOWER_SQL, 'line: '.self::RESTORE_SQL, 'statement: '.self::RESTORE_SQL],
            array_values(array_filter($this->events, static fn (string $event): bool => str_contains($event, 'SET SESSION')))
        );
    }

    /**
     * Rejects the run before it changes the session or writes anything when the session's lock waits cannot be read.
     *
     * @return void
     */
    public function testRejectsTheRunWhenTheLockWaitsCannotBeRead(): void
    {
        $connection = $this->scriptedConnection([
            ...self::addressUserCalls(),
            ['query', 'SELECT MAX(id) FROM prefix_table_ip_addresses', [], [], '1025000'],
            ['query', self::SELECT_SQL, ['lastId' => 0, 'toId' => 10000], self::WINDOW_TYPES, ['10']],
            ['query', self::WAITS_SQL, [], [], false],
        ], 0, 0, 0);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/\ACannot read the lock wait timeouts of this session\.\z/');

        $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(false), null, 2);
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
