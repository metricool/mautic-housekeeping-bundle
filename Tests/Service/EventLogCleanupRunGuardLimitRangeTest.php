<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupRunGuardLimitRangeTest extends TestCase
{
    use ScriptedConnection;

    private const HITS        = 'prefix_table_page_hits WHERE date_hit < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';
    private const MATCH       = 'SELECT prefix_table_page_hits.id FROM '.self::HITS.' AND prefix_table_page_hits.id BETWEEN :fromId AND :toId ORDER BY prefix_table_page_hits.id FOR UPDATE';
    private const DELETE      = 'DELETE LOW_PRIORITY prefix_table_page_hits FROM '.self::HITS.' AND prefix_table_page_hits.id BETWEEN :fromId AND :toId';
    private const SELECT      = 'SELECT prefix_table_page_hits.id FROM '.self::HITS.' AND prefix_table_page_hits.id > :lastId ORDER BY prefix_table_page_hits.id LIMIT 2';
    private const LIST_TYPES  = ['daysOld' => \PDO::PARAM_INT, 'lastId' => \PDO::PARAM_INT];
    private const RANGE_TYPES = ['daysOld' => \PDO::PARAM_INT, 'fromId' => \PDO::PARAM_INT, 'toId' => \PDO::PARAM_INT];

    /**
     * Ends a batch's write at the window's last ID while no more rows match than the row limit has left, and at the last row the limit allows once more rows match.
     *
     * @dataProvider matchingRowsProvider
     *
     * @param list<string> $matchingIds the IDs of the window that still match, as the database returns them
     * @param int          $writeEndId  the last ID the write covers
     *
     * @return void
     */
    #[DataProvider('matchingRowsProvider')]
    public function testEndsTheWriteAtTheLastRowTheLimitAllows(array $matchingIds, int $writeEndId): void
    {
        $connection = $this->scriptedConnection([
            ['query', 'SELECT MIN(id), MAX(id) FROM prefix_table_page_hits', [], [], [null, null]],
            ['query', self::SELECT, ['daysOld' => 4, 'lastId' => 0], self::LIST_TYPES, ['10', '20']],
            ['query', self::MATCH, ['daysOld' => 4, 'fromId' => 10, 'toId' => 20], self::RANGE_TYPES, $matchingIds],
            ['query', self::DELETE, ['daysOld' => 4, 'fromId' => 10, 'toId' => $writeEndId], self::RANGE_TYPES, 2],
        ], 1, 1, 0);

        $this->assertSame(
            '2 page_hits rows have been deleted. Stopped at the limit of 2 rows for this run. Any rows left wait for the next run.',
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->scriptedOutput(false), null, 2, 2)
        );
    }

    /**
     * Returns the rows that match in the window from 10 to 20 under a limit of 2 rows, once row 20 stopped matching and rows in between started to match, each with the last ID the write covers.
     *
     * @return \Generator<string, array{list<string>, int}>
     */
    public static function matchingRowsProvider(): \Generator
    {
        yield 'as many rows match as the limit has left' => [['10', '15'], 20];
        yield 'more rows match than the limit has left' => [['10', '15', '18'], 15];
    }
}
