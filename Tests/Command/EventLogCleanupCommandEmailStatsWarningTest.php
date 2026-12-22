<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Command;

use MauticPlugin\HousekeepingBundle\Command\EventLogCleanupCommand;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class EventLogCleanupCommandEmailStatsWarningTest extends TestCase
{
    private const WARNING = 'Warning: --email-stats deletes the send records of closed emails. Mautic sends a segment email to every contact in its segments who has no send record, so do not send such an email again. While this plugin is enabled, Mautic rejects publishing it again. A clone has no send records either, so it goes to everyone in its segments. Choose its segments before you publish it.';

    private const GREEN         = "\033[32m";
    private const YELLOW        = "\033[33m";
    private const DEFAULT_COLOR = "\033[39m";

    /**
     * Prints the warning once, in the comment style, before the cleanup's message, on a real run and on a dry run.
     *
     * @dataProvider emailStatsOptionsProvider
     *
     * @param array<string, mixed> $options the options given
     *
     * @return void
     */
    #[DataProvider('emailStatsOptionsProvider')]
    public function testWarnsBeforeTheCleanupThatACleanedEmailMustNotBeSentAgain(array $options): void
    {
        $tester = $this->testerOfOneRun();

        $this->assertSame(0, $tester->execute($options, ['decorated' => true]));

        $tester->getOutput()->writeln('The next line.');

        $this->assertSame(
            self::YELLOW.self::WARNING.self::DEFAULT_COLOR.PHP_EOL.self::GREEN.'done'.self::DEFAULT_COLOR.PHP_EOL.'The next line.'.PHP_EOL,
            $tester->getDisplay()
        );
    }

    /**
     * Returns options that select --email-stats.
     *
     * @return \Generator<string, array{array<string, mixed>}>
     */
    public static function emailStatsOptionsProvider(): \Generator
    {
        yield 'a real run' => [['--email-stats' => true]];
        yield 'a dry run' => [['--email-stats' => true, '--dry-run' => true]];
        yield 'a run with another cleanup' => [['--email-stats' => true, '--page-hits' => true]];
    }

    /**
     * Prints no warning when the run does not select --email-stats.
     *
     * @dataProvider otherOptionsProvider
     *
     * @param array<string, mixed> $options the options given
     *
     * @return void
     */
    #[DataProvider('otherOptionsProvider')]
    public function testPrintsNoWarningWithoutEmailStats(array $options): void
    {
        $tester = $this->testerOfOneRun();

        $this->assertSame(0, $tester->execute($options));
        $this->assertSame('done', trim($tester->getDisplay()));
    }

    /**
     * Returns options that do not select --email-stats.
     *
     * @return \Generator<string, array{array<string, mixed>}>
     */
    public static function otherOptionsProvider(): \Generator
    {
        yield 'the tokens' => [['--email-stats-tokens' => true]];
        yield 'the tokens on a dry run' => [['--email-stats-tokens' => true, '--dry-run' => true]];
        yield 'every other cleanup' => [['--campaign-lead' => true, '--lead' => true, '--page-hits' => true, '--anonymous-contacts' => true, '--ip-addresses' => true, '--batch-size' => '5']];
    }

    /**
     * Returns a tester of the command on a cleanup that must run once.
     *
     * @return CommandTester the tester
     */
    private function testerOfOneRun(): CommandTester
    {
        $cleanup = $this->createMock(EventLogCleanup::class);
        $cleanup->expects($this->once())->method('deleteEventLogEntries')->willReturn('done');

        return new CommandTester(new EventLogCleanupCommand($cleanup));
    }
}
