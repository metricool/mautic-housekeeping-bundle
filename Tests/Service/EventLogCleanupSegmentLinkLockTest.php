<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use Doctrine\DBAL\ArrayParameterType;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupSegmentLinkLockTest extends TestCase
{
    use ScriptedConnection;

    private const STATS       = 'prefix_table_email_stats LEFT JOIN prefix_table_emails ON prefix_table_email_stats.email_id = prefix_table_emails.id WHERE (prefix_table_emails.is_published = 0 OR prefix_table_emails.publish_down < DATE_SUB(NOW(),INTERVAL :daysOld DAY) OR prefix_table_email_stats.email_id IS NULL) AND prefix_table_email_stats.date_sent < DATE_SUB(NOW(),INTERVAL :daysOld DAY) AND (prefix_table_email_stats.email_id IS NULL OR prefix_table_email_stats.email_id NOT IN (:keptFamilyEmailIds))';
    private const RANGE       = ' AND prefix_table_email_stats.id BETWEEN :fromId AND :toId';
    private const DEVICES     = 'prefix_table_email_stats_devices WHERE prefix_table_email_stats_devices.date_opened < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';
    private const FAMILY      = 'SELECT id, variant_parent_id, translation_parent_id, (is_published = 0 OR publish_down < DATE_SUB(NOW(),INTERVAL :daysOld DAY)) AS closed FROM prefix_table_emails WHERE id IN (:ids) OR variant_parent_id IN (:variantParents) OR translation_parent_id IN (:translationParents) LOCK IN SHARE MODE';
    private const FAMILY_TYPE = ['ids' => ArrayParameterType::INTEGER, 'variantParents' => ArrayParameterType::INTEGER, 'translationParents' => ArrayParameterType::INTEGER, 'daysOld' => \PDO::PARAM_INT];
    private const COLUMNS     = "SELECT CONCAT_WS(' ', COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, CHARACTER_SET_NAME, COLLATION_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table ORDER BY ORDINAL_POSITION";
    private const LINKS_TYPE  = ['emailIds' => ArrayParameterType::INTEGER];
    private const ARCHIVE     = 'prefix_table_housekeeping_archive_email_list_xref';

    /**
     * Locks the segment links of a batch's emails inside the batch's transaction, before it copies them to the archive table and removes them.
     *
     * @return void
     */
    public function testLocksTheLinksOfABatchBeforeRemovingThem(): void
    {
        $statsTypes  = ['daysOld' => \PDO::PARAM_INT, 'keptFamilyEmailIds' => ArrayParameterType::INTEGER];
        $rangeTypes  = $statsTypes + ['fromId' => \PDO::PARAM_INT, 'toId' => \PDO::PARAM_INT];
        $range       = ['daysOld' => 4, 'keptFamilyEmailIds' => [0], 'fromId' => 5, 'toId' => 5];
        $linksLock   = 'SELECT email_id FROM prefix_table_email_list_xref WHERE email_id IN (:emailIds) FOR UPDATE';
        $linksDelete = 'DELETE FROM prefix_table_email_list_xref WHERE email_id IN (:emailIds)';
        $connection  = $this->scriptedConnection([
            ['query', 'CREATE TABLE IF NOT EXISTS '.self::ARCHIVE.' SELECT * FROM prefix_table_email_list_xref LIMIT 0', [], [], null],
            ['query', self::COLUMNS, ['table' => self::ARCHIVE], ['table' => \PDO::PARAM_STR], ['email_id int']],
            ['query', self::COLUMNS, ['table' => 'prefix_table_email_list_xref'], ['table' => \PDO::PARAM_STR], ['email_id int']],
            ['query', 'SELECT MIN(id), MAX(id) FROM prefix_table_email_stats_devices', [], [], [null, null]],
            ['query', 'SELECT prefix_table_email_stats_devices.id FROM '.self::DEVICES.' AND prefix_table_email_stats_devices.id > :lastId ORDER BY prefix_table_email_stats_devices.id LIMIT 2', ['daysOld' => 4, 'lastId' => 0], ['daysOld' => \PDO::PARAM_INT, 'lastId' => \PDO::PARAM_INT], []],
            ['query', 'SELECT MIN(id), MAX(id) FROM prefix_table_email_stats', [], [], [null, null]],
            ['query', 'SELECT prefix_table_email_stats.id FROM '.self::STATS.' AND prefix_table_email_stats.id > :lastId ORDER BY prefix_table_email_stats.id LIMIT 2', ['daysOld' => 4, 'keptFamilyEmailIds' => [0], 'lastId' => 0], $statsTypes + ['lastId' => \PDO::PARAM_INT], ['5']],
            ['query', 'SELECT prefix_table_email_stats.id FROM '.self::STATS.self::RANGE.' ORDER BY prefix_table_email_stats.id FOR UPDATE', $range, $rangeTypes, ['5']],
            ['query', 'SELECT DISTINCT prefix_table_email_stats.email_id FROM '.self::STATS.self::RANGE, $range, $rangeTypes, ['7']],
            ['query', self::FAMILY, ['ids' => [7], 'variantParents' => [7], 'translationParents' => [7], 'daysOld' => 4], self::FAMILY_TYPE, [
                ['id' => '7', 'variant_parent_id' => null, 'translation_parent_id' => null, 'closed' => '1'],
            ]],
            ['query', $linksLock, ['emailIds' => [7]], self::LINKS_TYPE, ['7', '7']],
            ['query', 'INSERT INTO '.self::ARCHIVE.' SELECT * FROM prefix_table_email_list_xref WHERE email_id IN (:emailIds)', ['emailIds' => [7]], self::LINKS_TYPE, 2],
            ['query', $linksDelete, ['emailIds' => [7]], self::LINKS_TYPE, 2],
            ['statement', 'INSERT IGNORE INTO prefix_table_housekeeping_cleaned_emails (email_id, date_added) SELECT DISTINCT prefix_table_email_stats.email_id, UTC_TIMESTAMP() FROM prefix_table_email_stats WHERE prefix_table_email_stats.id IN (:batchIds) AND prefix_table_email_stats.email_id IS NOT NULL', ['batchIds' => [5]], ['batchIds' => ArrayParameterType::INTEGER], 1],
            ['query', 'DELETE LOW_PRIORITY prefix_table_email_stats FROM '.self::STATS.self::RANGE, $range, $rangeTypes, 1],
        ], 1, 1, 0);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->setUnlinkSegments(true);
        $message       = $cleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::EMAIL_STATS => true], $this->scriptedOutput(false), null, 2);
        $watchedEvents = ['begin', 'commit', 'query: '.$linksLock, 'query: '.$linksDelete];

        $this->assertSame('0 email_stats_devices and 1 email_stats rows have been deleted. 2 segment links of 1 emails were removed first and kept in '.self::ARCHIVE.'.', $message);
        $this->assertSame(
            ['begin', 'query: '.$linksLock, 'query: '.$linksDelete, 'commit'],
            array_values(array_filter($this->events, static fn (string $event): bool => in_array($event, $watchedEvents, true)))
        );
    }
}
