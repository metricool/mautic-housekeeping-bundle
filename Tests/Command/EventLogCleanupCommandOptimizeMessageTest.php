<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Command;

use MauticPlugin\HousekeepingBundle\Command\EventLogCleanupCommand;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class EventLogCleanupCommandOptimizeMessageTest extends TestCase
{
    private const GREEN = "\033[32m";
    private const YELLOW = "\033[33m";
    private const DEFAULT_COLOR = "\033[39m";

    /**
     * Prints the optimization message inside one info style, so it shows green up to where the message itself closes that style.
     *
     * @dataProvider messageProvider
     *
     * @param string $message the message the optimization returns
     * @param string $display what a terminal with colors shows
     *
     * @return void
     */
    #[DataProvider('messageProvider')]
    public function testPrintsTheOptimizationMessageInTheInfoStyle(string $message, string $display): void
    {
        $cleanup = $this->createMock(EventLogCleanup::class);
        $cleanup->expects($this->once())->method('deleteEventLogEntries')->willReturn('done');
        $cleanup->expects($this->once())->method('optimizeTables')->willReturn($message);

        $tester = new CommandTester(new EventLogCleanupCommand($cleanup));

        $this->assertSame(0, $tester->execute(['--lead' => true, '--optimize-tables' => true], ['decorated' => true]));
        $this->assertSame(self::GREEN.'done'.self::DEFAULT_COLOR.PHP_EOL.$display.PHP_EOL, $tester->getDisplay());
    }

    /**
     * Returns messages of the optimization, each with what a terminal with colors shows for it.
     *
     * @return \Generator<string, array{string, string}>
     */
    public static function messageProvider(): \Generator
    {
        yield 'a plain message' => [
            'Optimized the table the run changed: lead_event_log.',
            self::GREEN.'Optimized the table the run changed: lead_event_log.'.self::DEFAULT_COLOR,
        ];
        yield 'a message that closes the info style' => [
            'Optimized 3 tables.</info> <comment>2 tables were skipped.</comment>',
            self::GREEN.'Optimized 3 tables.'.self::DEFAULT_COLOR.' '.self::YELLOW.'2 tables were skipped.'.self::DEFAULT_COLOR,
        ];
    }
}
