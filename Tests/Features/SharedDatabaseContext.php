<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Features;

use Codeception\Attribute\Given;
use Codeception\Attribute\Then;
use PHPUnit\Framework\Assert;

final class SharedDatabaseContext
{
    /**
     * Keeps the records of the scenario.
     *
     * @param ScenarioRecords $records the records of the scenario
     */
    public function __construct(
        private readonly ScenarioRecords $records,
    ) {
    }

    /**
     * Creates a table of another application in Mautic's database, with two old rows and the free space of a deleted one.
     *
     * @param string $table the full table name, which gets no Mautic prefix
     *
     * @return void
     */
    #[Given('another application has the table :table in the same database')]
    public function createOtherApplicationTable(string $table): void
    {
        $this->records->fixtures()->createOtherApplicationTable($table);
    }

    /**
     * Checks that the command's output names this Mautic table as the only one it optimized.
     *
     * @param string $table the Mautic table name without prefix
     *
     * @return void
     */
    #[Then('the run optimized only the table :table')]
    public function checkOnlyOptimizedTable(string $table): void
    {
        Assert::assertStringContainsString('Optimized the table the run changed: '.$this->records->table($table).'.', $this->records->output);
    }

    /**
     * Checks that the other application's table still has the free space of its deleted row, which an optimization would have given back.
     *
     * @param string $table the full table name
     *
     * @return void
     */
    #[Then('the table :table of the other application was not optimized')]
    public function checkOtherTableNotOptimized(string $table): void
    {
        Assert::assertGreaterThan(0, $this->records->fixtures()->freeSpaceOf($table), 'The table '.$table.' was optimized.');
    }

    /**
     * Checks how many rows the other application's table has.
     *
     * @param string $table the full table name
     * @param string $count the expected number of rows
     *
     * @return void
     */
    #[Then('the table :table of the other application has :count row(s)')]
    public function checkOtherTableRowCount(string $table, string $count): void
    {
        Assert::assertSame((int) $count, $this->records->countOf('SELECT COUNT(*) FROM '.$table));
    }
}
