<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Command;

use MauticPlugin\HousekeepingBundle\Command\EventLogCleanupCommand;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class EventLogCleanupCommandSegmentFieldsTest extends TestCase
{
    private const EMAIL_STATS_WARNING = 'Warning: --email-stats deletes the send records of closed emails. Mautic sends a segment email to every contact in its segments who has no send record, so do not send such an email again. While this plugin is enabled, Mautic rejects publishing it again. A clone has no send records either, so it goes to everyone in its segments. Choose its segments before you publish it.';

    /**
     * Reads the segment emails of the core filter fields first and then of each field of --exclude-segment-emails, once each.
     *
     * @dataProvider fieldsProvider
     *
     * @param string|null  $rawValue the value of --exclude-segment-emails
     * @param list<string> $fields   the filter fields the cleanup reads
     *
     * @return void
     */
    #[DataProvider('fieldsProvider')]
    public function testReadsTheCoreFieldsAndThenEachGivenFieldOnce(?string $rawValue, array $fields): void
    {
        $cleanup = $this->createMock(EventLogCleanup::class);
        $cleanup->expects($this->once())
            ->method('findSegmentEmails')
            ->with($this->identicalTo($fields))
            ->willReturn(['emails' => [], 'segments' => []]);
        $cleanup->expects($this->once())
            ->method('deleteEventLogEntries')
            ->willReturn('done');

        $tester = new CommandTester(new EventLogCleanupCommand($cleanup));

        $this->assertSame(0, $tester->execute(['--exclude-segment-emails' => $rawValue, '--email-stats' => true]));
        $this->assertSame("Segment filters name 0 emails, which the run excludes too.\n".self::EMAIL_STATS_WARNING."\ndone", trim($tester->getDisplay()));
    }

    /**
     * Returns values of --exclude-segment-emails, each with the filter fields the cleanup reads.
     *
     * @return \Generator<string, array{string|null, list<string>}>
     */
    public static function fieldsProvider(): \Generator
    {
        yield 'no value' => [null, ['lead_email_received', 'lead_email_sent']];
        yield 'only spaces' => ['  ', ['lead_email_received', 'lead_email_sent']];
        yield 'spaces around the names' => [' plugin_clicked , plugin_opened', ['lead_email_received', 'lead_email_sent', 'plugin_clicked', 'plugin_opened']];
        yield 'a core field between given names' => ['plugin_clicked,lead_email_sent,plugin_opened', ['lead_email_received', 'lead_email_sent', 'plugin_clicked', 'plugin_opened']];
        yield 'a repeated name' => ['plugin_clicked,plugin_clicked,plugin_opened', ['lead_email_received', 'lead_email_sent', 'plugin_clicked', 'plugin_opened']];
    }
}
