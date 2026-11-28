<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class EventLogCleanupNameValuesTest extends TestCase
{
    use ScriptedConnection;

    private const NAME_TYPES      = ['table' => \PDO::PARAM_STR];
    private const RANGE_HITS      = 'SELECT MIN(id), MAX(id) FROM prefix_table_page_hits';
    private const CONTACT_COLUMNS = 'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table';
    private const IDENTIFIERS     = "SELECT alias FROM prefix_table_lead_fields WHERE object = 'lead' AND is_unique_identifer = 1";
    private const KEYS_SQL        = 'SELECT k.TABLE_NAME AS child_table, k.COLUMN_NAME AS child_column, k.REFERENCED_COLUMN_NAME AS referenced_column, r.DELETE_RULE AS delete_rule, k.CONSTRAINT_SCHEMA = DATABASE() AS same_schema FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :table ORDER BY k.TABLE_NAME, k.COLUMN_NAME';
    private const OPTIMIZE        = 'OPTIMIZE TABLE `prefix_table_leads`, `prefix_table_page_hits`';

    /**
     * Optimizes every table the database lists in one statement, reads its whole answer, and prints the statement when verbose.
     *
     * @return void
     */
    public function testOptimizesEveryTableTheDatabaseLists(): void
    {
        $connection = $this->scriptedConnection([
            ['query', 'SHOW TABLES', [], [], ['prefix_table_leads', 'prefix_table_page_hits']],
            ['query', self::OPTIMIZE, [], [], []],
        ], 0, 0, 0);

        $this->assertSame('All tables have been optimized.', $this->cleanupOn($connection)->optimizeTables($this->scriptedOutput(true)));
        $this->assertSame([
            'query: SHOW TABLES',
            'line: Optimizing 2 tables...',
            'line: '.self::OPTIMIZE,
            'query: '.self::OPTIMIZE,
        ], $this->events);
    }

    /**
     * Says so when the database lists no table, and optimizes nothing.
     *
     * @return void
     */
    public function testSaysWhenTheDatabaseListsNoTable(): void
    {
        $connection = $this->scriptedConnection([
            ['query', 'SHOW TABLES', [], [], []],
        ], 0, 0, 0);

        $this->assertSame('No tables found to optimize.', $this->cleanupOn($connection)->optimizeTables($this->scriptedOutput(true)));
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
            ['query', 'SHOW TABLES', [], [], ['prefix_table_leads', 'prefix_table_page_hits']],
            ['query', self::OPTIMIZE, [], [], $error],
        ], 0, 0, 0);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with('Table optimization failed: Lost connection');

        $this->expectExceptionObject($error);

        $this->cleanupOn($connection, true, $logger)->optimizeTables($this->scriptedOutput(false));
    }

    /**
     * Rejects an identifier field that has no column in leads, before anything is counted.
     *
     * @return void
     */
    public function testRejectsAnIdentifierFieldWithNoColumn(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::CONTACT_COLUMNS, ['table' => 'prefix_table_leads'], self::NAME_TYPES, ['id', 'email']],
            ['query', self::IDENTIFIERS, [], [], ['phone']],
        ], 0, 0, 0);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot tell anonymous contacts apart, because the identifier field phone has no column in prefix_table_leads.');

        $this->cleanupOn($connection)->deleteEventLogEntries(30, null, true, [EventLogCleanup::ANONYMOUS_CONTACTS => true], $this->scriptedOutput(false));
    }

    /**
     * Rejects a key to leads that does not point at its id, before anything is counted.
     *
     * @return void
     */
    public function testRejectsAKeyToLeadsThatIsNotOnItsId(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::CONTACT_COLUMNS, ['table' => 'prefix_table_leads'], self::NAME_TYPES, ['id', 'email']],
            ['query', self::IDENTIFIERS, [], [], []],
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_leads'], self::NAME_TYPES, [
                ['child_table' => 'prefix_table_page_hits', 'child_column' => 'lead_code', 'referenced_column' => 'code', 'delete_rule' => 'NO ACTION', 'same_schema' => '1'],
            ]],
        ], 0, 0, 0);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot delete anonymous contacts, because prefix_table_page_hits points at prefix_table_leads through code, not its id.');

        $this->cleanupOn($connection)->deleteEventLogEntries(30, null, true, [EventLogCleanup::ANONYMOUS_CONTACTS => true], $this->scriptedOutput(false));
    }

    /**
     * Rejects an archived delete that a key would change through SET DEFAULT, before anything is created.
     *
     * @return void
     */
    public function testRejectsAnArchiveThatAKeySetsToItsDefault(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::RANGE_HITS, [], [], [null, null]],
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_page_hits'], self::NAME_TYPES, [
                ['child_table' => 'prefix_table_hit_notes', 'child_column' => 'hit_id', 'referenced_column' => 'id', 'delete_rule' => 'SET DEFAULT', 'same_schema' => '1'],
            ]],
        ], 0, 0, 0);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot archive prefix_table_page_hits, because a delete there changes prefix_table_hit_notes through SET DEFAULT.');

        $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false), null, 2, null, true);
    }

    /**
     * Stops before the optimization, and logs it, when the database lists a table with no name.
     *
     * @group new-rejection
     *
     * @return void
     */
    #[Group('new-rejection')]
    public function testStopsOnATableListedWithNoName(): void
    {
        $connection = $this->scriptedConnection([
            ['query', 'SHOW TABLES', [], [], ['prefix_table_leads', null]],
        ], 0, 0, 0);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with('Table optimization failed: The database returned null where text was expected.');

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The database returned null where text was expected.');

        $this->cleanupOn($connection, true, $logger)->optimizeTables($this->scriptedOutput(false));
    }

    /**
     * Stops before anything is created when a key names its table with something other than text.
     *
     * @group new-rejection
     *
     * @return void
     */
    #[Group('new-rejection')]
    public function testStopsOnAKeyWhoseTableIsNotText(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::RANGE_HITS, [], [], [null, null]],
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_page_hits'], self::NAME_TYPES, [
                ['child_table' => 5, 'child_column' => 'hit_id', 'referenced_column' => 'id', 'delete_rule' => 'CASCADE', 'same_schema' => '1'],
            ]],
        ], 0, 0, 0);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The database returned int where text was expected.');

        $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false), null, 2, null, true);
    }
}
