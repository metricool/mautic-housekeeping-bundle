<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Command;

use MauticPlugin\HousekeepingBundle\Command\EventLogCleanupCommand;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class EventLogCleanupCommandInfoStyleTest extends TestCase
{
    private const GREEN         = "\033[32m";
    private const DEFAULT_COLOR = "\033[39m";
    private const ERROR_STYLE   = "\033[37;41m";
    private const DEFAULT_STYLE = "\033[39;49m";

    /**
     * Closes the info style after the cleanup's message, so the next line written to the same output keeps no color.
     *
     * @return void
     */
    public function testClosesTheInfoStyleAfterTheCleanupMessage(): void
    {
        $cleanup = $this->createMock(EventLogCleanup::class);
        $cleanup->expects($this->once())->method('deleteEventLogEntries')->willReturn('12 page_hits rows have been deleted.');
        $cleanup->expects($this->never())->method('optimizeTables');

        $tester = new CommandTester(new EventLogCleanupCommand($cleanup));

        $this->assertSame(0, $tester->execute(['--page-hits' => true], ['decorated' => true]));

        $tester->getOutput()->writeln('The next line.');

        $this->assertSame(
            self::GREEN.'12 page_hits rows have been deleted.'.self::DEFAULT_COLOR.PHP_EOL.'The next line.'.PHP_EOL,
            $tester->getDisplay()
        );
    }

    /**
     * Prints the error of a run that names no cleanup inside one error style, and closes it before the next line.
     *
     * @return void
     */
    public function testPrintsTheMissingCleanupErrorInTheErrorStyle(): void
    {
        $cleanup = $this->createMock(EventLogCleanup::class);
        $cleanup->expects($this->never())->method('deleteEventLogEntries');

        $tester = new CommandTester(new EventLogCleanupCommand($cleanup));

        $this->assertSame(1, $tester->execute(['--optimize-tables' => true], ['decorated' => true]));

        $tester->getOutput()->writeln('The next line.');

        $this->assertSame(
            self::ERROR_STYLE.'--optimize-tables needs a cleanup option, because it optimizes only the tables that the cleanup changes.'.self::DEFAULT_STYLE.PHP_EOL.'The next line.'.PHP_EOL,
            $tester->getDisplay()
        );
    }

    /**
     * Closes the info style after the optimization's message, so the next line written to the same output keeps no color.
     *
     * @return void
     */
    public function testClosesTheInfoStyleAfterTheOptimizationMessage(): void
    {
        $cleanup = $this->createMock(EventLogCleanup::class);
        $cleanup->expects($this->once())->method('deleteEventLogEntries')->willReturn('done');
        $cleanup->expects($this->once())->method('optimizeTables')->willReturn('Optimized the table the run changed: lead_event_log.');

        $tester = new CommandTester(new EventLogCleanupCommand($cleanup));

        $this->assertSame(0, $tester->execute(['--lead' => true, '--optimize-tables' => true], ['decorated' => true]));

        $tester->getOutput()->writeln('The next line.');

        $this->assertSame(
            self::GREEN.'done'.self::DEFAULT_COLOR.PHP_EOL.self::GREEN.'Optimized the table the run changed: lead_event_log.'.self::DEFAULT_COLOR.PHP_EOL.'The next line.'.PHP_EOL,
            $tester->getDisplay()
        );
    }
}
