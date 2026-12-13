<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\Exception\RetryableException;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class EventLogCleanupIpLockRetryTest extends TestCase
{
    use ScriptedConnection;

    private const IP_KEYS      = 'SELECT k.TABLE_SCHEMA = k.REFERENCED_TABLE_SCHEMA AS same_database, k.TABLE_SCHEMA AS child_schema, k.TABLE_NAME AS child_table, k.COLUMN_NAME AS child_column, k.REFERENCED_COLUMN_NAME AS referenced_column FROM information_schema.KEY_COLUMN_USAGE k WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :table';
    private const IP_TABLES    = "SELECT c.TABLE_NAME AS table_name, c.COLUMN_NAME AS column_name FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE' AND c.COLUMN_NAME IN (:columns)";
    private const UNUSED       = 'NOT EXISTS (SELECT 1 FROM prefix_table_page_hits u WHERE u.ip_id = a.id)';
    private const SELECT_SQL   = 'SELECT a.id FROM prefix_table_ip_addresses a WHERE a.id > :lastId AND a.id <= :toId AND '.self::UNUSED.' ORDER BY a.id LIMIT 2';
    private const LOCK_SQL     = 'SELECT id FROM prefix_table_ip_addresses WHERE id IN (:batchIds) ORDER BY id FOR UPDATE SKIP LOCKED';
    private const CHECK_SQL    = 'SELECT a.id FROM prefix_table_ip_addresses a WHERE a.id IN (:batchIds) AND '.self::UNUSED.' ORDER BY a.id';
    private const DELETE_SQL   = 'DELETE LOW_PRIORITY FROM prefix_table_ip_addresses WHERE prefix_table_ip_addresses.id IN (:batchIds)';
    private const RESTORE_SQL  = 'SET SESSION innodb_lock_wait_timeout = 50, lock_wait_timeout = 3600';
    private const ISOLATION    = 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED';
    private const WINDOW_TYPES = ['lastId' => \PDO::PARAM_INT, 'toId' => \PDO::PARAM_INT];
    private const BATCH_TYPES  = ['batchIds' => ArrayParameterType::INTEGER];

    /**
     * Logs a warning with the batch's first ID and the database's own error when a deadlock or a lock wait timeout rolls a batch back, then runs it once more.
     *
     * @dataProvider rolledBackTryProvider
     *
     * @param RetryableException $error the error that rolls the first try back
     *
     * @return void
     */
    #[DataProvider('rolledBackTryProvider')]
    public function testLogsTheErrorThatRolledTheBatchBack(RetryableException $error): void
    {
        $connection = $this->scriptedConnection([
            ...self::addressUserCalls(),
            ['query', 'SELECT MAX(id) FROM prefix_table_ip_addresses', [], [], '1025000'],
            ['query', self::SELECT_SQL, ['lastId' => 0, 'toId' => 10000], self::WINDOW_TYPES, ['10', '12']],
            ['query', 'SELECT @@SESSION.innodb_lock_wait_timeout, @@SESSION.lock_wait_timeout', [], [], ['50', '3600']],
            ['statement', 'SET SESSION innodb_lock_wait_timeout = 30, lock_wait_timeout = 30', [], [], 0],
            ['statement', self::ISOLATION, [], [], 0],
            ['query', self::LOCK_SQL, ['batchIds' => [10, 12]], self::BATCH_TYPES, $error],
            ['statement', self::ISOLATION, [], [], 0],
            ['query', self::LOCK_SQL, ['batchIds' => [10, 12]], self::BATCH_TYPES, []],
            ['query', self::SELECT_SQL, ['lastId' => 12, 'toId' => 10000], self::WINDOW_TYPES, []],
            ['query', self::SELECT_SQL, ['lastId' => 10000, 'toId' => 20000], self::WINDOW_TYPES, []],
            ['query', self::SELECT_SQL, ['lastId' => 20000, 'toId' => 25000], self::WINDOW_TYPES, []],
            ['statement', 'SET SESSION innodb_lock_wait_timeout = 50, lock_wait_timeout = 3600', [], [], 0],
        ], 2, 1, 1);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with('The ip_addresses batch from ID 10 was rolled back and runs once more: '.$error->getMessage());

        $this->assertSame(
            '0 ip_addresses rows have been deleted. The ip_addresses cleanup checked every ID up to 25000 and left out the newest 1000000 IDs. 2 ip_addresses rows were in use or locked when their batch ran, so they were kept for a later run.',
            $this->cleanupOn($connection, true, $logger)->deleteEventLogEntries(4, null, false, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(false), null, 2)
        );
    }

    /**
     * Returns the errors that make a batch run once more.
     *
     * @return \Generator<string, array{0: RetryableException}> the cases
     */
    public static function rolledBackTryProvider(): \Generator
    {
        yield 'a deadlock' => [
            new DeadlockException(PdoDriverException::new(new \PDOException('Deadlock found when trying to get lock')), null),
        ];

        yield 'a lock wait timeout' => [
            new LockWaitTimeoutException(PdoDriverException::new(new \PDOException('Lock wait timeout exceeded; try restarting transaction')), null),
        ];
    }

    /**
     * Logs a warning with the ID the window starts after and the database's own error when the read of the next IDs times out, then reads them once more.
     *
     * @return void
     */
    public function testReadsTheNextIdsOnceMoreAfterALockWaitTimeout(): void
    {
        $error      = self::lockWaitTimeout();
        $connection = $this->scriptedConnection([
            ...self::firstBatchCalls(),
            ['query', self::SELECT_SQL, ['lastId' => 10000, 'toId' => 20000], self::WINDOW_TYPES, $error],
            ['query', self::SELECT_SQL, ['lastId' => 10000, 'toId' => 20000], self::WINDOW_TYPES, []],
            ['query', self::SELECT_SQL, ['lastId' => 20000, 'toId' => 25000], self::WINDOW_TYPES, []],
            ['statement', self::RESTORE_SQL, [], [], 0],
        ], 1, 1, 0);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with('The ip_addresses read after ID 10000 waited too long for a lock and runs once more: '.$error->getMessage());

        $this->assertSame(
            '1 ip_addresses rows have been deleted. The ip_addresses cleanup checked every ID up to 25000 and left out the newest 1000000 IDs.',
            $this->cleanupOn($connection, true, $logger)->deleteEventLogEntries(4, null, false, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(false), null, 2)
        );
    }

    /**
     * Stops the run with the second timeout, logs how far it got and puts back the lock waits, when the read of the next IDs times out twice.
     *
     * @return void
     */
    public function testStopsWhenTheNextIdsTimeOutTwice(): void
    {
        $first      = self::lockWaitTimeout();
        $second     = self::lockWaitTimeout();
        $connection = $this->scriptedConnection([
            ...self::firstBatchCalls(),
            ['query', self::SELECT_SQL, ['lastId' => 10000, 'toId' => 20000], self::WINDOW_TYPES, $first],
            ['query', self::SELECT_SQL, ['lastId' => 10000, 'toId' => 20000], self::WINDOW_TYPES, $second],
            ['statement', self::RESTORE_SQL, [], [], 0],
        ], 1, 1, 0);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning');
        $logger->expects($this->once())
            ->method('error')
            ->with('The ip_addresses cleanup stopped after deleting 1 rows, with slice 1 of 1 checked up to ID 10000: '.$second->getMessage());

        $this->expectExceptionObject($second);

        $this->cleanupOn($connection, true, $logger)->deleteEventLogEntries(4, null, false, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(false), null, 2);
    }

    /**
     * Returns a lock wait timeout, as MySQL raises it when a read waits longer than lock_wait_timeout for a metadata lock.
     *
     * @return LockWaitTimeoutException the error
     */
    private static function lockWaitTimeout(): LockWaitTimeoutException
    {
        return new LockWaitTimeoutException(PdoDriverException::new(new \PDOException('Lock wait timeout exceeded; try restarting transaction')), null);
    }

    /**
     * Returns the calls of a run up to its first batch, which deletes the unused address 10 from the first window.
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private static function firstBatchCalls(): array
    {
        return [
            ...self::addressUserCalls(),
            ['query', 'SELECT MAX(id) FROM prefix_table_ip_addresses', [], [], '1025000'],
            ['query', self::SELECT_SQL, ['lastId' => 0, 'toId' => 10000], self::WINDOW_TYPES, ['10']],
            ['query', 'SELECT @@SESSION.innodb_lock_wait_timeout, @@SESSION.lock_wait_timeout', [], [], ['50', '3600']],
            ['statement', 'SET SESSION innodb_lock_wait_timeout = 30, lock_wait_timeout = 30', [], [], 0],
            ['statement', self::ISOLATION, [], [], 0],
            ['query', self::LOCK_SQL, ['batchIds' => [10]], self::BATCH_TYPES, ['10']],
            ['query', self::CHECK_SQL, ['batchIds' => [10]], self::BATCH_TYPES, ['10']],
            ...self::addressUserCalls(),
            ['query', self::DELETE_SQL, ['batchIds' => [10]], self::BATCH_TYPES, 1],
        ];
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
