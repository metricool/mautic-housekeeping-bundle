<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Features;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Test\EnvLoader;
use MauticPlugin\HousekeepingBundle\Service\DatabaseValue;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class TestInstall
{
    private static ?\AppTestKernel $kernel = null;

    private static ?ScenarioRecords $records = null;

    /**
     * @var list<string>|null
     */
    private static ?array $installTables = null;

    /**
     * @var array<string, list<array<string, mixed>>>
     */
    private static array $installRows = [];

    /**
     * Boots a new test kernel for a scenario, on the database as it was right after the install, and installs it on the first call.
     *
     * @param ScenarioRecords $records the records of the new scenario, which replace those of the scenario before
     *
     * @return void
     */
    public static function bootKernel(ScenarioRecords $records): void
    {
        if (null === self::$kernel) {
            self::loadEnvironment();
        } else {
            self::$kernel->shutdown();
        }

        self::$records?->clearSavedRows();
        self::$records = $records;

        $kernel = new \AppTestKernel('test', false);
        $kernel->boot();
        self::$kernel = $kernel;
        $connection   = self::connection();

        if (null === self::$installTables) {
            self::install($kernel);
            self::$installTables = self::baseTables($connection);
            self::$installRows   = self::rowsOf($connection, self::$installTables);
        }

        self::restore($connection, self::$installTables, self::$installRows);
    }

    /**
     * Returns the kernel of the current scenario.
     *
     * @return \AppTestKernel the booted kernel
     */
    public static function kernel(): \AppTestKernel
    {
        if (null === self::$kernel) {
            throw new \LogicException('No scenario has booted the test kernel yet.');
        }

        return self::$kernel;
    }

    /**
     * Returns the database connection of the current scenario.
     *
     * @return Connection the connection
     */
    public static function connection(): Connection
    {
        return self::kernel()->getContainer()->get('doctrine.dbal.default_connection');
    }

    /**
     * Returns the entity manager of the current scenario.
     *
     * @return EntityManagerInterface the entity manager
     */
    public static function entityManager(): EntityManagerInterface
    {
        return self::kernel()->getContainer()->get('doctrine.orm.entity_manager');
    }

    /**
     * Sets the test environment and the table prefix that Mautic's PHPUnit setup sets.
     *
     * @return void
     */
    private static function loadEnvironment(): void
    {
        $_SERVER['APP_ENV']   = $_ENV['APP_ENV'] = 'test';
        $_SERVER['APP_DEBUG'] = $_ENV['APP_DEBUG'] = '0';
        putenv('APP_ENV=test');
        putenv('APP_DEBUG=0');
        putenv('SYMFONY_DEPRECATIONS_HELPER=weak');
        EnvLoader::load();

        $prefix = getenv('MAUTIC_DB_PREFIX');
        \defined('MAUTIC_TABLE_PREFIX') || \define('MAUTIC_TABLE_PREFIX', false === $prefix ? 'test_' : $prefix);
    }

    /**
     * Creates the database, its schema and the fixtures of a new Mautic install, so Mautic's PHPUnit tests prepare it again afterwards.
     *
     * @param \AppTestKernel $kernel the booted kernel
     *
     * @return void
     */
    private static function install(\AppTestKernel $kernel): void
    {
        self::removePreparedMarker($kernel);

        $application = new Application($kernel);
        $application->setAutoExit(false);

        $commands = [
            ['command' => 'doctrine:database:drop', '--if-exists' => true, '--force' => true],
            ['command' => 'doctrine:database:create'],
            ['command' => 'doctrine:schema:create'],
            ['command' => 'doctrine:fixtures:load', '--group' => ['group_install'], '--append' => true],
        ];

        foreach ($commands as $command) {
            $output = new BufferedOutput();
            $input  = new ArrayInput($command);
            $input->setInteractive(false);

            if (0 !== $application->run($input, $output)) {
                throw new \RuntimeException(\sprintf('%s failed: %s', $command['command'], $output->fetch()));
            }
        }
    }

    /**
     * Removes the file by which Mautic's PHPUnit tests skip their own install of the test database.
     *
     * @param \AppTestKernel $kernel the booted kernel
     *
     * @return void
     */
    private static function removePreparedMarker(\AppTestKernel $kernel): void
    {
        $preparedMarker = \sprintf('%s/prepared-%s.sql', $kernel->getCacheDir(), DatabaseValue::toText(self::connection()->getParams()['dbname'] ?? ''));

        if (is_file($preparedMarker) && !unlink($preparedMarker)) {
            throw new \RuntimeException('Cannot remove '.$preparedMarker.', so Mautic\'s PHPUnit tests would trust a database the features replace.');
        }
    }

    /**
     * Returns the names of the database's base tables.
     *
     * @param Connection $connection the database connection
     *
     * @return list<string> the table names
     */
    private static function baseTables(Connection $connection): array
    {
        $tables = [];

        foreach ($connection->fetchFirstColumn("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'") as $table) {
            if (\is_string($table)) {
                $tables[] = $table;
            }
        }

        return $tables;
    }

    /**
     * Returns the rows of every table that has some.
     *
     * @param Connection   $connection the database connection
     * @param list<string> $tables     the table names
     *
     * @return array<string, list<array<string, mixed>>> the rows by table
     */
    private static function rowsOf(Connection $connection, array $tables): array
    {
        $rows = [];

        foreach ($tables as $table) {
            $tableRows = $connection->fetchAllAssociative('SELECT * FROM '.$connection->quoteIdentifier($table));

            if ([] !== $tableRows) {
                $rows[$table] = $tableRows;
            }
        }

        return $rows;
    }

    /**
     * Puts the database back to the tables and rows it had right after the install.
     *
     * @param Connection                                $connection the database connection
     * @param list<string>                              $tables     the tables of the install
     * @param array<string, list<array<string, mixed>>> $rows       the rows of the install by table
     *
     * @return void
     */
    private static function restore(Connection $connection, array $tables, array $rows): void
    {
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 0');

        foreach (array_diff(self::baseTables($connection), $tables) as $addedTable) {
            $connection->executeStatement('DROP TABLE '.$connection->quoteIdentifier($addedTable));
        }

        foreach ($tables as $table) {
            $connection->executeStatement('DELETE FROM '.$connection->quoteIdentifier($table));
        }

        foreach ($rows as $table => $tableRows) {
            foreach ($tableRows as $row) {
                self::insertRow($connection, $table, $row);
            }
        }

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS = 1');
    }

    /**
     * Inserts one row into a table, whatever its column names.
     *
     * @param Connection           $connection the database connection
     * @param string               $table      the table name
     * @param array<string, mixed> $row        the row by column name
     *
     * @return void
     */
    private static function insertRow(Connection $connection, string $table, array $row): void
    {
        $columns = array_map(static fn (string $column): string => $connection->quoteIdentifier($column), array_keys($row));

        $connection->executeStatement(
            \sprintf(
                'INSERT INTO %s (%s) VALUES (%s)',
                $connection->quoteIdentifier($table),
                implode(', ', $columns),
                implode(', ', array_fill(0, \count($row), '?')),
            ),
            array_values($row),
        );
    }
}
