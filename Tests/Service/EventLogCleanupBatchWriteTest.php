<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use Doctrine\DBAL\ArrayParameterType;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupBatchWriteTest extends TestCase
{
    use ScriptedConnection;

    private const KEYS_SQL        = 'SELECT k.TABLE_NAME AS child_table, k.COLUMN_NAME AS child_column, k.REFERENCED_COLUMN_NAME AS referenced_column, r.DELETE_RULE AS delete_rule, k.CONSTRAINT_SCHEMA = DATABASE() AS same_schema FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :table ORDER BY k.TABLE_NAME, k.COLUMN_NAME';
    private const COLUMNS_SQL     = "SELECT CONCAT_WS(' ', COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, CHARACTER_SET_NAME, COLLATION_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table ORDER BY ORDINAL_POSITION";
    private const IP_COLUMNS_SQL  = 'SELECT DISTINCT k.COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE k WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = :table AND k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :addresses ORDER BY k.COLUMN_NAME';
    private const CONTACT_COLUMNS = 'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table';
    private const IDENTIFIERS     = "SELECT alias FROM prefix_table_lead_fields WHERE object = 'lead' AND is_unique_identifer = 1";
    private const ISOLATION       = 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED';
    private const CONTACTS        = 'prefix_table_leads WHERE prefix_table_leads.date_identified IS NULL AND prefix_table_leads.last_active IS NULL AND prefix_table_leads.date_added < DATE_SUB(NOW(),INTERVAL :daysOld DAY) AND (prefix_table_leads.email IS NULL OR OCTET_LENGTH(CAST(prefix_table_leads.email AS CHAR)) = 0)';
    private const GUARD           = ' AND NOT EXISTS (SELECT 1 FROM prefix_table_page_hits WHERE prefix_table_page_hits.lead_id = prefix_table_leads.id)';
    private const HITS            = 'prefix_table_page_hits WHERE date_hit < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';
    private const STATS           = 'prefix_table_email_stats LEFT JOIN prefix_table_emails ON prefix_table_email_stats.email_id = prefix_table_emails.id WHERE (prefix_table_emails.is_published = 0 OR prefix_table_emails.publish_down < DATE_SUB(NOW(),INTERVAL :daysOld DAY) OR prefix_table_email_stats.email_id IS NULL) AND prefix_table_email_stats.date_sent < DATE_SUB(NOW(),INTERVAL :daysOld DAY) AND (prefix_table_email_stats.email_id IS NULL OR prefix_table_email_stats.email_id NOT IN (:keptFamilyEmailIds))';
    private const FAMILY          = 'SELECT id, variant_parent_id, translation_parent_id, (is_published = 0 OR publish_down < DATE_SUB(NOW(),INTERVAL :daysOld DAY)) AS closed FROM prefix_table_emails WHERE id IN (:ids) OR variant_parent_id IN (:variantParents) OR translation_parent_id IN (:translationParents) LOCK IN SHARE MODE';
    private const NAME_TYPES      = ['table' => \PDO::PARAM_STR];
    private const LIST_TYPES      = ['daysOld' => \PDO::PARAM_INT, 'lastId' => \PDO::PARAM_INT];
    private const RANGE_TYPES     = ['daysOld' => \PDO::PARAM_INT, 'fromId' => \PDO::PARAM_INT, 'toId' => \PDO::PARAM_INT];
    private const BATCH_TYPES     = ['batchIds' => ArrayParameterType::INTEGER];

    /**
     * Sets READ COMMITTED right before every transaction of the anonymous contacts cleanup, also for a batch whose rows all stopped matching.
     *
     * @return void
     */
    public function testSetsReadCommittedRightBeforeEveryContactBatch(): void
    {
        $contacts   = self::CONTACTS.self::GUARD;
        $connection = $this->scriptedConnection([
            ...self::contactsPrepared(self::guardedKeys()),
            ['query', self::selectSql($contacts, 'leads', 2), ['daysOld' => 30, 'lastId' => 0], self::LIST_TYPES, ['3', '4']],
            ['statement', self::ISOLATION, [], [], 0],
            ['query', self::matchSql($contacts, 'leads'), ['daysOld' => 30, 'fromId' => 3, 'toId' => 4], self::RANGE_TYPES, []],
            ['query', self::selectSql($contacts, 'leads', 2), ['daysOld' => 30, 'lastId' => 4], self::LIST_TYPES, ['9']],
            ['statement', self::ISOLATION, [], [], 0],
            ['query', self::matchSql($contacts, 'leads'), ['daysOld' => 30, 'fromId' => 9, 'toId' => 9], self::RANGE_TYPES, ['9']],
            ['query', 'SELECT COUNT(*) FROM prefix_table_page_hits WHERE lead_id IN (:batchIds)', ['batchIds' => [9]], self::BATCH_TYPES, '0'],
            ['query', 'DELETE LOW_PRIORITY prefix_table_leads FROM '.$contacts.' AND prefix_table_leads.id BETWEEN :fromId AND :toId', ['daysOld' => 30, 'fromId' => 9, 'toId' => 9], self::RANGE_TYPES, 1],
        ], 2, 2, 0);

        $this->assertSame('1 leads rows have been deleted.', $this->runContacts($connection, false));

        foreach (array_keys($this->events, 'begin', true) as $position) {
            $this->assertSame('statement: '.self::ISOLATION, $this->events[$position - 1]);
        }
    }

    /**
     * Rolls a contact batch back when a table whose key does not cascade points at one of its contacts.
     *
     * @return void
     */
    public function testRollsBackAContactBatchThatATableStillPointsAt(): void
    {
        $contacts   = self::CONTACTS.self::GUARD;
        $connection = $this->scriptedConnection([
            ...self::contactsPrepared(self::guardedKeys()),
            ['query', self::selectSql($contacts, 'leads', 2), ['daysOld' => 30, 'lastId' => 0], self::LIST_TYPES, ['3']],
            ['statement', self::ISOLATION, [], [], 0],
            ['query', self::matchSql($contacts, 'leads'), ['daysOld' => 30, 'fromId' => 3, 'toId' => 3], self::RANGE_TYPES, ['3']],
            ['query', 'SELECT COUNT(*) FROM prefix_table_page_hits WHERE lead_id IN (:batchIds)', ['batchIds' => [3]], self::BATCH_TYPES, '2'],
        ], 1, 0, 1);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Contact check failed on prefix_table_page_hits: 2 rows point at contacts of the batch. The batch was rolled back.');

        $this->runContacts($connection, false);
    }

    /**
     * Rolls an archived contact batch back when a further table points at a child row its cascade would remove.
     *
     * @return void
     */
    public function testRollsBackAnArchivedContactBatchWhenATablePointsAtItsChildRows(): void
    {
        $contacts   = self::CONTACTS.self::GUARD;
        $tagKeys    = [['child_table' => 'prefix_table_note_tags', 'child_column' => 'note_id', 'referenced_column' => 'id', 'delete_rule' => 'RESTRICT', 'same_schema' => '1']];
        $connection = $this->scriptedConnection([
            ...self::contactsPrepared(self::guardedKeys(), ['prefix_table_lead_notes' => $tagKeys]),
            ...self::contactArchiveCreationCalls(self::guardedKeys(), ['prefix_table_lead_notes' => $tagKeys]),
            ['query', self::selectSql($contacts, 'leads', 2), ['daysOld' => 30, 'lastId' => 0], self::LIST_TYPES, ['3']],
            ['statement', self::ISOLATION, [], [], 0],
            ['query', self::matchSql($contacts, 'leads'), ['daysOld' => 30, 'fromId' => 3, 'toId' => 3], self::RANGE_TYPES, ['3']],
            ['query', 'SELECT COUNT(*) FROM prefix_table_page_hits WHERE lead_id IN (:batchIds)', ['batchIds' => [3]], self::BATCH_TYPES, '0'],
            ['query', 'SELECT COUNT(*) FROM prefix_table_lead_notes WHERE lead_id IN (:batchIds) FOR UPDATE', ['batchIds' => [3]], self::BATCH_TYPES, '2'],
            ['query', 'SELECT COUNT(*) FROM prefix_table_note_tags WHERE note_id IN (SELECT id FROM prefix_table_lead_notes WHERE lead_id IN (:batchIds))', ['batchIds' => [3]], self::BATCH_TYPES, '1'],
        ], 1, 0, 1);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Archive check failed on prefix_table_note_tags: 1 rows point at prefix_table_lead_notes rows of the batch and would change without a copy. The batch was rolled back.');

        $this->runContacts($connection, true);
    }

    /**
     * Adds up the rows the cascade removed over the batches, each table in the order the batches first removed rows from it.
     *
     * @return void
     */
    public function testAddsUpTheCascadedRowsOverTheBatches(): void
    {
        $keys = [
            ['child_table' => 'prefix_table_lead_notes', 'child_column' => 'lead_id', 'referenced_column' => 'id', 'delete_rule' => 'CASCADE', 'same_schema' => '1'],
            ['child_table' => 'prefix_table_lead_tags', 'child_column' => 'lead_id', 'referenced_column' => 'id', 'delete_rule' => 'CASCADE', 'same_schema' => '1'],
        ];
        $children   = ['prefix_table_lead_notes' => [], 'prefix_table_lead_tags' => []];
        $connection = $this->scriptedConnection([
            ...self::contactsPrepared($keys, $children),
            ...self::contactArchiveCreationCalls($keys, $children),
            ['query', self::selectSql(self::CONTACTS, 'leads', 2), ['daysOld' => 30, 'lastId' => 0], self::LIST_TYPES, ['3', '4']],
            ...self::archivedContactBatch(3, 4, ['3', '4'], ['prefix_table_lead_notes' => 0, 'prefix_table_lead_tags' => 2]),
            ['query', self::selectSql(self::CONTACTS, 'leads', 2), ['daysOld' => 30, 'lastId' => 4], self::LIST_TYPES, ['5']],
            ...self::archivedContactBatch(5, 5, ['5'], ['prefix_table_lead_notes' => 1, 'prefix_table_lead_tags' => 1]),
        ], 2, 2, 0);

        $this->assertSame(
            '3 leads rows have been deleted. With the contacts, the cascade removed 3 lead_tags and 1 lead_notes rows. Every deleted or changed row was copied to a housekeeping_archive_ table first.',
            $this->runContacts($connection, true)
        );
    }

    /**
     * Counts, with cascade counting on and no archive, the rows the cascade of a contact batch removes, adds up the counts of one table's keys,
     * and keeps the whole name of a table without the prefix.
     *
     * @return void
     */
    public function testCountsTheContactCascadeOfABatchWithoutTheArchive(): void
    {
        $keys = [
            ['child_table' => 'foreign_notes', 'child_column' => 'lead_id', 'referenced_column' => 'id', 'delete_rule' => 'CASCADE', 'same_schema' => '1'],
            ['child_table' => 'foreign_notes', 'child_column' => 'owner_id', 'referenced_column' => 'id', 'delete_rule' => 'CASCADE', 'same_schema' => '1'],
            ['child_table' => 'prefix_table_lead_notes', 'child_column' => 'lead_id', 'referenced_column' => 'id', 'delete_rule' => 'CASCADE', 'same_schema' => '1'],
        ];
        $range      = ['daysOld' => 30, 'fromId' => 3, 'toId' => 3];
        $batchIds   = ['batchIds' => [3]];
        $contacts   = 'SELECT prefix_table_leads.id FROM prefix_table_leads WHERE prefix_table_leads.id IN (:batchIds)';
        $connection = $this->scriptedConnection([
            ...self::contactsPrepared($keys, ['foreign_notes' => [], 'prefix_table_lead_notes' => []]),
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_leads'], self::NAME_TYPES, $keys],
            ['query', self::KEYS_SQL, ['table' => 'foreign_notes'], self::NAME_TYPES, []],
            ['query', self::KEYS_SQL, ['table' => 'foreign_notes'], self::NAME_TYPES, []],
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_lead_notes'], self::NAME_TYPES, []],
            ['query', self::selectSql(self::CONTACTS, 'leads', 2), ['daysOld' => 30, 'lastId' => 0], self::LIST_TYPES, ['3']],
            ['statement', self::ISOLATION, [], [], 0],
            ['query', self::matchSql(self::CONTACTS, 'leads'), $range, self::RANGE_TYPES, ['3']],
            ['query', 'SELECT COUNT(*) FROM foreign_notes WHERE foreign_notes.lead_id IN ('.$contacts.')', $batchIds, self::BATCH_TYPES, '1'],
            ['query', 'SELECT COUNT(*) FROM foreign_notes WHERE foreign_notes.owner_id IN ('.$contacts.')', $batchIds, self::BATCH_TYPES, '2'],
            ['query', 'SELECT COUNT(*) FROM prefix_table_lead_notes WHERE prefix_table_lead_notes.lead_id IN ('.$contacts.')', $batchIds, self::BATCH_TYPES, '2'],
            ['query', 'DELETE LOW_PRIORITY prefix_table_leads FROM '.self::CONTACTS.' AND prefix_table_leads.id BETWEEN :fromId AND :toId', $range, self::RANGE_TYPES, 1],
        ], 1, 1, 0);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->setCascadeCounting(true);

        $this->assertSame(
            '1 leads rows have been deleted. With the contacts, the cascade removed 3 foreign_notes and 2 lead_notes rows.',
            $cleanup->deleteEventLogEntries(30, null, false, [EventLogCleanup::ANONYMOUS_CONTACTS => true], $this->scriptedOutput(false), null, 2)
        );
        $this->assertSame(['prefix_table_leads', 'foreign_notes', 'prefix_table_lead_notes'], $cleanup->changedTables());
    }

    /**
     * Ends an archived batch at the row limit: the child rows are locked and copied for the trimmed IDs, and the copy and the write stop at the last ID the limit allows.
     *
     * @return void
     */
    public function testTrimsAnArchivedBatchToTheRowLimit(): void
    {
        $range      = ['daysOld' => 4, 'fromId' => 10, 'toId' => 15];
        $connection = $this->scriptedConnection([
            ['query', 'SELECT MIN(id), MAX(id) FROM prefix_table_page_hits', [], [], [null, null]],
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_page_hits'], self::NAME_TYPES, [
                ['child_table' => 'prefix_table_hit_notes', 'child_column' => 'hit_id', 'referenced_column' => 'id', 'delete_rule' => 'CASCADE', 'same_schema' => '1'],
            ]],
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_hit_notes'], self::NAME_TYPES, []],
            ...self::archiveCreationCalls('hit_notes'),
            ...self::archiveCreationCalls('page_hits'),
            ['query', self::selectSql(self::HITS, 'page_hits', 2), ['daysOld' => 4, 'lastId' => 0], self::LIST_TYPES, ['10', '20']],
            ['query', self::matchSql(self::HITS, 'page_hits'), ['daysOld' => 4, 'fromId' => 10, 'toId' => 20], self::RANGE_TYPES, ['10', '15', '20']],
            ['query', 'SELECT COUNT(*) FROM prefix_table_hit_notes WHERE hit_id IN (:batchIds) FOR UPDATE', ['batchIds' => [10, 15]], self::BATCH_TYPES, '1'],
            ['query', 'INSERT INTO prefix_table_housekeeping_archive_hit_notes SELECT * FROM prefix_table_hit_notes WHERE hit_id IN (:batchIds)', ['batchIds' => [10, 15]], self::BATCH_TYPES, 1],
            ['query', 'INSERT INTO prefix_table_housekeeping_archive_page_hits SELECT prefix_table_page_hits.* FROM '.self::HITS.' AND prefix_table_page_hits.id BETWEEN :fromId AND :toId', $range, self::RANGE_TYPES, 2],
            ['query', 'DELETE LOW_PRIORITY prefix_table_page_hits FROM '.self::HITS.' AND prefix_table_page_hits.id BETWEEN :fromId AND :toId', $range, self::RANGE_TYPES, 2],
        ], 1, 1, 0);

        $this->assertSame(
            '2 page_hits rows have been deleted. Every deleted or changed row was copied to a housekeeping_archive_ table first. Stopped at the limit of 2 rows for this run. Any rows left wait for the next run.',
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false), null, 3, 2, true)
        );
    }

    /**
     * Rolls a batch back when a family of its emails has to stay whole, and writes it again without that family's emails, read afresh.
     *
     * @return void
     */
    public function testWritesABatchAgainWithoutAFamilyThatStaysWhole(): void
    {
        $statsTypes = ['daysOld' => \PDO::PARAM_INT, 'keptFamilyEmailIds' => ArrayParameterType::INTEGER];
        $matchTypes = $statsTypes + ['fromId' => \PDO::PARAM_INT, 'toId' => \PDO::PARAM_INT];
        $familyType = ['ids' => ArrayParameterType::INTEGER, 'variantParents' => ArrayParameterType::INTEGER, 'translationParents' => ArrayParameterType::INTEGER, 'daysOld' => \PDO::PARAM_INT];
        $rows       = self::STATS.' AND prefix_table_email_stats.id BETWEEN :fromId AND :toId';
        $devices    = 'prefix_table_email_stats_devices WHERE prefix_table_email_stats_devices.date_opened < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';
        $connection = $this->scriptedConnection([
            ...self::segmentLinksArchiveCreationCalls(),
            ['query', 'SELECT MIN(id), MAX(id) FROM prefix_table_email_stats_devices', [], [], [null, null]],
            ['query', self::selectSql($devices, 'email_stats_devices', 2), ['daysOld' => 4, 'lastId' => 0], self::LIST_TYPES, []],
            ['query', 'SELECT MIN(id), MAX(id) FROM prefix_table_email_stats', [], [], [null, null]],
            ['query', self::selectSql(self::STATS, 'email_stats', 2), ['daysOld' => 4, 'keptFamilyEmailIds' => [0], 'lastId' => 0], $statsTypes + ['lastId' => \PDO::PARAM_INT], ['5']],
            ['query', 'SELECT prefix_table_email_stats.id FROM '.$rows.' ORDER BY prefix_table_email_stats.id FOR UPDATE', ['daysOld' => 4, 'keptFamilyEmailIds' => [0], 'fromId' => 5, 'toId' => 5], $matchTypes, ['5']],
            ['query', 'SELECT DISTINCT prefix_table_email_stats.email_id FROM '.$rows, ['daysOld' => 4, 'keptFamilyEmailIds' => [0], 'fromId' => 5, 'toId' => 5], $matchTypes, ['7']],
            ['query', self::FAMILY, ['ids' => [7], 'variantParents' => [7], 'translationParents' => [7], 'daysOld' => 4], $familyType, [
                ['id' => '7', 'variant_parent_id' => null, 'translation_parent_id' => '8', 'closed' => '1'],
            ]],
            ['query', self::FAMILY, ['ids' => [8], 'variantParents' => [8], 'translationParents' => [8], 'daysOld' => 4], $familyType, [
                ['id' => '7', 'variant_parent_id' => null, 'translation_parent_id' => '8', 'closed' => '1'],
                ['id' => '8', 'variant_parent_id' => null, 'translation_parent_id' => null, 'closed' => '0'],
            ]],
            ['query', 'SELECT prefix_table_email_stats.id FROM '.$rows.' ORDER BY prefix_table_email_stats.id FOR UPDATE', ['daysOld' => 4, 'keptFamilyEmailIds' => [7], 'fromId' => 5, 'toId' => 5], $matchTypes, []],
        ], 2, 1, 1);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->setUnlinkSegments(true);

        $this->assertSame(
            '0 email_stats_devices and 0 email_stats rows have been deleted. 0 segment links of 0 emails were removed first and kept in prefix_table_housekeeping_archive_email_list_xref. 1 closed emails keep their email_stats, because a variant or translation of each is still open or excluded.',
            $cleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::EMAIL_STATS => true], $this->scriptedOutput(false), null, 2)
        );
        $this->assertSame(['begin', 'rollBack', 'begin', 'commit'], array_values(array_filter($this->events, static fn (string $event): bool => in_array($event, ['begin', 'commit', 'rollBack'], true))));
    }

    /**
     * Rolls a batch back once and throws the same error when its commit fails.
     *
     * @return void
     */
    public function testRollsBackABatchWhoseCommitFails(): void
    {
        $error      = new \RuntimeException('Lost connection');
        $range      = ['daysOld' => 4, 'fromId' => 3, 'toId' => 3];
        $connection = $this->scriptedConnection([
            ['query', 'SELECT MIN(id), MAX(id) FROM prefix_table_page_hits', [], [], [null, null]],
            ['query', self::selectSql(self::HITS, 'page_hits', 2), ['daysOld' => 4, 'lastId' => 0], self::LIST_TYPES, ['3']],
            ['query', self::matchSql(self::HITS, 'page_hits'), $range, self::RANGE_TYPES, ['3']],
            ['query', 'DELETE LOW_PRIORITY prefix_table_page_hits FROM '.self::HITS.' AND prefix_table_page_hits.id BETWEEN :fromId AND :toId', $range, self::RANGE_TYPES, 1],
        ], 1, 1, 1, $error);

        $this->expectExceptionObject($error);

        $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false), null, 2);
    }

    /**
     * Runs the anonymous contacts cleanup in batches of 2, contacts added more than 30 days ago.
     *
     * @param \Doctrine\DBAL\Connection $connection the scripted connection
     * @param bool                      $archive    true to keep a copy of every row
     *
     * @return string the run's message
     */
    private function runContacts(\Doctrine\DBAL\Connection $connection, bool $archive): string
    {
        return $this->cleanupOn($connection)->deleteEventLogEntries(30, null, false, [EventLogCleanup::ANONYMOUS_CONTACTS => true], $this->scriptedOutput(false), null, 2, null, $archive);
    }

    /**
     * Returns the keys to leads of the guarded contact runs: notes cascade, page hits do not.
     *
     * @return list<array<string, string>> the rows of the keys query
     */
    private static function guardedKeys(): array
    {
        return [
            ['child_table' => 'prefix_table_lead_notes', 'child_column' => 'lead_id', 'referenced_column' => 'id', 'delete_rule' => 'CASCADE', 'same_schema' => '1'],
            ['child_table' => 'prefix_table_page_hits', 'child_column' => 'lead_id', 'referenced_column' => 'id', 'delete_rule' => 'NO ACTION', 'same_schema' => '1'],
        ];
    }

    /**
     * Returns the calls that get the anonymous contacts cleanup ready: the leads columns, no identifier fields, the keys to leads and the keys of each cascaded table.
     *
     * @param list<array<string, string>>                $keys     the keys to leads
     * @param array<string, list<array<string, string>>> $children the keys to each cascaded table, by table
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private static function contactsPrepared(array $keys, array $children = ['prefix_table_lead_notes' => []]): array
    {
        $calls = [
            ['query', self::CONTACT_COLUMNS, ['table' => 'prefix_table_leads'], self::NAME_TYPES, ['id', 'email']],
            ['query', self::IDENTIFIERS, [], [], []],
            ['query', self::KEYS_SQL, ['table' => 'prefix_table_leads'], self::NAME_TYPES, $keys],
        ];

        foreach ($children as $child => $childKeys) {
            $calls[] = ['query', self::KEYS_SQL, ['table' => $child], self::NAME_TYPES, $childKeys];
        }

        return $calls;
    }

    /**
     * Returns the calls that create the archive tables of the anonymous contacts cleanup.
     *
     * @param list<array<string, string>>                $keys     the keys to leads
     * @param array<string, list<array<string, string>>> $children the keys to each cascaded table, by table
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private static function contactArchiveCreationCalls(array $keys, array $children): array
    {
        $calls = [['query', self::KEYS_SQL, ['table' => 'prefix_table_leads'], self::NAME_TYPES, $keys]];

        foreach ($children as $child => $childKeys) {
            $calls[] = ['query', self::KEYS_SQL, ['table' => $child], self::NAME_TYPES, $childKeys];
        }

        foreach (array_keys($children) as $child) {
            array_push($calls, ...self::archiveCreationCalls(substr($child, strlen('prefix_table_'))));
        }

        return [...$calls, ...self::archiveCreationCalls('leads')];
    }

    /**
     * Returns the calls of one archived contact batch with no guard, whose cascaded tables lock and copy these rows.
     *
     * @param int                $fromId  the first ID of the batch
     * @param int                $toId    the last ID of the batch
     * @param list<string>       $matched the IDs the batch locks
     * @param array<string, int> $rows    the rows each cascaded table locks and copies, by table
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private static function archivedContactBatch(int $fromId, int $toId, array $matched, array $rows): array
    {
        $range    = ['daysOld' => 30, 'fromId' => $fromId, 'toId' => $toId];
        $batchIds = ['batchIds' => array_map(intval(...), $matched)];
        $calls    = [
            ['statement', self::ISOLATION, [], [], 0],
            ['query', self::matchSql(self::CONTACTS, 'leads'), $range, self::RANGE_TYPES, $matched],
        ];

        foreach ($rows as $child => $count) {
            $calls[] = ['query', 'SELECT COUNT(*) FROM '.$child.' WHERE lead_id IN (:batchIds) FOR UPDATE', $batchIds, self::BATCH_TYPES, (string) $count];
            $calls[] = ['query', 'INSERT INTO prefix_table_housekeeping_archive_'.substr($child, strlen('prefix_table_')).' SELECT * FROM '.$child.' WHERE lead_id IN (:batchIds)', $batchIds, self::BATCH_TYPES, $count];
        }

        $calls[] = ['query', 'INSERT INTO prefix_table_housekeeping_archive_leads SELECT prefix_table_leads.* FROM '.self::CONTACTS.' AND prefix_table_leads.id BETWEEN :fromId AND :toId', $range, self::RANGE_TYPES, count($matched)];
        $calls[] = ['query', 'DELETE LOW_PRIORITY prefix_table_leads FROM '.self::CONTACTS.' AND prefix_table_leads.id BETWEEN :fromId AND :toId', $range, self::RANGE_TYPES, count($matched)];

        return $calls;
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
            ['query', self::IP_COLUMNS_SQL, ['table' => 'prefix_table_'.$table, 'addresses' => 'prefix_table_ip_addresses'], ['table' => \PDO::PARAM_STR, 'addresses' => \PDO::PARAM_STR], []],
            ['query', 'CREATE TABLE IF NOT EXISTS prefix_table_housekeeping_archive_'.$table.' SELECT * FROM prefix_table_'.$table.' LIMIT 0', [], [], null],
            ['query', self::COLUMNS_SQL, ['table' => 'prefix_table_housekeeping_archive_'.$table], self::NAME_TYPES, ['id']],
            ['query', self::COLUMNS_SQL, ['table' => 'prefix_table_'.$table], self::NAME_TYPES, ['id']],
        ];
    }

    /**
     * Returns the calls that create the archive table of the removed segment links and compare its columns with email_list_xref.
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private static function segmentLinksArchiveCreationCalls(): array
    {
        return [
            ['query', 'CREATE TABLE IF NOT EXISTS prefix_table_housekeeping_archive_email_list_xref SELECT * FROM prefix_table_email_list_xref LIMIT 0', [], [], null],
            ['query', self::COLUMNS_SQL, ['table' => 'prefix_table_housekeeping_archive_email_list_xref'], self::NAME_TYPES, ['id']],
            ['query', self::COLUMNS_SQL, ['table' => 'prefix_table_email_list_xref'], self::NAME_TYPES, ['id']],
        ];
    }

    /**
     * Returns the select of one batch of an operation.
     *
     * @param string $rows  the operation's table and conditions
     * @param string $table the operation's table, without the prefix
     * @param int    $limit the most IDs one select returns
     *
     * @return string the select
     */
    private static function selectSql(string $rows, string $table, int $limit): string
    {
        return 'SELECT prefix_table_'.$table.'.id FROM '.$rows.' AND prefix_table_'.$table.'.id > :lastId ORDER BY prefix_table_'.$table.'.id LIMIT '.$limit;
    }

    /**
     * Returns the statement that locks the rows of a batch that still match.
     *
     * @param string $rows  the operation's table and conditions
     * @param string $table the operation's table, without the prefix
     *
     * @return string the statement
     */
    private static function matchSql(string $rows, string $table): string
    {
        return 'SELECT prefix_table_'.$table.'.id FROM '.$rows.' AND prefix_table_'.$table.'.id BETWEEN :fromId AND :toId ORDER BY prefix_table_'.$table.'.id FOR UPDATE';
    }
}
