<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use Doctrine\DBAL\ArrayParameterType;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupSegmentValuesTest extends TestCase
{
    use ScriptedConnection;

    private const STATS       = 'prefix_table_email_stats LEFT JOIN prefix_table_emails ON prefix_table_email_stats.email_id = prefix_table_emails.id WHERE (prefix_table_emails.is_published = 0 OR prefix_table_emails.publish_down < DATE_SUB(NOW(),INTERVAL :daysOld DAY) OR prefix_table_email_stats.email_id IS NULL) AND prefix_table_email_stats.date_sent < DATE_SUB(NOW(),INTERVAL :daysOld DAY) AND (prefix_table_email_stats.email_id IS NULL OR prefix_table_email_stats.email_id NOT IN (:keptFamilyEmailIds))';
    private const FAMILY      = 'SELECT id, variant_parent_id, translation_parent_id, (is_published = 0 OR publish_down < DATE_SUB(NOW(),INTERVAL :daysOld DAY)) AS closed FROM prefix_table_emails WHERE id IN (:ids) OR variant_parent_id IN (:variantParents) OR translation_parent_id IN (:translationParents)';
    private const FAMILY_TYPE = ['ids' => ArrayParameterType::INTEGER, 'variantParents' => ArrayParameterType::INTEGER, 'translationParents' => ArrayParameterType::INTEGER, 'daysOld' => \PDO::PARAM_INT];
    private const STATS_TYPES = ['daysOld' => \PDO::PARAM_INT, 'keptFamilyEmailIds' => ArrayParameterType::INTEGER];
    private const SEGMENTS    = 'SELECT id, filters FROM prefix_table_lead_lists ORDER BY id';

    /**
     * Reads a closed value of NULL as an open email, so a dry run keeps the stats of the closed email of that family, with every ID given as text.
     *
     * @return void
     */
    public function testReadsAFamilyMemberWithNoClosedValueAsOpen(): void
    {
        $connection = $this->scriptedConnection([
            ['query', 'SELECT DISTINCT prefix_table_email_stats.email_id FROM '.self::STATS, ['daysOld' => 4, 'keptFamilyEmailIds' => [0]], self::STATS_TYPES, ['7']],
            ['query', self::FAMILY, ['ids' => [7], 'variantParents' => [7], 'translationParents' => [7], 'daysOld' => 4], self::FAMILY_TYPE, [
                ['id' => '7', 'variant_parent_id' => null, 'translation_parent_id' => '8', 'closed' => '1'],
            ]],
            ['query', self::FAMILY, ['ids' => [8], 'variantParents' => [8], 'translationParents' => [8], 'daysOld' => 4], self::FAMILY_TYPE, [
                ['id' => '7', 'variant_parent_id' => null, 'translation_parent_id' => '8', 'closed' => '1'],
                ['id' => '8', 'variant_parent_id' => null, 'translation_parent_id' => null, 'closed' => null],
            ]],
            ['query', 'SELECT COUNT(1) as cnt FROM prefix_table_email_stats_devices WHERE prefix_table_email_stats_devices.date_opened < DATE_SUB(NOW(),INTERVAL :daysOld DAY)', ['daysOld' => 4], ['daysOld' => \PDO::PARAM_INT], 0],
            ['query', 'SELECT COUNT(1) as cnt FROM '.self::STATS, ['daysOld' => 4, 'keptFamilyEmailIds' => [7]], self::STATS_TYPES, '3'],
        ], 1, 1, 0);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->setUnlinkSegments(true);

        $this->assertSame(
            '0 email_stats_devices and 3 email_stats rows would have been deleted. 0 segment links of 0 emails would be removed. 1 closed emails keep their email_stats, because a variant or translation of each is still open or excluded. This is a dry run.',
            $cleanup->deleteEventLogEntries(4, null, true, [EventLogCleanup::EMAIL_STATS => true], $this->scriptedOutput(false))
        );
    }

    /**
     * Stops on an object in a filter's properties with the error PHP gives for it.
     *
     * @return void
     */
    public function testStopsOnAnObjectInAFiltersProperties(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::SEGMENTS, [], [], [
                ['id' => '3', 'filters' => serialize([['field' => 'lead_email_received', 'operator' => 'in', 'properties' => new \stdClass()]])],
            ]],
        ], 0, 0, 0);

        $this->expectException(\Error::class);
        $this->expectExceptionMessage('Cannot use object of type __PHP_Incomplete_Class as array');

        $this->cleanupOn($connection)->findSegmentEmails(['lead_email_received']);
    }

    /**
     * Reads text properties as no value, and still reads the older filter key.
     *
     * @return void
     */
    public function testReadsTextPropertiesAsNoValue(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::SEGMENTS, [], [], [
                ['id' => '3', 'filters' => serialize([['field' => 'lead_email_received', 'operator' => 'in', 'properties' => 'abc', 'filter' => '6|5']])],
            ]],
        ], 0, 0, 0);

        $this->assertSame(['emails' => [5, 6], 'segments' => []], $this->cleanupOn($connection)->findSegmentEmails(['lead_email_received']));
    }

    /**
     * Stops a dry run when an email of a family comes back with an ID that is not a whole number.
     *
     * @group new-rejection
     *
     * @return void
     */
    #[Group('new-rejection')]
    public function testStopsOnAFamilyIdThatIsNotANumber(): void
    {
        $connection = $this->scriptedConnection([
            ['query', 'SELECT DISTINCT prefix_table_email_stats.email_id FROM '.self::STATS, ['daysOld' => 4, 'keptFamilyEmailIds' => [0]], self::STATS_TYPES, ['7']],
            ['query', self::FAMILY, ['ids' => [7], 'variantParents' => [7], 'translationParents' => [7], 'daysOld' => 4], self::FAMILY_TYPE, [
                ['id' => 'x', 'variant_parent_id' => null, 'translation_parent_id' => null, 'closed' => '1'],
            ]],
        ], 1, 0, 0);

        $cleanup = $this->cleanupOn($connection);
        $cleanup->setUnlinkSegments(true);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The database returned string where a whole number was expected.');

        $cleanup->deleteEventLogEntries(4, null, true, [EventLogCleanup::EMAIL_STATS => true], $this->scriptedOutput(false));
    }
}
