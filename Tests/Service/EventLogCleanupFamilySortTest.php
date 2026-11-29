<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupFamilySortTest extends TestCase
{
    use ScriptedConnection;

    private const STATS       = 'prefix_table_email_stats LEFT JOIN prefix_table_emails ON prefix_table_email_stats.email_id = prefix_table_emails.id WHERE (prefix_table_emails.is_published = 0 OR prefix_table_emails.publish_down < DATE_SUB(NOW(),INTERVAL :daysOld DAY) OR prefix_table_email_stats.email_id IS NULL) AND prefix_table_email_stats.date_sent < DATE_SUB(NOW(),INTERVAL :daysOld DAY) AND (prefix_table_email_stats.email_id IS NULL OR prefix_table_email_stats.email_id NOT IN (:keptFamilyEmailIds))';
    private const STATS_TYPES = ['daysOld' => \PDO::PARAM_INT, 'keptFamilyEmailIds' => ArrayParameterType::INTEGER];
    private const FAMILY      = 'SELECT id, variant_parent_id, translation_parent_id, (is_published = 0 OR publish_down < DATE_SUB(NOW(),INTERVAL :daysOld DAY)) AS closed FROM prefix_table_emails WHERE id IN (:ids) OR variant_parent_id IN (:variantParents) OR translation_parent_id IN (:translationParents)';
    private const FAMILY_TYPE = ['ids' => ArrayParameterType::INTEGER, 'variantParents' => ArrayParameterType::INTEGER, 'translationParents' => ArrayParameterType::INTEGER, 'daysOld' => \PDO::PARAM_INT];
    private const LINKS       = 'SELECT email_id FROM prefix_table_email_list_xref WHERE email_id IN (:emailIds)';
    private const LINKS_TYPE  = ['emailIds' => ArrayParameterType::INTEGER];
    private const DEVICES     = 'SELECT COUNT(1) as cnt FROM prefix_table_email_stats_devices WHERE prefix_table_email_stats_devices.date_opened < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';

    /**
     * Follows a family down through the children of a child on a dry run, and reads the links of every member without locking them.
     *
     * @return void
     */
    public function testFollowsAFamilyThroughTheChildrenOfAChild(): void
    {
        $connection = $this->dryRunConnection(['7'], [
            self::familyReadCall([7], [self::closedEmailRow('7', null, null), self::closedEmailRow('8', null, '7')]),
            self::familyReadCall([8], [self::closedEmailRow('8', null, '7'), self::closedEmailRow('9', '8', null)]),
            self::familyReadCall([9], [self::closedEmailRow('9', '8', null)]),
        ], [7, 8, 9], ['8', '9']);

        $this->assertSame(
            '0 email_stats_devices and 5 email_stats rows would have been deleted. 2 segment links of 2 emails would be removed. This is a dry run.',
            $this->dryRunMessageOf($connection)
        );
    }

    /**
     * Reads each family once on a dry run, passing over deleted emails and emails a family read earlier, and reads the links of every family that loses its segments.
     *
     * @return void
     */
    public function testReadsEachFamilyOnceAndCountsTheLinksOfEveryClosedFamily(): void
    {
        $connection = $this->dryRunConnection(['7', null, '9', '8'], [
            self::familyReadCall([7], [self::closedEmailRow('7', null, null), self::closedEmailRow('8', '7', null)]),
            self::familyReadCall([8], [self::closedEmailRow('8', '7', null)]),
            self::familyReadCall([9], [self::closedEmailRow('9', null, null)]),
        ], [7, 8, 9], ['7', '9', '9']);

        $this->assertSame(
            '0 email_stats_devices and 5 email_stats rows would have been deleted. 3 segment links of 2 emails would be removed. This is a dry run.',
            $this->dryRunMessageOf($connection)
        );
    }

    /**
     * Returns the message of a dry run of the email_stats cleanup with the segment unlink, for rows older than 4 days.
     *
     * @param Connection $connection the scripted connection
     *
     * @return string the run's message
     */
    private function dryRunMessageOf(Connection $connection): string
    {
        $cleanup = $this->cleanupOn($connection);
        $cleanup->setUnlinkSegments(true);

        return $cleanup->deleteEventLogEntries(4, null, true, [EventLogCleanup::EMAIL_STATS => true], $this->scriptedOutput(false));
    }

    /**
     * Returns a connection that answers a dry run with these emails, these family reads and these links, then counts no device and 5 stats.
     *
     * @param list<string|null>                                                                           $statEmails  the email ID of each stats row, null for a deleted email
     * @param list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> $familyReads the reads of the families, in order
     * @param list<int>                                                                                   $members     the emails whose links are read
     * @param list<string>                                                                                $links       the email ID of each link found
     *
     * @return Connection the connection
     */
    private function dryRunConnection(array $statEmails, array $familyReads, array $members, array $links): Connection
    {
        return $this->scriptedConnection([
            ['query', 'SELECT DISTINCT prefix_table_email_stats.email_id FROM '.self::STATS, ['daysOld' => 4, 'keptFamilyEmailIds' => [0]], self::STATS_TYPES, $statEmails],
            ...$familyReads,
            ['query', self::LINKS, ['emailIds' => $members], self::LINKS_TYPE, $links],
            ['query', self::DEVICES, ['daysOld' => 4], ['daysOld' => \PDO::PARAM_INT], 0],
            ['query', 'SELECT COUNT(1) as cnt FROM '.self::STATS, ['daysOld' => 4, 'keptFamilyEmailIds' => [0]], self::STATS_TYPES, '5'],
        ], 1, 1, 0);
    }

    /**
     * Returns the call that reads the family rows of these emails, without locks.
     *
     * @param list<int>                        $emailIds the emails the read starts from
     * @param list<array<string, string|null>> $rows     the email rows the database returns
     *
     * @return array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed} the call
     */
    private static function familyReadCall(array $emailIds, array $rows): array
    {
        return ['query', self::FAMILY, ['ids' => $emailIds, 'variantParents' => $emailIds, 'translationParents' => $emailIds, 'daysOld' => 4], self::FAMILY_TYPE, $rows];
    }

    /**
     * Returns the row of a closed email with these parents, as the database gives it.
     *
     * @param string      $id                  the email's ID
     * @param string|null $variantParentId     the email it is a variant of, or null
     * @param string|null $translationParentId the email it is a translation of, or null
     *
     * @return array<string, string|null> the row
     */
    private static function closedEmailRow(string $id, ?string $variantParentId, ?string $translationParentId): array
    {
        return ['id' => $id, 'variant_parent_id' => $variantParentId, 'translation_parent_id' => $translationParentId, 'closed' => '1'];
    }
}
