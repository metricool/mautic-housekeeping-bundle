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
     * Closes the info style after the optimization's message, so the next line written to the same output keeps no color.
     *
     * @return void
     */
    public function testClosesTheInfoStyleAfterTheOptimizationMessage(): void
    {
        $cleanup = $this->createMock(EventLogCleanup::class);
        $cleanup->expects($this->never())->method('deleteEventLogEntries');
        $cleanup->expects($this->once())->method('optimizeTables')->willReturn('All tables have been optimized.');

        $tester = new CommandTester(new EventLogCleanupCommand($cleanup));

        $this->assertSame(0, $tester->execute(['--optimize-tables' => true], ['decorated' => true]));

        $tester->getOutput()->writeln('The next line.');

        $this->assertSame(
            self::GREEN.'All tables have been optimized.'.self::DEFAULT_COLOR.PHP_EOL.'The next line.'.PHP_EOL,
            $tester->getDisplay()
        );
    }
}
