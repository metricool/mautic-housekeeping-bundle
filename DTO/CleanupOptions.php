<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\DTO;

/**
 * Holds the options of one run of the Housekeeping command, read and checked.
 */
final class CleanupOptions
{
    /**
     * Keeps the options of one run.
     *
     * @param int|null                      $batchSize          the most rows one batch writes, or null to write each operation at once
     * @param int|null                      $maxRows            the most rows the run deletes or changes in all, or null for no limit
     * @param bool                          $archive            true to copy every row to a housekeeping_archive_ table before it is written
     * @param bool                          $ipAddresses        true to delete the ip_addresses rows that no table uses
     * @param bool                          $unlinkSegments     true to remove the segments of the emails whose email_stats rows are deleted
     * @param array{0: int, 1: int}|null    $ipSlice            the slice N of M of the ip_addresses IDs, or null for every ID
     * @param list<string>|null             $segmentEmailFields the segment filter fields whose values are email IDs, or null when the segment emails are not excluded
     * @param int                           $daysOld            how old a row must be, in days
     * @param bool                          $dryRun             true to only count
     * @param int|null                      $campaignId         the campaign whose event log rows to clean, or null for every campaign
     * @param list<int>|null                $excludeEmails      the emails whose rows the run keeps, or null for none
     * @param bool                          $optimizeTables     true to optimize the tables the run changed, after the run
     * @param list<string>|null             $leadObjects        the lead_event_log objects to clean, or null for every object
     * @param non-empty-array<string, bool> $operations         each operation, with true when it runs
     */
    public function __construct(
        public readonly ?int $batchSize,
        public readonly ?int $maxRows,
        public readonly bool $archive,
        public readonly bool $ipAddresses,
        public readonly bool $unlinkSegments,
        public readonly ?array $ipSlice,
        public readonly ?array $segmentEmailFields,
        public readonly int $daysOld,
        public readonly bool $dryRun,
        public readonly ?int $campaignId,
        public readonly ?array $excludeEmails,
        public readonly bool $optimizeTables,
        public readonly ?array $leadObjects,
        public readonly array $operations,
    ) {
    }
}
