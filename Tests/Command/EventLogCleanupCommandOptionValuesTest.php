<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Command;

use MauticPlugin\HousekeepingBundle\Command\EventLogCleanupCommand;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

final class EventLogCleanupCommandOptionValuesTest extends TestCase
{
    /**
     * Passes a batch size and a row limit given as integers on to the cleanup as they are.
     *
     * @return void
     */
    public function testPassesIntegerOptionsOn(): void
    {
        $eventLogCleanup = $this->createMock(EventLogCleanup::class);
        $eventLogCleanup->expects($this->once())
            ->method('deleteEventLogEntries')
            ->with(30, null, false, $this->anything(), $this->isInstanceOf(OutputInterface::class), null, 5000, 20000, false)
            ->willReturn('done');

        $commandTester = new CommandTester(new EventLogCleanupCommand($eventLogCleanup));
        $commandTester->execute(['--days-old' => 30, '--page-hits' => true, '--batch-size' => 5000, '--max-rows' => 20000]);

        $this->assertSame(0, $commandTester->getStatusCode());
    }

    /**
     * Reads a batch size with leading zeros as the number it holds.
     *
     * @return void
     */
    public function testReadsLeadingZeros(): void
    {
        $eventLogCleanup = $this->createMock(EventLogCleanup::class);
        $eventLogCleanup->expects($this->once())
            ->method('deleteEventLogEntries')
            ->with(30, null, false, $this->anything(), $this->isInstanceOf(OutputInterface::class), null, 7, null, false)
            ->willReturn('done');

        $commandTester = new CommandTester(new EventLogCleanupCommand($eventLogCleanup));
        $commandTester->execute(['--days-old' => 30, '--page-hits' => true, '--batch-size' => '007']);

        $this->assertSame(0, $commandTester->getStatusCode());
    }

    /**
     * Rejects a batch size of zero, given as an integer or as text, and a batch size that is not a whole number.
     *
     * @dataProvider notPositiveProvider
     *
     * @param mixed $batchSize the value of --batch-size
     *
     * @return void
     */
    #[DataProvider('notPositiveProvider')]
    public function testRejectsABatchSizeThatIsNotAPositiveWholeNumber(mixed $batchSize): void
    {
        $eventLogCleanup = $this->createMock(EventLogCleanup::class);
        $eventLogCleanup->expects($this->never())
            ->method('deleteEventLogEntries');

        $commandTester = new CommandTester(new EventLogCleanupCommand($eventLogCleanup));
        $commandTester->execute(['--page-hits' => true, '--batch-size' => $batchSize]);

        $this->assertSame(1, $commandTester->getStatusCode());
        $this->assertSame('--batch-size must be a whole number greater than 0.', trim($commandTester->getDisplay()));
    }

    /**
     * Returns values of --batch-size that are not a whole number greater than 0.
     *
     * @return \Generator<string, array{mixed}>
     */
    public static function notPositiveProvider(): \Generator
    {
        yield 'the integer 0' => [0];
        yield 'the text 0' => ['0'];
        yield 'a fraction' => ['1.5'];
    }

    /**
     * Rejects a batch size given as an array with the same message, and without the warning PHP gives for an array read as text.
     *
     * @group new-rejection
     *
     * @return void
     */
    #[Group('new-rejection')]
    public function testRejectsABatchSizeGivenAsAnArray(): void
    {
        $eventLogCleanup = $this->createMock(EventLogCleanup::class);
        $eventLogCleanup->expects($this->never())
            ->method('deleteEventLogEntries');

        $commandTester = new CommandTester(new EventLogCleanupCommand($eventLogCleanup));
        $commandTester->execute(['--page-hits' => true, '--batch-size' => ['5000']]);

        $this->assertSame(1, $commandTester->getStatusCode());
        $this->assertSame('--batch-size must be a whole number greater than 0.', trim($commandTester->getDisplay()));
    }
}
