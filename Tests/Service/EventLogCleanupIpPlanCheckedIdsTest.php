<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use Doctrine\DBAL\ArrayParameterType;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupIpPlanCheckedIdsTest extends TestCase
{
    use ScriptedConnection;

    private const IP_KEYS    = 'SELECT k.TABLE_SCHEMA = k.REFERENCED_TABLE_SCHEMA AS same_database, k.TABLE_SCHEMA AS child_schema, k.TABLE_NAME AS child_table, k.COLUMN_NAME AS child_column, k.REFERENCED_COLUMN_NAME AS referenced_column FROM information_schema.KEY_COLUMN_USAGE k WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :table';
    private const IP_TABLES  = "SELECT c.TABLE_NAME AS table_name, c.COLUMN_NAME AS column_name FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE' AND c.COLUMN_NAME IN (:columns)";
    private const COUNT_SQL  = 'SELECT COUNT(*) FROM prefix_table_ip_addresses a WHERE a.id > :lastId AND a.id <= :toId AND NOT EXISTS (SELECT 1 FROM prefix_table_page_hits u WHERE u.ip_id = a.id)';
    private const USERS_LINE = 'Tables that can hold an ip_addresses ID: prefix_table_page_hits.ip_id';

    /**
     * Prints, on a verbose dry run, which IDs it checks as soon as one ID is older than the newest million, and no such line when none is.
     *
     * @dataProvider highestIdProvider
     *
     * @param string                                                                                      $highestId  the highest ID of ip_addresses
     * @param list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> $countCalls the counts of the windows checked, with their answers
     * @param list<string>                                                                                $lines      the lines the run prints
     * @param string                                                                                      $message    the run's message
     *
     * @return void
     */
    #[DataProvider('highestIdProvider')]
    public function testPrintsTheCheckedIdsOnlyWhenAnIdIsOldEnough(string $highestId, array $countCalls, array $lines, string $message): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::IP_KEYS, ['table' => 'prefix_table_ip_addresses'], ['table' => \PDO::PARAM_STR], [
                ['same_database' => '1', 'child_schema' => 'mautic', 'child_table' => 'prefix_table_page_hits', 'child_column' => 'ip_id', 'referenced_column' => 'id'],
            ]],
            ['query', self::IP_TABLES, ['columns' => ['ip_id']], ['columns' => ArrayParameterType::STRING], [
                ['table_name' => 'prefix_table_page_hits', 'column_name' => 'ip_id'],
            ]],
            ['query', 'SELECT MAX(id) FROM prefix_table_ip_addresses', [], [], $highestId],
            ...$countCalls,
        ], 0, 0, 0);

        $this->assertSame(
            $message,
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, true, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(true))
        );
        $this->assertSame(
            array_map(static fn (string $line): string => 'line: '.$line, $lines),
            array_values(array_filter($this->events, static fn (string $event): bool => str_starts_with($event, 'line: ')))
        );
    }

    /**
     * Returns the highest IDs on each side of the newest million, with the windows counted, the lines printed and the message of each run.
     *
     * @return \Generator<string, array{0: string, 1: list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}>, 2: list<string>, 3: string}> the cases
     */
    public static function highestIdProvider(): \Generator
    {
        yield 'one ID older than the newest million' => [
            '1000001',
            [['query', self::COUNT_SQL, ['lastId' => 0, 'toId' => 1], ['lastId' => \PDO::PARAM_INT, 'toId' => \PDO::PARAM_INT], '1']],
            [
                self::USERS_LINE,
                'Checking ip_addresses IDs up to 1, slice 1 of 1, in blocks of 100000. The newest 1000000 IDs are left out.',
                self::COUNT_SQL,
                'IDs 1 to 1: 1 would be deleted.',
            ],
            '1 ip_addresses rows would have been deleted. This is a dry run. The ip_addresses cleanup checked every ID up to 1 and left out the newest 1000000 IDs.',
        ];

        yield 'no ID older than the newest million' => [
            '1000000',
            [],
            [self::USERS_LINE, self::COUNT_SQL],
            '0 ip_addresses rows would have been deleted. This is a dry run. The ip_addresses cleanup checked no IDs, because none is older than the newest 1000000.',
        ];
    }
}
