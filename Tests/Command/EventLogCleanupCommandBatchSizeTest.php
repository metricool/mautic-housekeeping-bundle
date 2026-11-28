<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Command;

use MauticPlugin\HousekeepingBundle\Command\EventLogCleanupCommand;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

final class EventLogCleanupCommandBatchSizeTest extends TestCase
{
    /**
     * Passes the batch size given on the command line to the cleanup.
     *
     * @return void
     */
    public function testPassesTheBatchSizeToTheCleanup(): void
    {
        $eventLogCleanup = $this->createMock(EventLogCleanup::class);
        $eventLogCleanup->expects($this->once())
            ->method('deleteEventLogEntries')
            ->with(30, null, false, $this->anything(), $this->isInstanceOf(OutputInterface::class), [1, 44], 5000, null, false)
            ->willReturn('done');

        $commandTester = new CommandTester(new EventLogCleanupCommand($eventLogCleanup));
        $commandTester->execute([
            '--days-old'       => 30,
            '--page-hits'      => true,
            '--exclude-emails' => '1,44',
            '--batch-size'     => '5000',
        ]);

        $this->assertSame(0, $commandTester->getStatusCode());
    }

    /**
     * Passes no batch size to the cleanup when none is given on the command line.
     *
     * @return void
     */
    public function testLeavesTheBatchSizeOffWhenNotGiven(): void
    {
        $eventLogCleanup = $this->createMock(EventLogCleanup::class);
        $eventLogCleanup->expects($this->once())
            ->method('deleteEventLogEntries')
            ->with(30, null, false, $this->anything(), $this->isInstanceOf(OutputInterface::class), null, null, null, false)
            ->willReturn('done');

        $commandTester = new CommandTester(new EventLogCleanupCommand($eventLogCleanup));
        $commandTester->execute([
            '--days-old'  => 30,
            '--page-hits' => true,
        ]);

        $this->assertSame(0, $commandTester->getStatusCode());
    }

    /**
     * Passes the row limit and the archive option given on the command line to the cleanup.
     *
     * @return void
     */
    public function testPassesTheRowLimitAndTheArchiveToTheCleanup(): void
    {
        $eventLogCleanup = $this->createMock(EventLogCleanup::class);
        $eventLogCleanup->expects($this->once())
            ->method('deleteEventLogEntries')
            ->with(30, null, false, $this->anything(), $this->isInstanceOf(OutputInterface::class), null, 5000, 20000, true)
            ->willReturn('done');

        $commandTester = new CommandTester(new EventLogCleanupCommand($eventLogCleanup));
        $commandTester->execute([
            '--days-old'   => 30,
            '--page-hits'  => true,
            '--batch-size' => '5000',
            '--max-rows'   => '20000',
            '--archive'    => true,
        ]);

        $this->assertSame(0, $commandTester->getStatusCode());
    }

    /**
     * Rejects an option that needs a batch size when none is given, and runs no cleanup.
     *
     * @dataProvider needsBatchSizeProvider
     *
     * @param array<string, string|bool> $options
     * @param string                     $error   the error the command prints
     *
     * @return void
     */
    #[DataProvider('needsBatchSizeProvider')]
    public function testRejectsAnOptionThatNeedsABatchSizeWithoutOne(array $options, string $error): void
    {
        $eventLogCleanup = $this->createMock(EventLogCleanup::class);
        $eventLogCleanup->expects($this->never())
            ->method('deleteEventLogEntries');

        $commandTester = new CommandTester(new EventLogCleanupCommand($eventLogCleanup));
        $commandTester->execute(['--page-hits' => true] + $options);

        $this->assertStringContainsString($error, $commandTester->getDisplay());
        $this->assertSame(1, $commandTester->getStatusCode());
    }

    /**
     * Gives each option that needs a batch size, with the error the command prints without one.
     *
     * @return \Generator<string, array{array<string, string|bool>, string}>
     */
    public static function needsBatchSizeProvider(): \Generator
    {
        yield 'row limit' => [['--max-rows' => '20000'], '--max-rows needs --batch-size.'];

        yield 'archive' => [['--archive' => true], '--archive needs --batch-size.'];
    }

    /**
     * Rejects a row limit that is not a whole number above zero, and runs no cleanup.
     *
     * @dataProvider invalidRowLimitProvider
     *
     * @param string $maxRows the row limit given on the command line
     *
     * @return void
     */
    #[DataProvider('invalidRowLimitProvider')]
    public function testRejectsARowLimitThatIsNotAWholeNumberAboveZero(string $maxRows): void
    {
        $eventLogCleanup = $this->createMock(EventLogCleanup::class);
        $eventLogCleanup->expects($this->never())
            ->method('deleteEventLogEntries');

        $commandTester = new CommandTester(new EventLogCleanupCommand($eventLogCleanup));
        $commandTester->execute([
            '--page-hits'  => true,
            '--batch-size' => '5000',
            '--max-rows'   => $maxRows,
        ]);

        $this->assertStringContainsString('--max-rows must be a whole number greater than 0.', $commandTester->getDisplay());
        $this->assertSame(1, $commandTester->getStatusCode());
    }

    /**
     * Gives row limits that are not whole numbers above zero.
     *
     * @return \Generator<string, array{string}>
     */
    public static function invalidRowLimitProvider(): \Generator
    {
        yield 'zero' => ['0'];

        yield 'negative' => ['-5'];

        yield 'decimal' => ['1.5'];

        yield 'text' => ['all'];
    }
}
