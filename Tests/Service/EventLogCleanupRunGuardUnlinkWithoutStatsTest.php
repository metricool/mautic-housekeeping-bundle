<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupRunGuardUnlinkWithoutStatsTest extends TestCase
{
    use ScriptedConnection;

    private const HITS = 'prefix_table_page_hits WHERE date_hit < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';
    private const DAYS = ['daysOld' => \PDO::PARAM_INT];

    /**
     * Removes no segments, reads no email, creates no archive table and needs no batch size when the run with the segment unlink on has no email_stats operation.
     *
     * @dataProvider runWithoutStatsProvider
     *
     * @param bool                                                                                        $dryRun       true to only count
     * @param int|null                                                                                    $batchSize    the batch size of the run, or null for none
     * @param list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> $calls        the database calls the run makes
     * @param int                                                                                         $transactions how many transactions begin and commit
     * @param string                                                                                      $message      the run's message
     *
     * @return void
     */
    #[DataProvider('runWithoutStatsProvider')]
    public function testLeavesTheSegmentsAloneWithoutTheEmailStatsOperation(bool $dryRun, ?int $batchSize, array $calls, int $transactions, string $message): void
    {
        $cleanup = $this->cleanupOn($this->scriptedConnection($calls, $transactions, $transactions, 0));
        $cleanup->setUnlinkSegments(true);

        $this->assertSame(
            $message,
            $cleanup->deleteEventLogEntries(4, null, $dryRun, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false), null, $batchSize)
        );
    }

    /**
     * Returns a dry run, a run without a batch size and a run in batches of page hits only, each with its calls, its transactions and its message.
     *
     * @return \Generator<string, array{bool, int|null, list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}>, int, string}>
     */
    public static function runWithoutStatsProvider(): \Generator
    {
        yield 'a dry run' => [true, null, [
            ['query', 'SELECT COUNT(1) as cnt FROM '.self::HITS, ['daysOld' => 4], self::DAYS, '2'],
        ], 1, '2 page_hits rows would have been deleted. This is a dry run.'];
        yield 'a run without a batch size' => [false, null, [
            ['query', 'DELETE LOW_PRIORITY prefix_table_page_hits FROM '.self::HITS, ['daysOld' => 4], self::DAYS, 2],
        ], 1, '2 page_hits rows have been deleted.'];
        yield 'a run in batches' => [false, 5, [
            ['query', 'SELECT MIN(id), MAX(id) FROM prefix_table_page_hits', [], [], [null, null]],
            ['query', 'SELECT prefix_table_page_hits.id FROM '.self::HITS.' AND prefix_table_page_hits.id > :lastId ORDER BY prefix_table_page_hits.id LIMIT 5', ['daysOld' => 4, 'lastId' => 0], self::DAYS + ['lastId' => \PDO::PARAM_INT], []],
        ], 0, '0 page_hits rows have been deleted.'];
    }
}
