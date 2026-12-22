<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use Doctrine\DBAL\ArrayParameterType;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupRunTest extends TestCase
{
    use ScriptedConnection;

    private const HITS        = 'prefix_table_page_hits WHERE date_hit < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';
    private const STATS       = 'prefix_table_email_stats LEFT JOIN prefix_table_emails ON prefix_table_email_stats.email_id = prefix_table_emails.id WHERE (prefix_table_emails.is_published = 0 OR prefix_table_emails.publish_down < DATE_SUB(NOW(),INTERVAL :daysOld DAY) OR prefix_table_email_stats.email_id IS NULL) AND prefix_table_email_stats.date_sent < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';
    private const KEPT        = ' AND (prefix_table_email_stats.email_id IS NULL OR prefix_table_email_stats.email_id NOT IN (:keptFamilyEmailIds))';
    private const DEVICES     = 'prefix_table_email_stats_devices WHERE prefix_table_email_stats_devices.date_opened < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';
    private const TOKENS      = 'prefix_table_email_stats  WHERE date_sent < DATE_SUB(NOW(),INTERVAL :daysOld DAY) AND tokens IS NOT NULL';
    private const CONTACTS    = 'prefix_table_leads WHERE prefix_table_leads.date_identified IS NULL AND prefix_table_leads.last_active IS NULL AND prefix_table_leads.date_added < DATE_SUB(NOW(),INTERVAL :daysOld DAY) AND (prefix_table_leads.email IS NULL OR OCTET_LENGTH(CAST(prefix_table_leads.email AS CHAR)) = 0)';
    private const KEYS_SQL    = 'SELECT k.TABLE_NAME AS child_table, k.COLUMN_NAME AS child_column, k.REFERENCED_COLUMN_NAME AS referenced_column, r.DELETE_RULE AS delete_rule, k.CONSTRAINT_SCHEMA = DATABASE() AS same_schema FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :table ORDER BY k.TABLE_NAME, k.COLUMN_NAME';
    private const COLUMNS_SQL = "SELECT CONCAT_WS(' ', COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, CHARACTER_SET_NAME, COLLATION_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table ORDER BY ORDINAL_POSITION";
    private const IP_KEYS     = 'SELECT k.TABLE_SCHEMA = k.REFERENCED_TABLE_SCHEMA AS same_database, k.TABLE_SCHEMA AS child_schema, k.TABLE_NAME AS child_table, k.COLUMN_NAME AS child_column, k.REFERENCED_COLUMN_NAME AS referenced_column FROM information_schema.KEY_COLUMN_USAGE k WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :table';
    private const IP_TABLES   = "SELECT c.TABLE_NAME AS table_name, c.COLUMN_NAME AS column_name FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE' AND c.COLUMN_NAME IN (:columns)";
    private const IP_UNUSED   = 'NOT EXISTS (SELECT 1 FROM prefix_table_page_hits u WHERE u.ip_id = a.id)';
    private const IP_COLUMNS  = 'SELECT DISTINCT k.COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE k WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = :table AND k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :addresses ORDER BY k.COLUMN_NAME';
    private const DAYS        = ['daysOld' => \PDO::PARAM_INT];
    private const NAME_TYPES  = ['table' => \PDO::PARAM_STR];
    private const BATCH_TYPES = ['batchIds' => ArrayParameterType::INTEGER];

    /**
     * Says the plugin is off, and touches nothing, when it is not published.
     *
     * @return void
     */
    public function testSaysThePluginIsOffWithoutTouchingTheDatabase(): void
    {
        $this->assertSame(
            'Mautic Housekeeping is currently not enabled. To use it, please enable the plugin in your Mautic plugin management.',
            $this->cleanupOn($this->scriptedConnection([], 0, 0, 0), false)->deleteEventLogEntries(4, null, true, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false))
        );
    }

    /**
     * Keeps the default age when the run asks for 365 days.
     *
     * @return void
     */
    public function testKeepsTheDefaultAgeOf365Days(): void
    {
        $connection = $this->scriptedConnection([
            ['query', 'SELECT COUNT(1) as cnt FROM '.self::HITS, ['daysOld' => 365], self::DAYS, 0],
        ], 1, 1, 0);

        $this->assertSame(
            '0 page_hits rows would have been deleted. This is a dry run.',
            $this->cleanupOn($connection)->deleteEventLogEntries(365, null, true, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false))
        );
    }

    /**
     * Adds the excluded emails to the stats, the tokens and the devices, before the condition that keeps whole families.
     *
     * @return void
     */
    public function testExcludesTheEmailsBeforeTheKeptFamilies(): void
    {
        $excluded   = ['daysOld' => 4, 'excludeEmailIds' => [3]];
        $types      = self::DAYS + ['excludeEmailIds' => ArrayParameterType::INTEGER];
        $statsWhere = self::STATS.' AND (prefix_table_email_stats.email_id IS NULL OR prefix_table_email_stats.email_id NOT IN (:excludeEmailIds))'.self::KEPT;
        $connection = $this->scriptedConnection([
            ['query', 'SELECT DISTINCT prefix_table_email_stats.email_id FROM '.$statsWhere, $excluded + ['keptFamilyEmailIds' => [0]], $types + ['keptFamilyEmailIds' => ArrayParameterType::INTEGER], []],
            ['query', 'SELECT COUNT(1) as cnt FROM '.self::TOKENS.' AND (prefix_table_email_stats.email_id IS NULL OR prefix_table_email_stats.email_id NOT IN (:excludeEmailIds))', $excluded, $types, '1'],
            ['query', 'SELECT COUNT(1) as cnt FROM '.self::DEVICES.' AND prefix_table_email_stats_devices.stat_id NOT IN (SELECT id FROM prefix_table_email_stats WHERE email_id IN (:excludeEmailIds))', $excluded, $types, '2'],
            ['query', 'SELECT COUNT(1) as cnt FROM '.$statsWhere, $excluded + ['keptFamilyEmailIds' => [0]], $types + ['keptFamilyEmailIds' => ArrayParameterType::INTEGER], '3'],
        ], 1, 1, 0);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->setUnlinkSegments(true);

        $this->assertSame(
            '2 email_stats_devices and 3 email_stats rows would have been deleted. 1 email_stats_tokens will be set to NULL. 0 segment links of 0 emails would be removed. This is a dry run.',
            $cleanup->deleteEventLogEntries(4, null, true, [EventLogCleanup::EMAIL_STATS => true, EventLogCleanup::EMAIL_STATS_TOKENS => true], $this->scriptedOutput(false), [3])
        );
    }

    /**
     * Rejects, before anything is read, the first option that cannot work without a batch size.
     *
     * @dataProvider missingBatchSizeProvider
     *
     * @param non-empty-array<string, bool> $operations the operations of the run
     * @param int|null                      $maxRows    the row limit
     * @param bool                          $archive    true to ask for the archive
     * @param bool                          $unlink     true to ask for the segment unlink
     * @param string                        $message    the error the run stops with
     *
     * @return void
     */
    #[DataProvider('missingBatchSizeProvider')]
    public function testRejectsTheFirstOptionThatNeedsABatchSize(array $operations, ?int $maxRows, bool $archive, bool $unlink, string $message): void
    {
        $cleanup = $this->cleanupOn($this->scriptedConnection([], 0, 0, 0));
        $cleanup->setUnlinkSegments($unlink);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $cleanup->deleteEventLogEntries(4, null, false, $operations, $this->scriptedOutput(false), null, null, $maxRows, $archive);
    }

    /**
     * Returns runs without a batch size, from the first check to the last, with the error each one stops with.
     *
     * @return \Generator<string, array{non-empty-array<string, bool>, int|null, bool, bool, string}>
     */
    public static function missingBatchSizeProvider(): \Generator
    {
        $all = [EventLogCleanup::EMAIL_STATS => true, EventLogCleanup::ANONYMOUS_CONTACTS => true, EventLogCleanup::IP_ADDRESSES => true];

        yield 'a row limit of 0' => [$all, 0, true, true, 'A row limit must be greater than 0.'];
        yield 'a row limit' => [$all, 5, false, true, 'A row limit and an archive need a batch size.'];
        yield 'the archive' => [$all, null, true, true, 'A row limit and an archive need a batch size.'];
        yield 'the ip_addresses cleanup' => [$all, null, false, true, 'The ip_addresses cleanup needs a batch size.'];
        yield 'the segment unlink' => [[EventLogCleanup::EMAIL_STATS => true, EventLogCleanup::ANONYMOUS_CONTACTS => true], null, false, true, 'Removing the segments needs a batch size.'];
        yield 'the anonymous contacts cleanup' => [[EventLogCleanup::EMAIL_STATS => true, EventLogCleanup::ANONYMOUS_CONTACTS => true], null, false, false, 'The anonymous contacts cleanup needs a batch size.'];
    }

    /**
     * Rolls the single transaction back once, and throws the same error, when its commit fails.
     *
     * @return void
     */
    public function testRollsBackOnceWhenTheSingleTransactionFailsToCommit(): void
    {
        $error      = new \RuntimeException('Lost connection');
        $connection = $this->scriptedConnection([
            ['query', 'DELETE LOW_PRIORITY prefix_table_page_hits FROM '.self::HITS, ['daysOld' => 4], self::DAYS, 1],
        ], 1, 1, 1, $error);

        $this->expectExceptionObject($error);

        $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false));
    }

    /**
     * Throws the error of a failed count of a dry run, with no roll back.
     *
     * @return void
     */
    public function testThrowsAFailedDryRunCountWithNoRollBack(): void
    {
        $error      = new \RuntimeException('Lost connection');
        $connection = $this->scriptedConnection([
            ['query', 'SELECT COUNT(1) as cnt FROM '.self::HITS, ['daysOld' => 4], self::DAYS, $error],
        ], 1, 0, 0);

        $this->expectExceptionObject($error);

        $this->cleanupOn($connection)->deleteEventLogEntries(4, null, true, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false));
    }

    /**
     * Orders the sentences of a dry run: the counts, the segment links, the cascade, the rows below it, then the dry run.
     *
     * @return void
     */
    public function testOrdersTheSentencesOfADryRun(): void
    {
        $childRows  = 'prefix_table_lead_notes WHERE prefix_table_lead_notes.lead_id IN (SELECT prefix_table_leads.id FROM '.self::CONTACTS.')';
        $tagKeys    = [['child_table' => 'prefix_table_note_tags', 'child_column' => 'note_id', 'referenced_column' => 'id', 'delete_rule' => 'RESTRICT', 'same_schema' => '1']];
        $noteKeys   = [['child_table' => 'prefix_table_lead_notes', 'child_column' => 'lead_id', 'referenced_column' => 'id', 'delete_rule' => 'CASCADE', 'same_schema' => '1']];
        $kept       = ['daysOld' => 30, 'keptFamilyEmailIds' => [0]];
        $keptTypes  = self::DAYS + ['keptFamilyEmailIds' => ArrayParameterType::INTEGER];
        $connection = $this->scriptedConnection([
            ['query', 'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table', ['table' => 'prefix_table_leads'], self::NAME_TYPES, ['id', 'email']],
            ['query', "SELECT alias FROM prefix_table_lead_fields WHERE object = 'lead' AND is_unique_identifer = 1", [], [], []],
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_leads'], self::NAME_TYPES, $noteKeys],
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_lead_notes'], self::NAME_TYPES, $tagKeys],
            ['query', 'SELECT DISTINCT prefix_table_email_stats.email_id FROM '.self::STATS.self::KEPT, $kept, $keptTypes, []],
            ['query', 'SELECT COUNT(1) as cnt FROM '.self::CONTACTS, ['daysOld' => 30], self::DAYS, '4'],
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_leads'], self::NAME_TYPES, $noteKeys],
            ['query', 'SELECT COUNT(*) FROM '.$childRows, ['daysOld' => 30], self::DAYS, '2'],
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_lead_notes'], self::NAME_TYPES, $tagKeys],
            ['query', 'SELECT COUNT(*) FROM prefix_table_note_tags WHERE prefix_table_note_tags.note_id IN (SELECT prefix_table_lead_notes.id FROM '.$childRows.')', ['daysOld' => 30], self::DAYS, '1'],
            ['query', 'SELECT COUNT(1) as cnt FROM '.self::DEVICES, ['daysOld' => 30], self::DAYS, 0],
            ['query', 'SELECT COUNT(1) as cnt FROM '.self::STATS.self::KEPT, $kept, $keptTypes, '3'],
        ], 1, 1, 0);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->setUnlinkSegments(true);

        $this->assertSame(
            '4 leads, 0 email_stats_devices and 3 email_stats rows would have been deleted. 0 segment links of 0 emails would be removed. With the contacts, the cascade would remove 2 lead_notes rows. 1 note_tags rows point at those rows, so a run with --archive would stop, and a run without it would remove or change them, or stop where their key blocks the delete. This is a dry run.',
            $cleanup->deleteEventLogEntries(30, null, true, [EventLogCleanup::EMAIL_STATS => true, EventLogCleanup::ANONYMOUS_CONTACTS => true], $this->scriptedOutput(false))
        );
    }

    /**
     * Orders the notes of a batched run: the archive, the row limit, then what the ip_addresses cleanup checked, which ran last and reached the limit.
     *
     * @return void
     */
    public function testOrdersTheNotesOfABatchedRun(): void
    {
        $range      = ['daysOld' => 4, 'fromId' => 3, 'toId' => 3];
        $rangeTypes = self::DAYS + ['fromId' => \PDO::PARAM_INT, 'toId' => \PDO::PARAM_INT];
        $connection = $this->scriptedConnection([
            ['query', 'SELECT MIN(id), MAX(id) FROM prefix_table_page_hits', [], [], [null, null]],
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_page_hits'], self::NAME_TYPES, []],
            ...self::archiveCreationCalls('page_hits'),
            ['query', 'SELECT prefix_table_page_hits.id FROM '.self::HITS.' AND prefix_table_page_hits.id > :lastId ORDER BY prefix_table_page_hits.id LIMIT 2', ['daysOld' => 4, 'lastId' => 0], self::DAYS + ['lastId' => \PDO::PARAM_INT], ['3']],
            ['query', 'SELECT prefix_table_page_hits.id FROM '.self::HITS.' AND prefix_table_page_hits.id BETWEEN :fromId AND :toId ORDER BY prefix_table_page_hits.id FOR UPDATE', $range, $rangeTypes, ['3']],
            ['query', 'INSERT INTO prefix_table_housekeeping_archive_page_hits SELECT prefix_table_page_hits.* FROM '.self::HITS.' AND prefix_table_page_hits.id BETWEEN :fromId AND :toId', $range, $rangeTypes, 1],
            ['query', 'DELETE LOW_PRIORITY prefix_table_page_hits FROM '.self::HITS.' AND prefix_table_page_hits.id BETWEEN :fromId AND :toId', $range, $rangeTypes, 1],
            ...self::archiveCreationCalls('ip_addresses'),
            ...self::addressUsersRead(),
            ['query', 'SELECT MAX(id) FROM prefix_table_ip_addresses', [], [], '1025000'],
            ['query', 'SELECT a.id FROM prefix_table_ip_addresses a WHERE a.id > :lastId AND a.id <= :toId AND '.self::IP_UNUSED.' ORDER BY a.id LIMIT 1', ['lastId' => 0, 'toId' => 10000], ['lastId' => \PDO::PARAM_INT, 'toId' => \PDO::PARAM_INT], ['10']],
            ['query', 'SELECT @@SESSION.innodb_lock_wait_timeout, @@SESSION.lock_wait_timeout', [], [], ['50', '3600']],
            ['statement', 'SET SESSION innodb_lock_wait_timeout = 30, lock_wait_timeout = 30', [], [], 0],
            ['statement', 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED', [], [], 0],
            ['query', 'SELECT id FROM prefix_table_ip_addresses WHERE id IN (:batchIds) ORDER BY id FOR UPDATE SKIP LOCKED', ['batchIds' => [10]], self::BATCH_TYPES, ['10']],
            ['query', 'SELECT a.id FROM prefix_table_ip_addresses a WHERE a.id IN (:batchIds) AND '.self::IP_UNUSED.' ORDER BY a.id', ['batchIds' => [10]], self::BATCH_TYPES, ['10']],
            ...self::addressUsersRead(),
            ['query', 'INSERT INTO prefix_table_housekeeping_archive_ip_addresses SELECT prefix_table_ip_addresses.* FROM prefix_table_ip_addresses WHERE prefix_table_ip_addresses.id IN (:batchIds)', ['batchIds' => [10]], self::BATCH_TYPES, 1],
            ['query', 'DELETE LOW_PRIORITY FROM prefix_table_ip_addresses WHERE prefix_table_ip_addresses.id IN (:batchIds)', ['batchIds' => [10]], self::BATCH_TYPES, 1],
            ['statement', 'SET SESSION innodb_lock_wait_timeout = 50, lock_wait_timeout = 3600', [], [], 0],
        ], 2, 2, 0);

        $this->assertSame(
            '1 page_hits and 1 ip_addresses rows have been deleted. Every deleted or changed row was copied to a housekeeping_archive_ table first. Stopped at the limit of 2 rows for this run. Any rows left wait for the next run. The ip_addresses cleanup stopped at ID 10, before it checked every ID up to 25000.',
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true, EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(false), null, 2, 2, true)
        );
    }

    /**
     * Starts a run that only changes tokens with the space before its sentence.
     *
     * @return void
     */
    public function testStartsATokensOnlyRunWithASpace(): void
    {
        $connection = $this->scriptedConnection([
            ['query', 'SELECT COUNT(1) as cnt FROM '.self::TOKENS, ['daysOld' => 4], self::DAYS, '1'],
        ], 1, 1, 0);

        $this->assertSame(
            ' 1 email_stats_tokens will be set to NULL. This is a dry run.',
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, true, [EventLogCleanup::EMAIL_STATS_TOKENS => true], $this->scriptedOutput(false))
        );
    }

    /**
     * Returns the calls that find no address column to index in an archive table, create it, and compare its columns with its source.
     *
     * @param string $table the source table, without the prefix
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private static function archiveCreationCalls(string $table): array
    {
        return [
            ['query', self::IP_COLUMNS, ['table' => 'prefix_table_'.$table, 'addresses' => 'prefix_table_ip_addresses'], ['table' => \PDO::PARAM_STR, 'addresses' => \PDO::PARAM_STR], []],
            ['query', 'CREATE TABLE IF NOT EXISTS prefix_table_housekeeping_archive_'.$table.' SELECT * FROM prefix_table_'.$table.' LIMIT 0', [], [], null],
            ['query', self::COLUMNS_SQL, ['table' => 'prefix_table_housekeeping_archive_'.$table], self::NAME_TYPES, ['id']],
            ['query', self::COLUMNS_SQL, ['table' => 'prefix_table_'.$table], self::NAME_TYPES, ['id']],
        ];
    }

    /**
     * Returns the calls that read page_hits as the only table that uses an address.
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private static function addressUsersRead(): array
    {
        return [
            ['query', self::IP_KEYS, ['table' => 'prefix_table_ip_addresses'], self::NAME_TYPES, [
                ['same_database' => '1', 'child_schema' => 'mautic', 'child_table' => 'prefix_table_page_hits', 'child_column' => 'ip_id', 'referenced_column' => 'id'],
            ]],
            ['query', self::IP_TABLES, ['columns' => ['ip_id']], ['columns' => ArrayParameterType::STRING], [
                ['table_name' => 'prefix_table_page_hits', 'column_name' => 'ip_id'],
            ]],
        ];
    }
}
