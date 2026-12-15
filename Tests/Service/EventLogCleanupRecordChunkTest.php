<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use Doctrine\DBAL\ArrayParameterType;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupRecordChunkTest extends TestCase
{
    use ScriptedConnection;

    private const STATS       = 'prefix_table_email_stats LEFT JOIN prefix_table_emails ON prefix_table_email_stats.email_id = prefix_table_emails.id WHERE (prefix_table_emails.is_published = 0 OR prefix_table_emails.publish_down < DATE_SUB(NOW(),INTERVAL :daysOld DAY) OR prefix_table_email_stats.email_id IS NULL) AND prefix_table_email_stats.date_sent < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';
    private const DEVICES     = 'prefix_table_email_stats_devices WHERE prefix_table_email_stats_devices.date_opened < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';
    private const RECORD      = 'INSERT IGNORE INTO prefix_table_housekeeping_cleaned_emails (email_id, date_added) SELECT DISTINCT prefix_table_email_stats.email_id, UTC_TIMESTAMP() FROM prefix_table_email_stats WHERE prefix_table_email_stats.id IN (:batchIds) AND prefix_table_email_stats.email_id IS NOT NULL';
    private const SELECT_TYPE = ['daysOld' => \PDO::PARAM_INT, 'lastId' => \PDO::PARAM_INT];
    private const RANGE_TYPE  = ['daysOld' => \PDO::PARAM_INT, 'fromId' => \PDO::PARAM_INT, 'toId' => \PDO::PARAM_INT];
    private const IDS_TYPE    = ['batchIds' => ArrayParameterType::INTEGER];

    /**
     * Records the emails of a batch of 1001 rows in two statements, of 1000 IDs and of 1 ID, before deleting the rows.
     *
     * @return void
     */
    public function testRecordsTheEmailsOfABatchInChunksOf1000Ids(): void
    {
        $ids        = range(1, 1001);
        $foundIds   = array_map('strval', $ids);
        $range      = ['daysOld' => 4, 'fromId' => 1, 'toId' => 1001];
        $connection = $this->scriptedConnection([
            ['query', 'SELECT MIN(id), MAX(id) FROM prefix_table_email_stats_devices', [], [], [null, null]],
            ['query', 'SELECT prefix_table_email_stats_devices.id FROM '.self::DEVICES.' AND prefix_table_email_stats_devices.id > :lastId ORDER BY prefix_table_email_stats_devices.id LIMIT 2000', ['daysOld' => 4, 'lastId' => 0], self::SELECT_TYPE, []],
            ['query', 'SELECT MIN(id), MAX(id) FROM prefix_table_email_stats', [], [], [null, null]],
            ['query', 'SELECT prefix_table_email_stats.id FROM '.self::STATS.' AND prefix_table_email_stats.id > :lastId ORDER BY prefix_table_email_stats.id LIMIT 2000', ['daysOld' => 4, 'lastId' => 0], self::SELECT_TYPE, $foundIds],
            ['query', 'SELECT prefix_table_email_stats.id FROM '.self::STATS.' AND prefix_table_email_stats.id BETWEEN :fromId AND :toId ORDER BY prefix_table_email_stats.id FOR UPDATE', $range, self::RANGE_TYPE, $foundIds],
            ['statement', self::RECORD, ['batchIds' => range(1, 1000)], self::IDS_TYPE, 1000],
            ['statement', self::RECORD, ['batchIds' => [1001]], self::IDS_TYPE, 1],
            ['query', 'DELETE LOW_PRIORITY prefix_table_email_stats FROM '.self::STATS.' AND prefix_table_email_stats.id BETWEEN :fromId AND :toId', $range, self::RANGE_TYPE, 1001],
        ], 1, 1, 0);

        $message = $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::EMAIL_STATS => true], $this->scriptedOutput(false), null, 2000);

        $this->assertSame('0 email_stats_devices and 1001 email_stats rows have been deleted.', $message);
    }
}
