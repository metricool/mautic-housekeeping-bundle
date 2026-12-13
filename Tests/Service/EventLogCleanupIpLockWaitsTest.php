<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use Doctrine\DBAL\ArrayParameterType;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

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
     * Lowers each lock wait to 30 seconds only when the session's own wait is longer, and puts back the session's own waits at the end.
     *
     * @dataProvider sessionWaitsProvider
     *
     * @param list<string> $sessionWaits the session's innodb_lock_wait_timeout and lock_wait_timeout
     * @param string       $lowerSql     the statement that lowers them
     * @param string       $restoreSql   the statement that puts them back
     *
     * @return void
     */
    #[DataProvider('sessionWaitsProvider')]
    public function testKeepsALowerLockWaitTheSessionAlreadyHas(array $sessionWaits, string $lowerSql, string $restoreSql): void
    {
        $connection = $this->scriptedConnection([
            ...self::firstBatchCalls($sessionWaits, $lowerSql),
            ['query', self::SELECT_SQL, ['lastId' => 10000, 'toId' => 20000], self::WINDOW_TYPES, []],
            ['query', self::SELECT_SQL, ['lastId' => 20000, 'toId' => 25000], self::WINDOW_TYPES, []],
            ['statement', $restoreSql, [], [], 0],
        ], 1, 1, 0);

        $this->assertSame(
            '1 ip_addresses rows have been deleted. The ip_addresses cleanup checked every ID up to 25000 and left out the newest 1000000 IDs.',
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(false), null, 2)
        );
    }

    /**
     * Returns session lock waits, each with the statement that lowers them and the one that puts them back.
     *
     * @return \Generator<string, array{list<string>, string, string}>
     */
    public static function sessionWaitsProvider(): \Generator
    {
        yield 'both lower than 30 seconds' => [['10', '5'], 'SET SESSION innodb_lock_wait_timeout = 10, lock_wait_timeout = 5', 'SET SESSION innodb_lock_wait_timeout = 10, lock_wait_timeout = 5'];
        yield 'only the metadata lock wait lower' => [['50', '20'], 'SET SESSION innodb_lock_wait_timeout = 30, lock_wait_timeout = 20', 'SET SESSION innodb_lock_wait_timeout = 50, lock_wait_timeout = 20'];
        yield 'only the row lock wait lower' => [['20', '3600'], 'SET SESSION innodb_lock_wait_timeout = 20, lock_wait_timeout = 30', 'SET SESSION innodb_lock_wait_timeout = 20, lock_wait_timeout = 3600'];
        yield 'both exactly 30 seconds' => [['30', '30'], self::LOWER_SQL, 'SET SESSION innodb_lock_wait_timeout = 30, lock_wait_timeout = 30'];
    }

    /**
     * Finishes the run with its result, and logs a warning, when the lock waits cannot be put back after the last batch.
     *
     * @return void
     */
    public function testFinishesTheRunWhenTheLockWaitsCannotBePutBack(): void
    {
        $connection = $this->scriptedConnection([
            ...self::firstBatchCalls(['50', '3600'], self::LOWER_SQL),
            ['query', self::SELECT_SQL, ['lastId' => 10000, 'toId' => 20000], self::WINDOW_TYPES, []],
            ['query', self::SELECT_SQL, ['lastId' => 20000, 'toId' => 25000], self::WINDOW_TYPES, []],
            ['statement', self::RESTORE_SQL, [], [], new \RuntimeException('Lost connection')],
        ], 1, 1, 0);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with('The lock waits of this session could not be put back after the ip_addresses cleanup: Lost connection');
        $logger->expects($this->never())->method('error');

        $this->assertSame(
            '1 ip_addresses rows have been deleted. The ip_addresses cleanup checked every ID up to 25000 and left out the newest 1000000 IDs.',
            $this->cleanupOn($connection, true, $logger)->deleteEventLogEntries(4, null, false, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(false), null, 2)
        );
    }

    /**
     * Logs how many rows the run deleted and up to which ID it checked when a batch fails, puts back the lock waits, then throws the batch's error on.
     *
     * @return void
     */
    public function testLogsHowFarTheRunGotWhenABatchFails(): void
    {
        $error      = new \RuntimeException('Lost connection');
        $connection = $this->scriptedConnection([
            ...self::firstBatchCalls(['50', '3600'], self::LOWER_SQL),
            ...self::failingSecondBatchCalls($error),
            ['statement', self::RESTORE_SQL, [], [], 0],
        ], 2, 1, 1);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with('The ip_addresses cleanup stopped after deleting 1 rows, with slice 1 of 1 checked up to ID 10000: Lost connection');
        $logger->expects($this->never())->method('warning');

        $this->assertSame($error, $this->thrownBy($this->cleanupOn($connection, true, $logger)));
        $this->assertSame(['statement: '.self::RESTORE_SQL], array_slice($this->events, -1));
    }

    /**
     * Throws the batch's own error, and logs a warning, when the lock waits cannot be put back after a failed batch either.
     *
     * @return void
     */
    public function testThrowsTheBatchErrorWhenTheLockWaitsCannotBePutBackEither(): void
    {
        $error      = new \RuntimeException('Lost connection');
        $connection = $this->scriptedConnection([
            ...self::firstBatchCalls(['50', '3600'], self::LOWER_SQL),
            ...self::failingSecondBatchCalls($error),
            ['statement', self::RESTORE_SQL, [], [], new \RuntimeException('Gone away')],
        ], 2, 1, 1);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with('The ip_addresses cleanup stopped after deleting 1 rows, with slice 1 of 1 checked up to ID 10000: Lost connection');
        $logger->expects($this->once())
            ->method('warning')
            ->with('The lock waits of this session could not be put back after the ip_addresses cleanup: Gone away');

        $this->assertSame($error, $this->thrownBy($this->cleanupOn($connection, true, $logger)));
    }

    /**
     * Runs the ip_addresses cleanup with a batch size of 2 and returns what it throws.
     *
     * @param EventLogCleanup $cleanup the cleanup on its scripted connection
     *
     * @return \Throwable|null the error the run throws, or null when it finishes
     */
    private function thrownBy(EventLogCleanup $cleanup): ?\Throwable
    {
        try {
            $cleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(false), null, 2);
        } catch (\Throwable $throwable) {
            return $throwable;
        }

        return null;
    }

    /**
     * Returns the calls of a run up to its first batch, which deletes the unused address 10 from the first window, after the session's waits are read and lowered.
     *
     * @param list<string> $sessionWaits the session's innodb_lock_wait_timeout and lock_wait_timeout
     * @param string       $lowerSql     the statement that lowers them
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private static function firstBatchCalls(array $sessionWaits, string $lowerSql): array
    {
        return [
            ...self::addressUserCalls(),
            ['query', 'SELECT MAX(id) FROM prefix_table_ip_addresses', [], [], '1025000'],
            ['query', self::SELECT_SQL, ['lastId' => 0, 'toId' => 10000], self::WINDOW_TYPES, ['10']],
            ['query', self::WAITS_SQL, [], [], $sessionWaits],
            ['statement', $lowerSql, [], [], 0],
            ['statement', 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED', [], [], 0],
            ['query', self::LOCK_SQL, ['batchIds' => [10]], self::BATCH_TYPES, ['10']],
            ['query', self::CHECK_SQL, ['batchIds' => [10]], self::BATCH_TYPES, ['10']],
            ...self::addressUserCalls(),
            ['query', self::DELETE_SQL, ['batchIds' => [10]], self::BATCH_TYPES, 1],
        ];
    }

    /**
     * Returns the calls of a batch in the second window whose delete fails with this error and is rolled back.
     *
     * @param \Throwable $error the error of the delete
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private static function failingSecondBatchCalls(\Throwable $error): array
    {
        return [
            ['query', self::SELECT_SQL, ['lastId' => 10000, 'toId' => 20000], self::WINDOW_TYPES, ['10010']],
            ['statement', 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED', [], [], 0],
            ['query', self::LOCK_SQL, ['batchIds' => [10010]], self::BATCH_TYPES, ['10010']],
            ['query', self::CHECK_SQL, ['batchIds' => [10010]], self::BATCH_TYPES, ['10010']],
            ...self::addressUserCalls(),
            ['query', self::DELETE_SQL, ['batchIds' => [10010]], self::BATCH_TYPES, $error],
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
