<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use Doctrine\DBAL\ArrayParameterType;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupIpValuesTest extends TestCase
{
    use ScriptedConnection;

    private const IP_KEYS_SQL   = 'SELECT k.TABLE_SCHEMA = k.REFERENCED_TABLE_SCHEMA AS same_database, k.TABLE_SCHEMA AS child_schema, k.TABLE_NAME AS child_table, k.COLUMN_NAME AS child_column, k.REFERENCED_COLUMN_NAME AS referenced_column FROM information_schema.KEY_COLUMN_USAGE k WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :table';
    private const IP_TABLES_SQL = "SELECT c.TABLE_NAME AS table_name, c.COLUMN_NAME AS column_name FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE' AND c.COLUMN_NAME IN (:columns)";
    private const MAX_SQL       = 'SELECT MAX(id) FROM prefix_table_ip_addresses';
    private const UNUSED        = 'NOT EXISTS (SELECT 1 FROM prefix_table_email_stats u WHERE u.ip_id = a.id) AND NOT EXISTS (SELECT 1 FROM prefix_table_page_hits u WHERE u.ip_id = a.id)';
    private const SELECT_SQL    = 'SELECT a.id FROM prefix_table_ip_addresses a WHERE a.id > :lastId AND a.id <= :toId AND '.self::UNUSED.' ORDER BY a.id LIMIT 2';
    private const LOCK_SQL      = 'SELECT id FROM prefix_table_ip_addresses WHERE id IN (:batchIds) ORDER BY id FOR UPDATE SKIP LOCKED';
    private const CHECK_SQL     = 'SELECT a.id FROM prefix_table_ip_addresses a WHERE a.id IN (:batchIds) AND '.self::UNUSED.' ORDER BY a.id';
    private const DELETE_SQL    = 'DELETE LOW_PRIORITY FROM prefix_table_ip_addresses WHERE prefix_table_ip_addresses.id IN (:batchIds)';
    private const WAITS_SQL     = 'SELECT @@SESSION.innodb_lock_wait_timeout, @@SESSION.lock_wait_timeout';
    private const LIMIT_SQL     = 'SET SESSION innodb_lock_wait_timeout = 30, lock_wait_timeout = 30';
    private const WINDOW_TYPES  = ['lastId' => \PDO::PARAM_INT, 'toId' => \PDO::PARAM_INT];
    private const BATCH_TYPES   = ['batchIds' => ArrayParameterType::INTEGER];

    /**
     * Puts back the lock waits it read as text, exactly as they were, after the run.
     *
     * @return void
     */
    public function testPutsBackTheLockWaitsReadAsText(): void
    {
        $connection = $this->scriptedConnection([
            ...self::usersFound('1025000'),
            ['query', self::SELECT_SQL, ['lastId' => 0, 'toId' => 10000], self::WINDOW_TYPES, ['10']],
            ['query', self::WAITS_SQL, [], [], ['50', '3600']],
            ['statement', self::LIMIT_SQL, [], [], 0],
            ['statement', 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED', [], [], 0],
            ['query', self::LOCK_SQL, ['batchIds' => [10]], self::BATCH_TYPES, ['10']],
            ['query', self::CHECK_SQL, ['batchIds' => [10]], self::BATCH_TYPES, ['10']],
            ...self::usersRead(),
            ['query', self::DELETE_SQL, ['batchIds' => [10]], self::BATCH_TYPES, 1],
            ['query', self::SELECT_SQL, ['lastId' => 10000, 'toId' => 20000], self::WINDOW_TYPES, []],
            ['query', self::SELECT_SQL, ['lastId' => 20000, 'toId' => 25000], self::WINDOW_TYPES, []],
            ['statement', 'SET SESSION innodb_lock_wait_timeout = 50, lock_wait_timeout = 3600', [], [], 0],
        ], 1, 1, 0);

        $this->assertSame(
            '1 ip_addresses rows have been deleted. The ip_addresses cleanup checked every ID up to 25000 and left out the newest 1000000 IDs.',
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(false), null, 2)
        );
    }

    /**
     * Stops before any window is read when the highest ID is not a whole number.
     *
     * @group new-rejection
     *
     * @return void
     */
    #[Group('new-rejection')]
    public function testStopsOnAHighestIdThatIsNotANumber(): void
    {
        $connection = $this->scriptedConnection(self::usersFound('abc'), 0, 0, 0);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The database returned string where a whole number was expected.');

        $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(false), null, 2);
    }

    /**
     * Stops before anything else is read when a key does not say whether it comes from this database.
     *
     * @group new-rejection
     *
     * @return void
     */
    #[Group('new-rejection')]
    public function testStopsOnAKeyWithNoDatabaseCheck(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::IP_KEYS_SQL, ['table' => 'prefix_table_ip_addresses'], ['table' => \PDO::PARAM_STR], [
                ['same_database' => null, 'child_schema' => 'mautic', 'child_table' => 'prefix_table_page_hits', 'child_column' => 'ip_id', 'referenced_column' => 'id'],
            ]],
        ], 0, 0, 0);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The database returned null where a whole number was expected.');

        $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(false), null, 2);
    }

    /**
     * Stops before the lock waits are lowered when one of them cannot be read, so there is nothing to put back.
     *
     * @group new-rejection
     *
     * @return void
     */
    #[Group('new-rejection')]
    public function testStopsBeforeLoweringTheLockWaitsWhenOneCannotBeRead(): void
    {
        $connection = $this->scriptedConnection([
            ...self::usersFound('1025000'),
            ['query', self::SELECT_SQL, ['lastId' => 0, 'toId' => 10000], self::WINDOW_TYPES, ['10']],
            ['query', self::WAITS_SQL, [], [], [null, '30']],
        ], 0, 0, 0);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The database returned null where a whole number was expected.');

        $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(false), null, 2);
    }

    /**
     * Returns the calls that find the tables using an address, page_hits and email_stats through their keys, and the highest ID.
     *
     * @param mixed $max the highest ID the database returns
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private static function usersFound(mixed $max): array
    {
        return [...self::usersRead(), ['query', self::MAX_SQL, [], [], $max]];
    }

    /**
     * Returns the calls that read the keys to ip_addresses and the tables with their column.
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private static function usersRead(): array
    {
        return [
            ['query', self::IP_KEYS_SQL, ['table' => 'prefix_table_ip_addresses'], ['table' => \PDO::PARAM_STR], [
                ['same_database' => '1', 'child_schema' => 'mautic', 'child_table' => 'prefix_table_page_hits', 'child_column' => 'ip_id', 'referenced_column' => 'id'],
                ['same_database' => '1', 'child_schema' => 'mautic', 'child_table' => 'prefix_table_email_stats', 'child_column' => 'ip_id', 'referenced_column' => 'id'],
            ]],
            ['query', self::IP_TABLES_SQL, ['columns' => ['ip_id']], ['columns' => ArrayParameterType::STRING], [
                ['table_name' => 'prefix_table_page_hits', 'column_name' => 'ip_id'],
                ['table_name' => 'prefix_table_email_stats', 'column_name' => 'ip_id'],
            ]],
        ];
    }
}
