<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use Doctrine\DBAL\ArrayParameterType;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupUnlinkCountCheckTest extends TestCase
{
    use ScriptedConnection;

    private const COLUMNS_SQL  = "SELECT CONCAT_WS(' ', COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, CHARACTER_SET_NAME, COLLATION_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table ORDER BY ORDINAL_POSITION";
    private const STATS        = 'prefix_table_email_stats LEFT JOIN prefix_table_emails ON prefix_table_email_stats.email_id = prefix_table_emails.id WHERE (prefix_table_emails.is_published = 0 OR prefix_table_emails.publish_down < DATE_SUB(NOW(),INTERVAL :daysOld DAY) OR prefix_table_email_stats.email_id IS NULL) AND prefix_table_email_stats.date_sent < DATE_SUB(NOW(),INTERVAL :daysOld DAY) AND (prefix_table_email_stats.email_id IS NULL OR prefix_table_email_stats.email_id NOT IN (:keptFamilyEmailIds))';
    private const BATCH_ROWS   = self::STATS.' AND prefix_table_email_stats.id BETWEEN :fromId AND :toId';
    private const DEVICES      = 'prefix_table_email_stats_devices WHERE prefix_table_email_stats_devices.date_opened < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';
    private const FAMILY_SQL   = 'SELECT id, variant_parent_id, translation_parent_id, (is_published = 0 OR publish_down < DATE_SUB(NOW(),INTERVAL :daysOld DAY)) AS closed FROM prefix_table_emails WHERE id IN (:ids) OR variant_parent_id IN (:variantParents) OR translation_parent_id IN (:translationParents) LOCK IN SHARE MODE';
    private const NAME_TYPES   = ['table' => \PDO::PARAM_STR];
    private const EMAIL_TYPES  = ['emailIds' => ArrayParameterType::INTEGER];
    private const RANGE_TYPES  = ['daysOld' => \PDO::PARAM_INT, 'keptFamilyEmailIds' => ArrayParameterType::INTEGER, 'fromId' => \PDO::PARAM_INT, 'toId' => \PDO::PARAM_INT];
    private const FAMILY_TYPES = ['ids' => ArrayParameterType::INTEGER, 'variantParents' => ArrayParameterType::INTEGER, 'translationParents' => ArrayParameterType::INTEGER, 'daysOld' => \PDO::PARAM_INT];
    private const BATCH_PARAMS = ['daysOld' => 4, 'keptFamilyEmailIds' => [0], 'fromId' => 5, 'toId' => 5];
    private const EMAIL_PARAMS = ['emailIds' => [7]];

    /**
     * Rolls a batch back, before its email_stats rows are deleted, when the copy or the delete of its segment links counts differently from the links it locked.
     *
     * @dataProvider wrongCountsProvider
     *
     * @param int    $copiedLinks  the links the copy to the archive table reports
     * @param int    $removedLinks the links the delete from email_list_xref reports
     * @param string $message      the error the run stops with
     *
     * @return void
     */
    #[DataProvider('wrongCountsProvider')]
    public function testRollsBackABatchWhoseLinkCountsDiffer(int $copiedLinks, int $removedLinks, string $message): void
    {
        $connection = $this->scriptedConnection([
            ['query', 'CREATE TABLE IF NOT EXISTS prefix_table_housekeeping_archive_email_list_xref SELECT * FROM prefix_table_email_list_xref LIMIT 0', [], [], null],
            ['query', self::COLUMNS_SQL, ['table' => 'prefix_table_housekeeping_archive_email_list_xref'], self::NAME_TYPES, ['email_id int unsigned NO', 'leadlist_id int unsigned NO']],
            ['query', self::COLUMNS_SQL, ['table' => 'prefix_table_email_list_xref'], self::NAME_TYPES, ['email_id int unsigned NO', 'leadlist_id int unsigned NO']],
            ['query', 'SELECT MIN(id), MAX(id) FROM prefix_table_email_stats_devices', [], [], [null, null]],
            ['query', 'SELECT prefix_table_email_stats_devices.id FROM '.self::DEVICES.' AND prefix_table_email_stats_devices.id > :lastId ORDER BY prefix_table_email_stats_devices.id LIMIT 2', ['daysOld' => 4, 'lastId' => 0], ['daysOld' => \PDO::PARAM_INT, 'lastId' => \PDO::PARAM_INT], []],
            ['query', 'SELECT MIN(id), MAX(id) FROM prefix_table_email_stats', [], [], [null, null]],
            ['query', 'SELECT prefix_table_email_stats.id FROM '.self::STATS.' AND prefix_table_email_stats.id > :lastId ORDER BY prefix_table_email_stats.id LIMIT 2', ['daysOld' => 4, 'keptFamilyEmailIds' => [0], 'lastId' => 0], ['daysOld' => \PDO::PARAM_INT, 'keptFamilyEmailIds' => ArrayParameterType::INTEGER, 'lastId' => \PDO::PARAM_INT], ['5']],
            ['query', 'SELECT prefix_table_email_stats.id FROM '.self::BATCH_ROWS.' ORDER BY prefix_table_email_stats.id FOR UPDATE', self::BATCH_PARAMS, self::RANGE_TYPES, ['5']],
            ['query', 'SELECT DISTINCT prefix_table_email_stats.email_id FROM '.self::BATCH_ROWS, self::BATCH_PARAMS, self::RANGE_TYPES, ['7']],
            ['query', self::FAMILY_SQL, ['ids' => [7], 'variantParents' => [7], 'translationParents' => [7], 'daysOld' => 4], self::FAMILY_TYPES, [
                ['id' => '7', 'variant_parent_id' => null, 'translation_parent_id' => null, 'closed' => '1'],
            ]],
            ['query', 'SELECT email_id FROM prefix_table_email_list_xref WHERE email_id IN (:emailIds) FOR UPDATE', self::EMAIL_PARAMS, self::EMAIL_TYPES, ['7', '7', '7']],
            ['query', 'INSERT INTO prefix_table_housekeeping_archive_email_list_xref SELECT * FROM prefix_table_email_list_xref WHERE email_id IN (:emailIds)', self::EMAIL_PARAMS, self::EMAIL_TYPES, $copiedLinks],
            ['query', 'DELETE FROM prefix_table_email_list_xref WHERE email_id IN (:emailIds)', self::EMAIL_PARAMS, self::EMAIL_TYPES, $removedLinks],
        ], 1, 0, 1);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->setUnlinkSegments(true);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/\A'.preg_quote($message, '/').'\z/');

        $cleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::EMAIL_STATS => true], $this->scriptedOutput(false), null, 2);
    }

    /**
     * Returns link counts that differ from the 3 links locked, each with the error the batch stops with.
     *
     * @return \Generator<string, array{int, int, string}> the links copied, the links removed and the error
     */
    public static function wrongCountsProvider(): \Generator
    {
        yield 'the copy and the delete both short' => [2, 1, 'Segment check failed on prefix_table_email_list_xref: 2 links copied, 1 removed, 3 expected. The batch was rolled back.'];
        yield 'only the delete short' => [3, 2, 'Segment check failed on prefix_table_email_list_xref: 3 links copied, 2 removed, 3 expected. The batch was rolled back.'];
        yield 'only the copy short' => [2, 3, 'Segment check failed on prefix_table_email_list_xref: 2 links copied, 3 removed, 3 expected. The batch was rolled back.'];
    }
}
