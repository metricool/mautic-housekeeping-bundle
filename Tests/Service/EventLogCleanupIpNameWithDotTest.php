<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use Doctrine\DBAL\ArrayParameterType;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupIpNameWithDotTest extends TestCase
{
    use ScriptedConnection;

    private const IP_KEYS_SQL   = 'SELECT k.TABLE_SCHEMA = k.REFERENCED_TABLE_SCHEMA AS same_database, k.TABLE_SCHEMA AS child_schema, k.TABLE_NAME AS child_table, k.COLUMN_NAME AS child_column, k.REFERENCED_COLUMN_NAME AS referenced_column FROM information_schema.KEY_COLUMN_USAGE k WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :table';
    private const IP_TABLES_SQL = "SELECT c.TABLE_NAME AS table_name, c.COLUMN_NAME AS column_name FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE' AND c.COLUMN_NAME IN (:columns)";

    /**
     * Rejects a table with the address column whose name holds a dot, naming everything after the first dot as the name that is not plain, before any other query.
     *
     * @dataProvider tableWithDotProvider
     *
     * @param string $tableWithDot the name of the table with the address column, holding a dot
     * @param string $message      the message the run stops with
     *
     * @return void
     */
    #[DataProvider('tableWithDotProvider')]
    public function testRejectsATableNameWithADotBeforeAnyOtherQuery(string $tableWithDot, string $message): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::IP_KEYS_SQL, ['table' => 'prefix_table_ip_addresses'], ['table' => \PDO::PARAM_STR], [
                ['same_database' => '1', 'child_schema' => 'mautic', 'child_table' => 'prefix_table_page_hits', 'child_column' => 'ip_id', 'referenced_column' => 'id'],
            ]],
            ['query', self::IP_TABLES_SQL, ['columns' => ['ip_id']], ['columns' => ArrayParameterType::STRING], [
                ['table_name' => 'prefix_table_page_hits', 'column_name' => 'ip_id'],
                ['table_name' => $tableWithDot, 'column_name' => 'ip_id'],
            ]],
        ], 0, 0, 0);

        try {
            $this->cleanupOn($connection)->deleteEventLogEntries(4, null, false, [EventLogCleanup::IP_ADDRESSES => true], $this->scriptedOutput(true), null, 2);
            $thrownMessage = 'no rejection';
        } catch (\RuntimeException $exception) {
            $thrownMessage = $exception->getMessage();
        }

        $this->assertSame($message, $thrownMessage);
        $this->assertSame(['query: '.self::IP_KEYS_SQL, 'query: '.self::IP_TABLES_SQL], $this->events);
    }

    /**
     * Returns table names that hold one or two dots, outside and inside the archive, with the message each run stops with.
     *
     * @return \Generator<string, array{0: string, 1: string}> the cases
     */
    public static function tableWithDotProvider(): \Generator
    {
        yield 'a table outside the archive with one dot' => [
            'prefix_table_page.hits_copy',
            'Cannot clean prefix_table_ip_addresses, because hits_copy.ip_id is not a plain table or column name.',
        ];

        yield 'an archive table with one dot' => [
            'prefix_table_housekeeping_archive_page.hits',
            'Cannot clean prefix_table_ip_addresses, because hits.ip_id is not a plain table or column name.',
        ];

        yield 'a table with two dots' => [
            'prefix_table_page.hits.copy',
            'Cannot clean prefix_table_ip_addresses, because hits.copy.ip_id is not a plain table or column name.',
        ];
    }
}
