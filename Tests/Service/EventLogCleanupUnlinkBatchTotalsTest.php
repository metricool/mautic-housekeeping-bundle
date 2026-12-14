<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupUnlinkBatchTotalsTest extends TestCase
{
    use ScriptedConnection;

    private const COLUMNS_SQL      = "SELECT CONCAT_WS(' ', COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, CHARACTER_SET_NAME, COLLATION_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table ORDER BY ORDINAL_POSITION";
    private const STATS            = 'prefix_table_email_stats LEFT JOIN prefix_table_emails ON prefix_table_email_stats.email_id = prefix_table_emails.id WHERE (prefix_table_emails.is_published = 0 OR prefix_table_emails.publish_down < DATE_SUB(NOW(),INTERVAL :daysOld DAY) OR prefix_table_email_stats.email_id IS NULL) AND prefix_table_email_stats.date_sent < DATE_SUB(NOW(),INTERVAL :daysOld DAY) AND (prefix_table_email_stats.email_id IS NULL OR prefix_table_email_stats.email_id NOT IN (:keptFamilyEmailIds))';
    private const BATCH_ROWS       = self::STATS.' AND prefix_table_email_stats.id BETWEEN :fromId AND :toId';
    private const DEVICES          = 'prefix_table_email_stats_devices WHERE prefix_table_email_stats_devices.date_opened < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';
    private const FAMILY_SQL       = 'SELECT id, variant_parent_id, translation_parent_id, (is_published = 0 OR publish_down < DATE_SUB(NOW(),INTERVAL :daysOld DAY)) AS closed FROM prefix_table_emails WHERE id IN (:ids) OR variant_parent_id IN (:variantParents) OR translation_parent_id IN (:translationParents) LOCK IN SHARE MODE';
    private const LOCK_LINKS_SQL   = 'SELECT email_id FROM prefix_table_email_list_xref WHERE email_id IN (:emailIds) FOR UPDATE';
    private const COPY_LINKS_SQL   = 'INSERT INTO prefix_table_housekeeping_archive_email_list_xref SELECT * FROM prefix_table_email_list_xref WHERE email_id IN (:emailIds)';
    private const DELETE_LINKS_SQL = 'DELETE FROM prefix_table_email_list_xref WHERE email_id IN (:emailIds)';
    private const NAME_TYPES       = ['table' => \PDO::PARAM_STR];
    private const EMAIL_TYPES      = ['emailIds' => ArrayParameterType::INTEGER];
    private const SELECT_TYPES     = ['daysOld' => \PDO::PARAM_INT, 'keptFamilyEmailIds' => ArrayParameterType::INTEGER, 'lastId' => \PDO::PARAM_INT];
    private const RANGE_TYPES      = ['daysOld' => \PDO::PARAM_INT, 'keptFamilyEmailIds' => ArrayParameterType::INTEGER, 'fromId' => \PDO::PARAM_INT, 'toId' => \PDO::PARAM_INT];
    private const FAMILY_TYPES     = ['ids' => ArrayParameterType::INTEGER, 'variantParents' => ArrayParameterType::INTEGER, 'translationParents' => ArrayParameterType::INTEGER, 'daysOld' => \PDO::PARAM_INT];

    /**
     * Locks, copies and removes the segment links of each batch's emails, and reports the links and emails of every batch added up.
     *
     * @return void
     */
    public function testAddsUpTheLinksRemovedOverTheBatches(): void
    {
        $connection = $this->scriptedConnection([
            ...self::runStartCalls(),
            self::batchSelectCall(0, ['5', '6']),
            ...self::batchLockCalls(5, 6, ['5', '6'], 7),
            self::linkLockCall(7, ['7', '7']),
            ...self::linkMoveCalls(7, 2, 2),
            ...self::statsWriteCalls([5, 6], 2),
            self::batchSelectCall(6, ['9']),
            ...self::batchLockCalls(9, 9, ['9'], 8),
            self::linkLockCall(8, ['8', '8', '8']),
            ...self::linkMoveCalls(8, 3, 3),
            ...self::statsWriteCalls([9], 1),
        ], 2, 2, 0);

        $this->assertSame(
            '0 email_stats_devices and 3 email_stats rows have been deleted. 5 segment links of 2 emails were removed first and kept in prefix_table_housekeeping_archive_email_list_xref.',
            $this->statsRunMessage($connection)
        );
    }

    /**
     * Writes a batch whose emails have no segment links, with nothing copied to the archive table or removed from email_list_xref.
     *
     * @return void
     */
    public function testWritesABatchWhoseEmailsHaveNoLinksWithoutMovingAny(): void
    {
        $connection = $this->scriptedConnection([
            ...self::runStartCalls(),
            self::batchSelectCall(0, ['5']),
            ...self::batchLockCalls(5, 5, ['5'], 7),
            self::linkLockCall(7, []),
            ...self::statsWriteCalls([5], 1),
        ], 1, 1, 0);

        $this->assertSame(
            '0 email_stats_devices and 1 email_stats rows have been deleted. 0 segment links of 0 emails were removed first and kept in prefix_table_housekeeping_archive_email_list_xref.',
            $this->statsRunMessage($connection)
        );
    }

    /**
     * Returns the message of an email_stats cleanup run with the segment unlink, in batches of 2, on rows older than 4 days.
     *
     * @param Connection $connection the scripted connection
     *
     * @return string the run's message
     */
    private function statsRunMessage(Connection $connection): string
    {
        $cleanup = $this->cleanupOn($connection);
        $cleanup->setUnlinkSegments(true);

        return $cleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::EMAIL_STATS => true], $this->scriptedOutput(false), null, 2);
    }

    /**
     * Returns the calls before the first email_stats batch: the archive table for the links created and its columns checked, an ID search that finds no newer row in either table, and no devices to delete.
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private static function runStartCalls(): array
    {
        return [
            ['query', 'CREATE TABLE IF NOT EXISTS prefix_table_housekeeping_archive_email_list_xref SELECT * FROM prefix_table_email_list_xref LIMIT 0', [], [], null],
            ['query', self::COLUMNS_SQL, ['table' => 'prefix_table_housekeeping_archive_email_list_xref'], self::NAME_TYPES, ['email_id int unsigned NO', 'leadlist_id int unsigned NO']],
            ['query', self::COLUMNS_SQL, ['table' => 'prefix_table_email_list_xref'], self::NAME_TYPES, ['email_id int unsigned NO', 'leadlist_id int unsigned NO']],
            ['query', 'SELECT MIN(id), MAX(id) FROM prefix_table_email_stats_devices', [], [], [null, null]],
            ['query', 'SELECT prefix_table_email_stats_devices.id FROM '.self::DEVICES.' AND prefix_table_email_stats_devices.id > :lastId ORDER BY prefix_table_email_stats_devices.id LIMIT 2', ['daysOld' => 4, 'lastId' => 0], ['daysOld' => \PDO::PARAM_INT, 'lastId' => \PDO::PARAM_INT], []],
            ['query', 'SELECT MIN(id), MAX(id) FROM prefix_table_email_stats', [], [], [null, null]],
        ];
    }

    /**
     * Returns the select of the next email_stats batch.
     *
     * @param int          $lastId the last ID of the previous batch, or 0 for the first
     * @param list<string> $ids    the IDs the select finds
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed} the call
     */
    private static function batchSelectCall(int $lastId, array $ids): array
    {
        return ['query', 'SELECT prefix_table_email_stats.id FROM '.self::STATS.' AND prefix_table_email_stats.id > :lastId ORDER BY prefix_table_email_stats.id LIMIT 2', ['daysOld' => 4, 'keptFamilyEmailIds' => [0], 'lastId' => $lastId], self::SELECT_TYPES, $ids];
    }

    /**
     * Returns the calls that lock a batch's rows, read its one email and lock that email's family, which is closed and has no variant or translation.
     *
     * @param int          $fromId  the first ID of the batch
     * @param int          $toId    the last ID of the batch
     * @param list<string> $ids     the IDs the batch locks
     * @param int          $emailId the email of the batch's rows
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private static function batchLockCalls(int $fromId, int $toId, array $ids, int $emailId): array
    {
        $batchParams = self::batchParamsOf($fromId, $toId);

        return [
            ['query', 'SELECT prefix_table_email_stats.id FROM '.self::BATCH_ROWS.' ORDER BY prefix_table_email_stats.id FOR UPDATE', $batchParams, self::RANGE_TYPES, $ids],
            ['query', 'SELECT DISTINCT prefix_table_email_stats.email_id FROM '.self::BATCH_ROWS, $batchParams, self::RANGE_TYPES, [(string) $emailId]],
            ['query', self::FAMILY_SQL, ['ids' => [$emailId], 'variantParents' => [$emailId], 'translationParents' => [$emailId], 'daysOld' => 4], self::FAMILY_TYPES, [
                ['id' => (string) $emailId, 'variant_parent_id' => null, 'translation_parent_id' => null, 'closed' => '1'],
            ]],
        ];
    }

    /**
     * Returns the call that locks the segment links of an email.
     *
     * @param int          $emailId the email whose links are locked
     * @param list<string> $links   the email ID of each link found
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed} the call
     */
    private static function linkLockCall(int $emailId, array $links): array
    {
        return ['query', self::LOCK_LINKS_SQL, ['emailIds' => [$emailId]], self::EMAIL_TYPES, $links];
    }

    /**
     * Returns the calls that copy the segment links of an email to the archive table and remove them from email_list_xref.
     *
     * @param int $emailId      the email whose links move
     * @param int $copiedLinks  the links the copy reports
     * @param int $removedLinks the links the delete reports
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private static function linkMoveCalls(int $emailId, int $copiedLinks, int $removedLinks): array
    {
        return [
            ['query', self::COPY_LINKS_SQL, ['emailIds' => [$emailId]], self::EMAIL_TYPES, $copiedLinks],
            ['query', self::DELETE_LINKS_SQL, ['emailIds' => [$emailId]], self::EMAIL_TYPES, $removedLinks],
        ];
    }

    /**
     * Returns the record of the batch's emails as cleaned, then the delete of its email_stats rows.
     *
     * @param non-empty-list<int> $batchIds    the IDs of the batch's locked rows, in ascending order
     * @param int                 $deletedRows the rows the delete reports
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private static function statsWriteCalls(array $batchIds, int $deletedRows): array
    {
        return [
            ['statement', 'INSERT IGNORE INTO prefix_table_housekeeping_cleaned_emails (email_id, date_added) SELECT DISTINCT prefix_table_email_stats.email_id, UTC_TIMESTAMP() FROM prefix_table_email_stats WHERE prefix_table_email_stats.id IN (:batchIds) AND prefix_table_email_stats.email_id IS NOT NULL', ['batchIds' => $batchIds], ['batchIds' => ArrayParameterType::INTEGER], count($batchIds)],
            ['query', 'DELETE LOW_PRIORITY prefix_table_email_stats FROM '.self::BATCH_ROWS, self::batchParamsOf($batchIds[0], $batchIds[count($batchIds) - 1]), self::RANGE_TYPES, $deletedRows],
        ];
    }

    /**
     * Returns the parameters of an email_stats batch over this ID range.
     *
     * @param int $fromId the first ID of the batch
     * @param int $toId   the last ID of the batch
     *
     * @return array<string, mixed> the parameters
     */
    private static function batchParamsOf(int $fromId, int $toId): array
    {
        return ['daysOld' => 4, 'keptFamilyEmailIds' => [0], 'fromId' => $fromId, 'toId' => $toId];
    }
}
