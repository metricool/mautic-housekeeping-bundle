<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Command;

use MauticPlugin\HousekeepingBundle\Command\EventLogCleanupCommand;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

final class EventLogCleanupCommandFlowTest extends TestCase
{
    private const COMBINATION = 'The combination of "-t" flag with either "-m" flag or "-c" flag or "-l" flag is not supported/possible. You can only combine the "-t" flag with "-d" flag and/or "-r" flag.';

    private const NO_CLEANUP = 'Name at least one cleanup: --campaign-lead, --cmp-id, --lead, --lead-object, --email-stats, --email-stats-tokens, --page-hits, --anonymous-contacts or --ip-addresses.';

    private const OPTIMIZE_ALONE = '--optimize-tables needs a cleanup option, because it optimizes only the tables that the cleanup changes.';

    private const EMAIL_STATS_WARNING = 'Warning: --email-stats deletes the send records of closed emails. Mautic sends a segment email to every contact in its segments who has no send record, so do not send such an email again. While this plugin is enabled, Mautic rejects publishing it again. A clone has no send records either, so it goes to everyone in its segments. Choose its segments before you publish it.';

    /**
     * @var list<string>
     */
    private array $calls = [];

    /**
     * Reports only the first wrong option, in the order the command checks them, and runs nothing.
     *
     * @dataProvider wrongOptionsProvider
     *
     * @param array<string, mixed> $options the options given
     * @param string               $display what the command prints
     *
     * @return void
     */
    #[DataProvider('wrongOptionsProvider')]
    public function testReportsTheFirstWrongOptionOnly(array $options, string $display): void
    {
        $cleanup = $this->createMock(EventLogCleanup::class);
        $cleanup->expects($this->never())->method('deleteEventLogEntries');
        $cleanup->expects($this->never())->method('findSegmentEmails');

        $tester = new CommandTester(new EventLogCleanupCommand($cleanup));

        $this->assertSame(1, $tester->execute($options));
        $this->assertSame($display, trim($tester->getDisplay()));
    }

    /**
     * Returns combinations of wrong options, each with what the command prints for them.
     *
     * @return \Generator<string, array{array<string, mixed>, string}>
     */
    public static function wrongOptionsProvider(): \Generator
    {
        yield 'the batch size before the row limit' => [['--batch-size' => 'x', '--max-rows' => 'y'], '--batch-size must be a whole number greater than 0.'];
        yield 'the row limit' => [['--max-rows' => 'y'], '--max-rows must be a whole number greater than 0.'];
        yield 'the first option that needs a batch size' => [['--archive' => true, '--unlink-segments' => true], '--archive needs --batch-size.'];
        yield 'the unlink before the slice' => [['--batch-size' => '5', '--unlink-segments' => true, '--ip-slice' => 'bad'], '--unlink-segments needs --email-stats.'];
        yield 'the slice before the segment fields' => [['--batch-size' => '5', '--ip-slice' => 'bad', '--exclude-segment-emails' => 'bad!'], '--ip-slice must be N/M, two whole numbers with N from 1 to M and M from 1 to 1000, for example 5/31.'];
        yield 'a slice without its cleanup' => [['--batch-size' => '5', '--ip-slice' => '1/2', '--exclude-segment-emails' => 'bad!'], '--ip-slice needs --ip-addresses.'];
        yield 'the segment fields before the age' => [['--exclude-segment-emails' => 'bad!', '--days-old' => 'x'], '--exclude-segment-emails takes filter field names made of letters, digits and underscores, separated by commas.'];
        yield 'the age before the excluded emails' => [['--days-old' => 'x', '--exclude-emails' => 'x', '--lead-object' => ','], '--days-old must be a whole number of days.'];
        yield 'an age with no value' => [['--days-old' => null], '--days-old must be a whole number of days.'];
        yield 'an empty age' => [['--days-old' => ''], '--days-old must be a whole number of days.'];
        yield 'a negative age' => [['--days-old' => '-5'], '--days-old must be a whole number of days.'];
        yield 'a negative age given as a number' => [['--days-old' => -1], '--days-old must be a whole number of days.'];
        yield 'an age with a fraction' => [['--days-old' => '1.5'], '--days-old must be a whole number of days.'];
        yield 'the segment fields before the excluded emails' => [['--exclude-segment-emails' => 'bad!', '--exclude-emails' => 'x', '--lead-object' => ','], '--exclude-segment-emails takes filter field names made of letters, digits and underscores, separated by commas.'];
        yield 'the excluded emails warning before the lead objects' => [['--exclude-emails' => 'x', '--lead-object' => ','], "Warning: --exclude-emails contained no valid IDs and will be ignored.\n--lead-object needs at least one object name."];
        yield 'the tokens with a campaign' => [['--email-stats-tokens' => true, '--cmp-id' => '5'], self::COMBINATION];
        yield 'the tokens with lead objects' => [['--email-stats-tokens' => true, '--lead-object' => 'segment'], self::COMBINATION];
        yield 'the segment emails without an operation that reads them' => [['--exclude-segment-emails' => null, '--lead' => true], '--exclude-segment-emails needs --email-stats, --email-stats-tokens or --page-hits.'];
    }

    /**
     * Reads an age of 0 days as 0, and a campaign given with no value as 0, so the campaign cleanup runs for campaign 0.
     *
     * @dataProvider zeroAgeProvider
     *
     * @param int|string $daysOld the age of 0 days, as text or as a number
     *
     * @return void
     */
    #[DataProvider('zeroAgeProvider')]
    public function testReadsAnAgeOfZeroAndACampaignWithNoValueAsZero(int|string $daysOld): void
    {
        $cleanup = $this->createMock(EventLogCleanup::class);
        $cleanup->expects($this->once())
            ->method('deleteEventLogEntries')
            ->with(0, 0, false, [
                EventLogCleanup::CAMPAIGN_LEAD_EVENTS => true,
                EventLogCleanup::LEAD_EVENTS          => false,
                EventLogCleanup::EMAIL_STATS          => false,
                EventLogCleanup::EMAIL_STATS_TOKENS   => false,
                EventLogCleanup::PAGE_HITS            => true,
                EventLogCleanup::ANONYMOUS_CONTACTS   => false,
                EventLogCleanup::IP_ADDRESSES         => false,
            ])
            ->willReturn('done');

        $tester = new CommandTester(new EventLogCleanupCommand($cleanup));

        $this->assertSame(0, $tester->execute(['--days-old' => $daysOld, '--cmp-id' => null, '--page-hits' => true]));
    }

    /**
     * Returns an age of 0 days as the console gives it and as a caller in code gives it.
     *
     * @return \Generator<string, array{int|string}>
     */
    public static function zeroAgeProvider(): \Generator
    {
        yield 'zero as text' => ['0'];
        yield 'zero as a number' => [0];
    }

    /**
     * Runs and optimizes nothing and stops with exit code 1 when no cleanup option is given, with its own error when --optimize-tables is the only one.
     *
     * @dataProvider noCleanupProvider
     *
     * @param array<string, mixed> $options the options given
     * @param string               $display what the command prints
     *
     * @return void
     */
    #[DataProvider('noCleanupProvider')]
    public function testRejectsARunWithNoCleanupOption(array $options, string $display): void
    {
        $cleanup = $this->createMock(EventLogCleanup::class);
        $cleanup->expects($this->never())->method('deleteEventLogEntries');
        $cleanup->expects($this->never())->method('optimizeTables');

        $tester = new CommandTester(new EventLogCleanupCommand($cleanup));

        $this->assertSame(1, $tester->execute($options));
        $this->assertSame($display, trim($tester->getDisplay()));
    }

    /**
     * Returns options that name no cleanup, each with what the command prints for them.
     *
     * @return \Generator<string, array{array<string, mixed>, string}>
     */
    public static function noCleanupProvider(): \Generator
    {
        yield 'no option' => [[], self::NO_CLEANUP];
        yield 'only the age, the batch size and a dry run' => [['--days-old' => '30', '--batch-size' => '5', '--dry-run' => true], self::NO_CLEANUP];
        yield 'only the optimization' => [['--optimize-tables' => true], self::OPTIMIZE_ALONE];
        yield 'the optimization on a dry run' => [['--optimize-tables' => true, '--dry-run' => true], self::OPTIMIZE_ALONE];
    }

    /**
     * Reads the segment emails, sets the lead objects, the slice and the segment unlink, then deletes, then optimizes.
     *
     * @return void
     */
    public function testCallsTheCleanupInOrder(): void
    {
        $tester = new CommandTester(new EventLogCleanupCommand($this->recordingCleanup(['emails' => [9], 'segments' => []])));

        $this->assertSame(0, $tester->execute([
            '--exclude-segment-emails' => null,
            '--email-stats'            => true,
            '--lead-object'            => 'segment',
            '--ip-addresses'           => true,
            '--ip-slice'               => '2/3',
            '--batch-size'             => '5',
            '--unlink-segments'        => true,
            '--optimize-tables'        => true,
        ]));
        $this->assertSame(['findSegmentEmails', 'setLeadObjects 2/3', 'setIpSlice 2/3', 'setUnlinkSegments yes', 'deleteEventLogEntries', 'optimizeTables'], $this->calls);
    }

    /**
     * Prints the run's message, then optimizes the tables the run changed, but a dry run never optimizes.
     *
     * @return void
     */
    public function testOptimizesTheChangedTablesAfterAnyRunButADryRun(): void
    {
        $cleanup = $this->createMock(EventLogCleanup::class);
        $cleanup->method('deleteEventLogEntries')->willReturn('done');
        $cleanup->method('changedTables')->willReturn(['page_hits']);
        $cleanup->expects($this->once())
            ->method('optimizeTables')
            ->with(['page_hits'], $this->isInstanceOf(OutputInterface::class))
            ->willReturn('Optimized the table the run changed: page_hits.');

        $tester = new CommandTester(new EventLogCleanupCommand($cleanup));

        $this->assertSame(0, $tester->execute(['--page-hits' => true, '--optimize-tables' => true]));
        $this->assertSame("done\nOptimized the table the run changed: page_hits.", trim($tester->getDisplay()));
        $this->assertSame(0, $tester->execute(['--page-hits' => true, '--optimize-tables' => true, '--dry-run' => true]));
    }

    /**
     * Stops with the error and exit code 1 when the cleanup or the optimization fails.
     *
     * @return void
     */
    public function testReportsAFailedCleanupOrOptimization(): void
    {
        $failing = $this->createMock(EventLogCleanup::class);
        $failing->method('deleteEventLogEntries')->willThrowException(new \RuntimeException('Lost connection'));
        $failing->expects($this->never())->method('optimizeTables');

        $tester = new CommandTester(new EventLogCleanupCommand($failing));

        $this->assertSame(1, $tester->execute(['--page-hits' => true, '--optimize-tables' => true]));
        $this->assertSame('Deletion of Log Rows failed because of database error: Lost connection', trim($tester->getDisplay()));

        $optimizing = $this->createMock(EventLogCleanup::class);
        $optimizing->method('deleteEventLogEntries')->willReturn('done');
        $optimizing->method('optimizeTables')->willThrowException(new \RuntimeException('Lost connection'));

        $tester = new CommandTester(new EventLogCleanupCommand($optimizing));

        $this->assertSame(1, $tester->execute(['--page-hits' => true, '--optimize-tables' => true]));
        $this->assertSame("done\nTable optimization failed: Lost connection", trim($tester->getDisplay()));
    }

    /**
     * Excludes the given emails first and then the ones the segment filters name, each once, and reports both lines.
     *
     * @return void
     */
    public function testMergesTheSegmentEmailsAfterTheGivenOnes(): void
    {
        $cleanup = $this->createMock(EventLogCleanup::class);
        $cleanup->method('findSegmentEmails')->willReturn(['emails' => [3, 9], 'segments' => [4]]);
        $cleanup->expects($this->once())
            ->method('deleteEventLogEntries')
            ->with(365, null, false, $this->anything(), $this->isInstanceOf(OutputInterface::class), [5, 9, 3])
            ->willReturn('done');

        $tester = new CommandTester(new EventLogCleanupCommand($cleanup));

        $this->assertSame(0, $tester->execute(['--exclude-emails' => '5,9', '--exclude-segment-emails' => null, '--email-stats' => true]));
        $this->assertSame(
            "Segment filters name 2 emails, which the run excludes too: 3, 9.\nWarning: segments 4 filter on email activity without naming an email, such as a date or a count, so deleting old rows can still change who is in them.\n".self::EMAIL_STATS_WARNING."\ndone",
            trim($tester->getDisplay())
        );
    }

    /**
     * Excludes no email when neither the options nor the segment filters name one.
     *
     * @return void
     */
    public function testExcludesNoEmailWhenNoneIsNamed(): void
    {
        $cleanup = $this->createMock(EventLogCleanup::class);
        $cleanup->method('findSegmentEmails')->willReturn(['emails' => [], 'segments' => []]);
        $cleanup->expects($this->once())
            ->method('deleteEventLogEntries')
            ->with(365, null, false, $this->anything(), $this->isInstanceOf(OutputInterface::class), null)
            ->willReturn('done');

        $tester = new CommandTester(new EventLogCleanupCommand($cleanup));

        $this->assertSame(0, $tester->execute(['--exclude-segment-emails' => null, '--page-hits' => true]));
        $this->assertSame("Segment filters name 0 emails, which the run excludes too.\ndone", trim($tester->getDisplay()));
    }

    /**
     * Deletes nothing when the segment filters cannot be read.
     *
     * @return void
     */
    public function testDeletesNothingWhenTheSegmentFiltersCannotBeRead(): void
    {
        $cleanup = $this->createMock(EventLogCleanup::class);
        $cleanup->method('findSegmentEmails')->willThrowException(new \UnexpectedValueException('The filters of segment 4 cannot be read.'));
        $cleanup->expects($this->never())->method('deleteEventLogEntries');

        $tester = new CommandTester(new EventLogCleanupCommand($cleanup));

        $this->assertSame(1, $tester->execute(['--exclude-segment-emails' => null, '--email-stats' => true]));
        $this->assertSame('Nothing was deleted, because the segment filters could not be read: The filters of segment 4 cannot be read.', trim($tester->getDisplay()));
    }

    /**
     * Returns a cleanup that records every call the command makes on it, with the segment emails it finds.
     *
     * @param array{emails: list<int>, segments: list<int>} $segmentEmails what the segment filters name
     *
     * @return EventLogCleanup&MockObject the recording cleanup
     */
    private function recordingCleanup(array $segmentEmails): EventLogCleanup&MockObject
    {
        $cleanup = $this->createMock(EventLogCleanup::class);
        $cleanup->method('findSegmentEmails')->willReturnCallback(function () use ($segmentEmails): array {
            $this->calls[] = 'findSegmentEmails';

            return $segmentEmails;
        });
        $cleanup->method('setLeadObjects')->willReturnCallback(function (): void {
            $this->calls[] = 'setLeadObjects 2/3';
        });
        $cleanup->method('setIpSlice')->willReturnCallback(function (int $slice, int $slices): void {
            $this->calls[] = 'setIpSlice '.$slice.'/'.$slices;
        });
        $cleanup->method('setUnlinkSegments')->willReturnCallback(function (bool $unlink): void {
            $this->calls[] = 'setUnlinkSegments '.($unlink ? 'yes' : 'no');
        });
        $cleanup->method('deleteEventLogEntries')->willReturnCallback(function (): string {
            $this->calls[] = 'deleteEventLogEntries';

            return 'done';
        });
        $cleanup->method('optimizeTables')->willReturnCallback(function (): string {
            $this->calls[] = 'optimizeTables';

            return 'Optimized the table the run changed: email_stats.';
        });

        return $cleanup;
    }
}
