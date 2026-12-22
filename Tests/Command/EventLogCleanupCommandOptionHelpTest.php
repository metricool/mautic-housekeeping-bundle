<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Command;

use MauticPlugin\HousekeepingBundle\Command\EventLogCleanupCommand;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupCommandOptionHelpTest extends TestCase
{
    /**
     * Describes each option whose help names an archive table, the segment filter fields or an ID limit with the real name or number.
     *
     * @dataProvider descriptionProvider
     *
     * @param string $option      the option's name
     * @param string $description the help the option shows
     *
     * @return void
     */
    #[DataProvider('descriptionProvider')]
    public function testDescribesTheOptionWithItsRealNamesAndLimits(string $option, string $description): void
    {
        $command = new EventLogCleanupCommand($this->createStub(EventLogCleanup::class));

        $this->assertSame($description, $command->getDefinition()->getOption($option)->getDescription());
    }

    /**
     * Returns the options whose help names an archive table, the segment filter fields or an ID limit, each with that help.
     *
     * @return \Generator<string, array{string, string}>
     */
    public static function descriptionProvider(): \Generator
    {
        yield '--archive' => [
            'archive',
            'Copy every row the run deletes or changes, and the rows a foreign key cascade removes with them, to a housekeeping_archive_<table> table in the same transaction, so they can be put back. Needs --batch-size. The archive tables are kept until you drop them. Has no effect on a dry run.',
        ];
        yield '--exclude-segment-emails' => [
            'exclude-segment-emails',
            'Also exclude every email that a segment filter names, so deleting its rows cannot change who is in the segment. The filters of every segment, published or not, are read once when the run starts. Reads the lead_email_received and lead_email_sent filters, and also the filter fields you list, comma-separated, whose values are email IDs, such as one a plugin adds. If a filter cannot be read, the run stops before it deletes anything. Works with --email-stats, --email-stats-tokens and --page-hits.',
        ];
        yield '--unlink-segments' => [
            'unlink-segments',
            'With --email-stats, remove the segments of each email whose email_stats rows are deleted, and of its variants and translations, in the same transaction, so publishing it again cannot send it a second time to the same contacts. The removed links are kept in a housekeeping_archive_email_list_xref table. The email_stats of a closed email are kept while one of its variants or translations is still open or in --exclude-emails. Needs --batch-size.',
        ];
        yield '--ip-addresses' => [
            'ip-addresses',
            'Delete the ip_addresses rows that no table uses. A row counts as used when a table with a foreign key to ip_addresses or a housekeeping_archive_<table> table points at it. Any other table with the same column stops the run. The newest 1000000 IDs are never touched. Needs --batch-size. --days-old has no effect on it.',
        ];
        yield '--optimize-tables' => [
            'optimize-tables',
            'After the cleanup, optimize the tables it changed, those its foreign key cascades changed included, so their free space goes back to the disk. A table without the Mautic table prefix is left out. Needs a cleanup option. Has no effect on a dry run.',
        ];
        yield '--ip-slice' => [
            'ip-slice',
            'With --ip-addresses, check only slice N of M, for example 5/31. The IDs are cut into blocks of 100000, and slice N takes block N and every Mth block after it. Off by default, so every ID is checked.',
        ];
    }
}
