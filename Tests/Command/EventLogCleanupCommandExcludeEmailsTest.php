<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Command;

use MauticPlugin\HousekeepingBundle\Command\EventLogCleanupCommand;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

final class EventLogCleanupCommandExcludeEmailsTest extends TestCase
{
    private const NO_VALID_ID_WARNING = 'Warning: --exclude-emails contained no valid IDs and will be ignored.';

    private const EMAIL_STATS_WARNING = 'Warning: --email-stats deletes the send records of closed emails. Mautic sends a segment email to every contact in its segments who has no send record, so do not send such an email again. While this plugin is enabled, Mautic rejects publishing it again. A clone has no send records either, so it goes to everyone in its segments. Choose its segments before you publish it.';

    /**
     * Hands the cleanup every whole number above 0 of --exclude-emails, once each and in the order given, and skips the other parts.
     *
     * @dataProvider validIdsProvider
     *
     * @param string    $rawValue      the value of --exclude-emails
     * @param list<int> $excludeEmails the email IDs the cleanup receives
     *
     * @return void
     */
    #[DataProvider('validIdsProvider')]
    public function testHandsTheCleanupEachValidEmailIdOnce(string $rawValue, array $excludeEmails): void
    {
        $cleanup = $this->createMock(EventLogCleanup::class);
        $cleanup->expects($this->once())
            ->method('deleteEventLogEntries')
            ->with(365, null, false, $this->anything(), $this->isInstanceOf(OutputInterface::class), $this->identicalTo($excludeEmails))
            ->willReturn('done');

        $tester = new CommandTester(new EventLogCleanupCommand($cleanup));

        $this->assertSame(0, $tester->execute(['--page-hits' => true, '--exclude-emails' => $rawValue]));
        $this->assertSame('done', trim($tester->getDisplay()));
    }

    /**
     * Returns values of --exclude-emails that hold valid IDs, each with the IDs the cleanup receives.
     *
     * @return \Generator<string, array{string, list<int>}>
     */
    public static function validIdsProvider(): \Generator
    {
        yield 'spaces around the IDs' => [' 5 , 9,12 ', [5, 9, 12]];
        yield 'a part that is not a number before valid IDs' => ['5,x,9,-3,,12', [5, 9, 12]];
        yield 'a zero among valid IDs' => ['0,5,00', [5]];
        yield 'a repeated ID' => ['5,9,5', [5, 9]];
    }

    /**
     * Warns and hands the cleanup no excluded email when --exclude-emails holds no whole number above 0.
     *
     * @dataProvider noValidIdProvider
     *
     * @param string $rawValue the value of --exclude-emails
     *
     * @return void
     */
    #[DataProvider('noValidIdProvider')]
    public function testHandsTheCleanupNoEmailWhenNoIdIsValid(string $rawValue): void
    {
        $cleanup = $this->createMock(EventLogCleanup::class);
        $cleanup->expects($this->once())
            ->method('deleteEventLogEntries')
            ->with(365, null, false, $this->anything(), $this->isInstanceOf(OutputInterface::class), $this->isNull())
            ->willReturn('done');

        $tester = new CommandTester(new EventLogCleanupCommand($cleanup));

        $this->assertSame(0, $tester->execute(['--page-hits' => true, '--exclude-emails' => $rawValue]));
        $this->assertSame(self::NO_VALID_ID_WARNING."\ndone", trim($tester->getDisplay()));
    }

    /**
     * Returns values of --exclude-emails that hold no valid ID.
     *
     * @return \Generator<string, array{string}>
     */
    public static function noValidIdProvider(): \Generator
    {
        yield 'text' => ['x'];
        yield 'zero' => ['0'];
        yield 'zero and text' => ['0,x'];
        yield 'only commas and spaces' => [' , '];
    }

    /**
     * Hands the cleanup the given emails first and then the segment emails, each once and as a list, when a segment email repeats a given one.
     *
     * @return void
     */
    public function testHandsTheCleanupTheGivenAndSegmentEmailsAsAList(): void
    {
        $cleanup = $this->createMock(EventLogCleanup::class);
        $cleanup->method('findSegmentEmails')->willReturn(['emails' => [9, 3], 'segments' => []]);
        $cleanup->expects($this->once())
            ->method('deleteEventLogEntries')
            ->with(365, null, false, $this->anything(), $this->isInstanceOf(OutputInterface::class), $this->identicalTo([5, 9, 3]))
            ->willReturn('done');

        $tester = new CommandTester(new EventLogCleanupCommand($cleanup));

        $this->assertSame(0, $tester->execute(['--exclude-emails' => '5,9', '--exclude-segment-emails' => null, '--email-stats' => true]));
        $this->assertSame("Segment filters name 2 emails, which the run excludes too: 9, 3.\n".self::EMAIL_STATS_WARNING."\ndone", trim($tester->getDisplay()));
    }
}
