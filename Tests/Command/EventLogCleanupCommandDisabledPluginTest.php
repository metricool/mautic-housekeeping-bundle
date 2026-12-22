<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Command;

use Doctrine\DBAL\Connection;
use MauticPlugin\HousekeepingBundle\Command\EventLogCleanupCommand;
use MauticPlugin\HousekeepingBundle\Integration\Config;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Tester\CommandTester;

final class EventLogCleanupCommandDisabledPluginTest extends TestCase
{
    private const NOT_ENABLED = 'Mautic Housekeeping is currently not enabled. To use it, please enable the plugin in your Mautic plugin management.';

    private const GREEN         = "\033[32m";
    private const DEFAULT_COLOR = "\033[39m";

    /**
     * Prints only that the plugin is not enabled, in the info style, ends with exit code 0 and never uses the database while the plugin is disabled.
     *
     * @dataProvider rightOptionsProvider
     *
     * @param array<string, mixed> $options the options given
     *
     * @return void
     */
    #[DataProvider('rightOptionsProvider')]
    public function testPrintsOnlyThatThePluginIsNotEnabled(array $options): void
    {
        $tester = $this->testerOn(false);

        $this->assertSame(0, $tester->execute($options, ['decorated' => true]));

        $tester->getOutput()->writeln('The next line.');

        $this->assertSame(self::GREEN.self::NOT_ENABLED.self::DEFAULT_COLOR.PHP_EOL.'The next line.'.PHP_EOL, $tester->getDisplay());
    }

    /**
     * Returns options that would each run a different step of the command if the plugin were enabled.
     *
     * @return \Generator<string, array{array<string, mixed>}>
     */
    public static function rightOptionsProvider(): \Generator
    {
        yield 'a cleanup' => [['--lead' => true]];
        yield 'a dry run' => [['--lead' => true, '--dry-run' => true]];
        yield 'the optimization' => [['--lead' => true, '--optimize-tables' => true]];
        yield 'the segment filters' => [['--email-stats' => true, '--exclude-segment-emails' => null]];
        yield 'every step' => [['--email-stats' => true, '--exclude-segment-emails' => null, '--unlink-segments' => true, '--ip-addresses' => true, '--ip-slice' => '2/3', '--batch-size' => '5', '--archive' => true, '--optimize-tables' => true]];
    }

    /**
     * Reports a wrong option with exit code 1 while the plugin is disabled, and does not say that the plugin is not enabled.
     *
     * @dataProvider wrongOptionsProvider
     *
     * @param array<string, mixed> $options the options given
     * @param string               $error   the error the command prints
     *
     * @return void
     */
    #[DataProvider('wrongOptionsProvider')]
    public function testReportsAWrongOptionWhileThePluginIsDisabled(array $options, string $error): void
    {
        $tester = $this->testerOn(false);

        $this->assertSame(1, $tester->execute($options));
        $this->assertSame($error, trim($tester->getDisplay()));
    }

    /**
     * Returns wrong options, each with the error the command prints for them.
     *
     * @return \Generator<string, array{array<string, mixed>, string}>
     */
    public static function wrongOptionsProvider(): \Generator
    {
        yield 'the optimization alone' => [['--optimize-tables' => true], '--optimize-tables needs a cleanup option, because it optimizes only the tables that the cleanup changes.'];
        yield 'an age that is not a number' => [['--lead' => true, '--days-old' => 'x'], '--days-old must be a whole number of days.'];
        yield 'the segment emails without a cleanup that reads them' => [['--lead' => true, '--exclude-segment-emails' => null], '--exclude-segment-emails needs --email-stats, --email-stats-tokens or --page-hits.'];
    }

    /**
     * Prints the database error with exit code 1, and never uses the database again, when the plugin's state cannot be read.
     *
     * @return void
     */
    public function testReportsThatThePluginStateCannotBeRead(): void
    {
        $tester = $this->testerOn(new \RuntimeException('Lost connection'));

        $this->assertSame(1, $tester->execute(['--email-stats' => true, '--exclude-segment-emails' => null, '--optimize-tables' => true]));
        $this->assertSame('Deletion of Log Rows failed because of database error: Lost connection', trim($tester->getDisplay()));
    }

    /**
     * Returns a tester of the command with the real cleanup, on a connection that must never be used.
     *
     * @param bool|\Throwable $publishedState whether the plugin is published, or the error that reading it throws
     *
     * @return CommandTester the tester
     */
    private function testerOn(bool|\Throwable $publishedState): CommandTester
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method($this->anything());

        $config = $this->createStub(Config::class);
        $config->method('isPublished')->willReturnCallback(static fn (): bool => $publishedState instanceof \Throwable ? throw $publishedState : $publishedState);

        return new CommandTester(new EventLogCleanupCommand(new EventLogCleanup($connection, 'prefix_table_', $config, $this->createStub(LoggerInterface::class))));
    }
}
