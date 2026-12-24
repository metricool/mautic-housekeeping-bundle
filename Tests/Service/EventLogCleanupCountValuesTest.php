<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use Doctrine\DBAL\ArrayParameterType;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupCountValuesTest extends TestCase
{
    use ScriptedConnection;

    private const HITS        = 'prefix_table_page_hits WHERE date_hit < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';
    private const RANGE_HITS  = 'SELECT MIN(id), MAX(id) FROM prefix_table_page_hits';
    private const PROBE_HITS  = 'SELECT date_hit >= DATE_SUB(NOW(),INTERVAL :daysOld DAY) FROM prefix_table_page_hits WHERE id >= :probeId ORDER BY id LIMIT 1';
    private const PROBE_TYPES = ['daysOld' => \PDO::PARAM_INT, 'probeId' => \PDO::PARAM_INT];
    private const LIST_TYPES  = ['daysOld' => \PDO::PARAM_INT, 'lastId' => \PDO::PARAM_INT];
    private const RANGE_TYPES = ['daysOld' => \PDO::PARAM_INT, 'fromId' => \PDO::PARAM_INT, 'toId' => \PDO::PARAM_INT];
    private const NAME_TYPES  = ['table' => \PDO::PARAM_STR];
    private const BATCH_TYPES = ['batchIds' => ArrayParameterType::INTEGER];
    private const KEYS_SQL    = 'SELECT k.TABLE_NAME AS child_table, k.COLUMN_NAME AS child_column, k.REFERENCED_COLUMN_NAME AS referenced_column, r.DELETE_RULE AS delete_rule, k.CONSTRAINT_SCHEMA = DATABASE() AS same_schema FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :table ORDER BY k.TABLE_NAME, k.COLUMN_NAME';
    private const COLUMNS_SQL = "SELECT CONCAT_WS(' ', COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, CHARACTER_SET_NAME, COLLATION_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table ORDER BY ORDINAL_POSITION";
    private const IP_COLUMNS  = 'SELECT DISTINCT k.COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE k WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = :table AND k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :addresses ORDER BY k.COLUMN_NAME';

    /**
     * Reads a dry-run count that the database returns as text as the number it holds.
     *
     * @return void
     */
    public function testReadsADryRunCountGivenAsText(): void
    {
        $connection = $this->scriptedConnection([
            ['query', 'SELECT COUNT(1) as cnt FROM '.self::HITS, ['daysOld' => 4], ['daysOld' => \PDO::PARAM_INT], '57'],
        ], 1, 1, 0);

        $this->assertSame(
            '57 page_hits rows would have been deleted. This is a dry run.',
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, true, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false))
        );
    }

    /**
     * Finds the same first newer ID when the range and the probes come back as text.
     *
     * @return void
     */
    public function testFindsTheSameBoundFromRangeAndProbesGivenAsText(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::RANGE_HITS, [], [], ['1', '8']],
            ['query', self::PROBE_HITS, ['daysOld' => 4, 'probeId' => 4], self::PROBE_TYPES, '0'],
            ['query', self::PROBE_HITS, ['daysOld' => 4, 'probeId' => 6], self::PROBE_TYPES, '1'],
            ['query', self::PROBE_HITS, ['daysOld' => 4, 'probeId' => 5], self::PROBE_TYPES, '0'],
            ['query', self::PROBE_HITS, ['daysOld' => 4, 'probeId' => 6], self::PROBE_TYPES, '1'],
            ['query', 'SELECT prefix_table_page_hits.id FROM '.self::HITS.' AND prefix_table_page_hits.id > :lastId AND prefix_table_page_hits.id < 6 ORDER BY prefix_table_page_hits.id LIMIT 2', ['daysOld' => 4, 'lastId' => 0], self::LIST_TYPES, ['3']],
            ['query', 'SELECT prefix_table_page_hits.id FROM '.self::HITS.' AND prefix_table_page_hits.id BETWEEN :fromId AND :toId ORDER BY prefix_table_page_hits.id FOR UPDATE', ['daysOld' => 4, 'fromId' => 3, 'toId' => 3], self::RANGE_TYPES, ['3']],
            ['query', 'DELETE LOW_PRIORITY prefix_table_page_hits FROM '.self::HITS.' AND prefix_table_page_hits.id BETWEEN :fromId AND :toId', ['daysOld' => 4, 'fromId' => 3, 'toId' => 3], self::RANGE_TYPES, 1],
        ], 1, 1, 0);

        $this->assertSame(
            '1 page_hits rows have been deleted.',
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false), null, 2)
        );
    }

    /**
     * Selects with no bound and probes nothing when the range read finds no row at all.
     *
     * @return void
     */
    public function testSelectsWithNoBoundWhenTheRangeReadFindsNoRow(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::RANGE_HITS, [], [], false],
            ['query', 'SELECT prefix_table_page_hits.id FROM '.self::HITS.' AND prefix_table_page_hits.id > :lastId ORDER BY prefix_table_page_hits.id LIMIT 2', ['daysOld' => 4, 'lastId' => 0], self::LIST_TYPES, []],
        ], 0, 0, 0);

        $this->assertSame(
            '0 page_hits rows have been deleted.',
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false), null, 2)
        );
    }

    /**
     * Passes the contact check and the child copy check of an archived anonymous contacts batch when their counts come back as text.
     *
     * @return void
     */
    public function testChecksAnArchivedContactBatchWithCountsGivenAsText(): void
    {
        $contacts = 'prefix_table_leads WHERE prefix_table_leads.date_identified IS NULL AND prefix_table_leads.last_active IS NULL AND prefix_table_leads.date_added < DATE_SUB(NOW(),INTERVAL :daysOld DAY) AND (prefix_table_leads.email IS NULL OR OCTET_LENGTH(CAST(prefix_table_leads.email AS CHAR)) = 0) AND NOT EXISTS (SELECT 1 FROM prefix_table_page_hits WHERE prefix_table_page_hits.lead_id = prefix_table_leads.id)';
        $range    = ['daysOld' => 30, 'fromId' => 3, 'toId' => 3];
        $keys     = [
            ['child_table' => 'prefix_table_lead_notes', 'child_column' => 'lead_id', 'referenced_column' => 'id', 'delete_rule' => 'CASCADE', 'same_schema' => '1'],
            ['child_table' => 'prefix_table_page_hits', 'child_column' => 'lead_id', 'referenced_column' => 'id', 'delete_rule' => 'NO ACTION', 'same_schema' => '1'],
        ];

        $connection = $this->scriptedConnection([
            ['query', 'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table', ['table' => 'prefix_table_leads'], self::NAME_TYPES, ['id', 'email']],
            ['query', "SELECT alias FROM prefix_table_lead_fields WHERE object = 'lead' AND is_unique_identifer = 1", [], [], []],
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_leads'], self::NAME_TYPES, $keys],
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_lead_notes'], self::NAME_TYPES, []],
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_leads'], self::NAME_TYPES, $keys],
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_lead_notes'], self::NAME_TYPES, []],
            ['query', self::IP_COLUMNS, ['table' => 'prefix_table_lead_notes', 'addresses' => 'prefix_table_ip_addresses'], ['table' => \PDO::PARAM_STR, 'addresses' => \PDO::PARAM_STR], []],
            ['query', 'CREATE TABLE IF NOT EXISTS prefix_table_housekeeping_archive_lead_notes SELECT * FROM prefix_table_lead_notes LIMIT 0', [], [], null],
            ['query', self::COLUMNS_SQL, ['table' => 'prefix_table_housekeeping_archive_lead_notes'], self::NAME_TYPES, ['id', 'lead_id']],
            ['query', self::COLUMNS_SQL, ['table' => 'prefix_table_lead_notes'], self::NAME_TYPES, ['id', 'lead_id']],
            ['query', self::IP_COLUMNS, ['table' => 'prefix_table_leads', 'addresses' => 'prefix_table_ip_addresses'], ['table' => \PDO::PARAM_STR, 'addresses' => \PDO::PARAM_STR], []],
            ['query', 'CREATE TABLE IF NOT EXISTS prefix_table_housekeeping_archive_leads SELECT * FROM prefix_table_leads LIMIT 0', [], [], null],
            ['query', self::COLUMNS_SQL, ['table' => 'prefix_table_housekeeping_archive_leads'], self::NAME_TYPES, ['id', 'email']],
            ['query', self::COLUMNS_SQL, ['table' => 'prefix_table_leads'], self::NAME_TYPES, ['id', 'email']],
            ['query', 'SELECT prefix_table_leads.id FROM '.$contacts.' AND prefix_table_leads.id > :lastId ORDER BY prefix_table_leads.id LIMIT 2', ['daysOld' => 30, 'lastId' => 0], self::LIST_TYPES, ['3']],
            ['statement', 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED', [], [], 0],
            ['query', 'SELECT prefix_table_leads.id FROM '.$contacts.' AND prefix_table_leads.id BETWEEN :fromId AND :toId ORDER BY prefix_table_leads.id FOR UPDATE', $range, self::RANGE_TYPES, ['3']],
            ['query', 'SELECT COUNT(*) FROM prefix_table_page_hits WHERE lead_id IN (:batchIds)', ['batchIds' => [3]], self::BATCH_TYPES, '0'],
            ['query', 'SELECT COUNT(*) FROM prefix_table_lead_notes WHERE lead_id IN (:batchIds) FOR UPDATE', ['batchIds' => [3]], self::BATCH_TYPES, '2'],
            ['query', 'INSERT INTO prefix_table_housekeeping_archive_lead_notes SELECT * FROM prefix_table_lead_notes WHERE lead_id IN (:batchIds)', ['batchIds' => [3]], self::BATCH_TYPES, 2],
            ['query', 'INSERT INTO prefix_table_housekeeping_archive_leads SELECT prefix_table_leads.* FROM '.$contacts.' AND prefix_table_leads.id BETWEEN :fromId AND :toId', $range, self::RANGE_TYPES, 1],
            ['query', 'DELETE LOW_PRIORITY prefix_table_leads FROM '.$contacts.' AND prefix_table_leads.id BETWEEN :fromId AND :toId', $range, self::RANGE_TYPES, 1],
        ], 1, 1, 0);

        $this->assertSame(
            '1 leads rows have been deleted. With the contacts, the cascade removed 2 lead_notes rows. Every deleted or changed row was copied to a housekeeping_archive_ table first.',
            $this->cleanupOn($connection)->deleteEventLogEntries(30, null, false, [EventLogCleanup::ANONYMOUS_CONTACTS => true], $this->scriptedOutput(false), null, 2, null, true)
        );
    }

    /**
     * Stops before any batch is locked when the select returns an ID that is not a whole number.
     *
     * @group new-rejection
     *
     * @return void
     */
    #[Group('new-rejection')]
    public function testStopsBeforeAnyLockOnASelectedIdThatIsNotANumber(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::RANGE_HITS, [], [], [null, null]],
            ['query', 'SELECT prefix_table_page_hits.id FROM '.self::HITS.' AND prefix_table_page_hits.id > :lastId ORDER BY prefix_table_page_hits.id LIMIT 2', ['daysOld' => 4, 'lastId' => 0], self::LIST_TYPES, ['x']],
        ], 0, 0, 0);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The database returned string where a whole number was expected.');

        $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false), null, 2);
    }

    /**
     * Stops the search for the first newer ID on a probe that is neither 1, 0 nor NULL.
     *
     * @group new-rejection
     *
     * @return void
     */
    #[Group('new-rejection')]
    public function testStopsOnAProbeThatIsNotAFlag(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::RANGE_HITS, [], [], ['1', '8']],
            ['query', self::PROBE_HITS, ['daysOld' => 4, 'probeId' => 4], self::PROBE_TYPES, 'yes'],
        ], 0, 0, 0);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The database returned string where 1, 0 or NULL was expected.');

        $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false), null, 2);
    }

    /**
     * Stops a dry run whose count comes back as NULL, inside the dry run's transaction and without a roll back.
     *
     * @group new-rejection
     *
     * @return void
     */
    #[Group('new-rejection')]
    public function testStopsADryRunWhoseCountIsNull(): void
    {
        $connection = $this->scriptedConnection([
            ['query', 'SELECT COUNT(1) as cnt FROM '.self::HITS, ['daysOld' => 4], ['daysOld' => \PDO::PARAM_INT], null],
        ], 1, 0, 0);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The database returned null where a whole number was expected.');

        $this->cleanupOn($connection)->deleteEventLogEntries(4, null, true, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false));
    }
}
