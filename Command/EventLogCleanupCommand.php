<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Command;

use MauticPlugin\HousekeepingBundle\DTO\CleanupOptions;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'mautic:housekeeping',
    description: 'Deletes old rows from Mautic\'s largest tables, so the database stays small.',
)]
class EventLogCleanupCommand extends Command
{
    private const DEFAULT_DAYS = 365;

    private const NO_CLEANUP_ERROR = 'Name at least one cleanup: --campaign-lead, --cmp-id, --lead, --lead-object, --email-stats, --email-stats-tokens, --page-hits, --anonymous-contacts or --ip-addresses.';

    private const OPTIMIZE_ALONE_ERROR = '--optimize-tables needs a cleanup option, because it optimizes only the tables that the cleanup changes.';

    private const DATABASE_ERROR = '<error>Deletion of Log Rows failed because of database error: %s</error>';

    private const EMAIL_STATS_WARNING = 'Warning: --email-stats deletes the send records of closed emails. Mautic sends a segment email to every contact in its segments who has no send record, so do not send such an email again. While this plugin is enabled, Mautic rejects publishing it again. A clone has no send records either, so it goes to everyone in its segments. Choose its segments before you publish it.';

    /**
     * Sets up the command on the cleanup it runs.
     *
     * @param EventLogCleanup $eventLogCleanup the cleanup
     */
    public function __construct(private readonly EventLogCleanup $eventLogCleanup)
    {
        parent::__construct();
    }

    /**
     * Declares the command's options and help.
     *
     * @return void
     */
    protected function configure(): void
    {
        $this
            ->setDefinition(
                [
                    new InputOption(
                        'days-old',
                        'd',
                        InputOption::VALUE_OPTIONAL,
                        'Purge records older than this number of days. Defaults to 365.',
                        self::DEFAULT_DAYS
                    ),
                    new InputOption('dry-run', 'r', InputOption::VALUE_NONE, 'Do a dry run without actually deleting anything.'),
                    new InputOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Process this many rows at a time, each batch committed on its own, instead of one large transaction. Off by default. Has no effect on a dry run.'),
                    new InputOption('max-rows', null, InputOption::VALUE_REQUIRED, 'Stop the run once it has deleted or changed this many rows in all. Needs --batch-size. Rows removed through a foreign key cascade are not counted, and neither are the segment links that --unlink-segments removes. Off by default. Has no effect on a dry run.'),
                    new InputOption('archive', null, InputOption::VALUE_NONE, 'Copy every row the run deletes or changes, and the rows a foreign key cascade removes with them, to a '.EventLogCleanup::ARCHIVE_PREFIX.'<table> table in the same transaction, so they can be put back. Needs --batch-size. The archive tables are kept until you drop them. Has no effect on a dry run.'),
                    new InputOption('campaign-lead', 'c', InputOption::VALUE_NONE, 'Purge only Campaign Lead Event Log Records'),
                    new InputOption('lead', 'l', InputOption::VALUE_NONE, 'Purge only Lead Event Log Records'),
                    new InputOption('lead-object', null, InputOption::VALUE_REQUIRED, 'Comma-separated list of lead_event_log objects to purge (e.g., segment,import). All other objects are kept. Implies --lead.'),
                    new InputOption('page-hits', 'p', InputOption::VALUE_NONE, 'Purge only Hit (page_hit) Records'),
                    new InputOption('email-stats', 'm', InputOption::VALUE_NONE, 'Purge only Email Stats Records where the referenced email entry is currently not published and purge Email Stats Devices. Important: Do not send such an email again, because the contacts would get it again. While this plugin is enabled, Mautic rejects publishing it again. Add --unlink-segments to remove its segments too.'),
                    new InputOption('email-stats-tokens', 't', InputOption::VALUE_NONE, 'Set only tokens fields in Email Stats Records to NULL. Important: This option can not be combined with any "-c", "-l" or "-m" flag in one command.'),
                    new InputOption('cmp-id', 'i', InputOption::VALUE_OPTIONAL, 'Delete only campaign_lead_eventLog for a specific CampaignID. Implies --campaign-lead.', 'none'),
                    new InputOption('exclude-emails', null, InputOption::VALUE_REQUIRED, 'Comma-separated list of email IDs to exclude from deletion (e.g., 1,44,61). Works with --email-stats, --email-stats-tokens and --page-hits.'),
                    new InputOption('exclude-segment-emails', null, InputOption::VALUE_OPTIONAL, 'Also exclude every email that a segment filter names, so deleting its rows cannot change who is in the segment. The filters of every segment, published or not, are read once when the run starts. Reads the '.implode(' and ', EventLogCleanup::SEGMENT_EMAIL_FIELDS).' filters, and also the filter fields you list, comma-separated, whose values are email IDs, such as one a plugin adds. If a filter cannot be read, the run stops before it deletes anything. Works with --email-stats, --email-stats-tokens and --page-hits.', false),
                    new InputOption('unlink-segments', null, InputOption::VALUE_NONE, 'With --email-stats, remove the segments of each email whose email_stats rows are deleted, and of its variants and translations, in the same transaction, so publishing it again cannot send it a second time to the same contacts. The removed links are kept in a '.EventLogCleanup::ARCHIVE_PREFIX.EventLogCleanup::EMAIL_LIST_XREF.' table. The email_stats of a closed email are kept while one of its variants or translations is still open or in --exclude-emails. Needs --batch-size.'),
                    new InputOption('ip-addresses', null, InputOption::VALUE_NONE, 'Delete the ip_addresses rows that no table uses. A row counts as used when a table with a foreign key to ip_addresses or a '.EventLogCleanup::ARCHIVE_PREFIX.'<table> table points at it. Any other table with the same column stops the run. The newest '.EventLogCleanup::IP_KEEP_NEWEST.' IDs are never touched. Needs --batch-size. --days-old has no effect on it.'),
                    new InputOption('anonymous-contacts', null, InputOption::VALUE_NONE, 'Delete the contacts that were never identified and never active, added more than --days-old days ago, with every unique identifier field empty, email included, and no row in a table whose foreign key to leads does not cascade, such as a page hit, a send or a form submission. The rows that a cascade removes with them go too, and --archive keeps a copy of those and of the contacts. Each batch runs at READ COMMITTED. Needs --batch-size.'),
                    new InputOption('ip-slice', null, InputOption::VALUE_REQUIRED, 'With --ip-addresses, check only slice N of M, for example 5/31. The IDs are cut into blocks of '.EventLogCleanup::IP_SLICE_BLOCK.', and slice N takes block N and every Mth block after it. Off by default, so every ID is checked.'),
                    new InputOption('optimize-tables', 'o', InputOption::VALUE_NONE, 'After the cleanup, optimize the tables it changed, those its foreign key cascades changed included, so their free space goes back to the disk. A table without the Mautic table prefix is left out. Needs a cleanup option. Has no effect on a dry run.'),
                ]
            )
            ->setHelp(
                <<<'EOT'
                The <info>%command.name%</info> command deletes old rows from the tables its options name: campaign_lead_event_log, lead_event_log, page_hits, email_stats (only the rows of emails that are not published) with email_stats_devices, the contacts that were never active, and the unused ip_addresses. It can also only empty the tokens field of email_stats. Name at least one cleanup option. A run with none stops with an error.

                Delete the page_hits rows older than 365 days:
                <info>php %command.full_name% --page-hits --days-old=365</info>

                Count them without deleting anything:
                <info>php %command.full_name% --page-hits --days-old=365 --dry-run</info>

                Process large tables in batches, each committed on its own:
                <info>php %command.full_name% --page-hits --batch-size=5000</info>

                Stop the run once it has deleted 100000 rows, a little above what the dry run counted:
                <info>php %command.full_name% --page-hits --batch-size=5000 --max-rows=100000</info>

                Keep a copy of every row the run removes, in housekeeping_archive_ tables, so it can be put back:
                <info>php %command.full_name% --page-hits --batch-size=5000 --archive</info>

                Delete the ip_addresses rows that no table uses, in batches, with a copy of each:
                <info>php %command.full_name% --ip-addresses --batch-size=1000 --archive</info>

                Check only slice 5 of 31 of the ip_addresses IDs, so a nightly run stays short:
                <info>php %command.full_name% --ip-addresses --ip-slice=5/31 --batch-size=1000</info>

                Delete the anonymous contacts that were never active and were added more than 180 days ago, with a copy of each and of the rows that go with them:
                <info>php %command.full_name% --anonymous-contacts --days-old=180 --batch-size=500 --archive</info>

                After the cleanup, optimize the tables it changed, so their free space goes back to the disk:
                <info>php %command.full_name% --page-hits --batch-size=5000 --optimize-tables</info>

                You can also optionally specify for which campaign the entries should be purged from campaign_lead_event_log:
                <info>php %command.full_name% --cmp-id=123</info>

                Purge only campaign_lead_event_log records:
                <info>php %command.full_name% --campaign-lead </info>

                Purge only lead_event_log records
                <info>php %command.full_name% --lead</info>

                Purge only specific objects from lead_event_log and keep the rest:
                <info>php %command.full_name% --lead-object=segment</info>

                Purge only email_stats where the referenced email entry is currently not published and email_stats_devices records [Important: Do not send such an email again, because the contacts would get it again. While this plugin is enabled, Mautic rejects publishing it again]:
                <info>php %command.full_name% --email-stats</info>

                Purge email_stats and remove the segments of the emails that lose them, so they cannot be sent again to the same contacts:
                <info>php %command.full_name% --email-stats --unlink-segments --batch-size=5000</info>

                Set tokens field in email_stats to NULL:
                <info>php %command.full_name% --email-stats-tokens</info>

                Purge only page_hits records
                <info>php %command.full_name% --page-hits</info>

                Exclude specific emails from cleanup:
                <info>php %command.full_name% --email-stats --exclude-emails=1,44,61</info>

                Keep the page_hits records of specific emails, such as clicks that a segment still reads:
                <info>php %command.full_name% --page-hits --exclude-emails=1,44,61</info>

                Keep the records of every email that a segment filter names, including the filter field a plugin adds:
                <info>php %command.full_name% --email-stats --page-hits --exclude-segment-emails=plugin_email_clicked</info>
                EOT
            );
    }

    /**
     * Reads the options, then runs the cleanup and the optimization they ask for. While the plugin is disabled, only the options are read.
     *
     * @param InputInterface  $input  the command input
     * @param OutputInterface $output prints the errors, the warnings and the results
     *
     * @return int Command::SUCCESS, also while the plugin is disabled, or Command::FAILURE when an option is wrong or a step fails
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $options = $this->readOptions($input, $output);

        if (null === $options) {
            return Command::FAILURE;
        }

        $disabledExitCode = $this->exitCodeWhenDisabled($output);

        if (null !== $disabledExitCode) {
            return $disabledExitCode;
        }

        $excludeEmails = $this->addSegmentEmails($options, $output);

        if (false === $excludeEmails) {
            return Command::FAILURE;
        }

        $this->configureCleanup($options);
        $this->warnAboutEmailStats($options, $output);

        if (!$this->runCleanup($options, $excludeEmails, $output)) {
            return Command::FAILURE;
        }

        return $this->runOptimize($options, $output) ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Returns the exit code that ends the run before its first step while the plugin is disabled, and prints that it is not enabled.
     * Prints the error instead when the plugin's state cannot be read.
     *
     * @param OutputInterface $output prints the message or the error
     *
     * @return int|null Command::SUCCESS while the plugin is disabled, Command::FAILURE when its state cannot be read, or null when the run can go on
     */
    private function exitCodeWhenDisabled(OutputInterface $output): ?int
    {
        try {
            if (!$this->eventLogCleanup->isDisabled()) {
                return null;
            }
        } catch (\Throwable $e) {
            $output->writeln(sprintf(self::DATABASE_ERROR, $e->getMessage()));

            return Command::FAILURE;
        }

        $output->writeln('<info>'.EventLogCleanup::DISABLED_MESSAGE.'</info>');

        return Command::SUCCESS;
    }

    /**
     * Reads and checks every option, in the order their errors are reported, and prints the first error.
     *
     * @param InputInterface  $input  the command input
     * @param OutputInterface $output prints the error, and the warning of --exclude-emails
     *
     * @return CleanupOptions|null the options, or null when one of them is wrong
     */
    private function readOptions(InputInterface $input, OutputInterface $output): ?CleanupOptions
    {
        $limits = $this->readRowLimits($input, $output);

        if (null === $limits) {
            return null;
        }

        [$batchSize, $maxRows] = $limits;
        $archive               = (bool) $input->getOption('archive');
        $ipAddresses           = (bool) $input->getOption('ip-addresses');
        $unlinkSegments        = (bool) $input->getOption('unlink-segments');
        $anonymousContacts     = (bool) $input->getOption('anonymous-contacts');

        if (!$this->checkBatchSize(['max-rows' => null !== $maxRows, 'archive' => $archive, 'ip-addresses' => $ipAddresses, 'unlink-segments' => $unlinkSegments, 'anonymous-contacts' => $anonymousContacts], $batchSize, $unlinkSegments, $input, $output)) {
            return null;
        }

        $ipSlice = $this->readIpSlice($input, $output, $ipAddresses);

        if (false === $ipSlice) {
            return null;
        }

        $segmentEmailFields = $this->readSegmentEmailFields($input, $output);

        if (false === $segmentEmailFields) {
            return null;
        }

        $daysOld = $this->readDaysOld($input, $output);

        if (null === $daysOld) {
            return null;
        }

        $dryRun         = $input->getOption('dry-run');
        $campaignId     = $this->readCampaignId($input);
        $excludeEmails  = $this->parseExcludeEmailIds($input, $output);
        $optimizeTables = $input->getOption('optimize-tables');
        $leadObjects    = $this->readLeadObjects($input, $output);

        if (false === $leadObjects) {
            return null;
        }

        $operations = $this->operationsOf($input, $campaignId, $leadObjects, $anonymousContacts, $ipAddresses);

        if (!$this->checkCleanupChosen($operations, $optimizeTables, $output) || !$this->checkTokensCombination($operations, $output) || !$this->checkSegmentEmailsCleanup($segmentEmailFields, $operations, $output)) {
            return null;
        }

        return new CleanupOptions($batchSize, $maxRows, $archive, $ipAddresses, $unlinkSegments, $ipSlice, $segmentEmailFields, $daysOld, $dryRun, $campaignId, $excludeEmails, $optimizeTables, $leadObjects, $operations);
    }

    /**
     * Reads the batch size and the row limit, and prints the error for the first one that is wrong.
     *
     * @param InputInterface  $input  the command input
     * @param OutputInterface $output prints the error
     *
     * @return array{0: int|null, 1: int|null}|null the batch size and the row limit, or null when one is wrong
     */
    private function readRowLimits(InputInterface $input, OutputInterface $output): ?array
    {
        $batchSize = $this->parsePositiveInteger($input, 'batch-size');
        $maxRows   = $this->parsePositiveInteger($input, 'max-rows');

        if (false === $batchSize || false === $maxRows) {
            $output->writeln('<error>--'.(false === $batchSize ? 'batch-size' : 'max-rows').' must be a whole number greater than 0.</error>');

            return null;
        }

        return [$batchSize, $maxRows];
    }

    /**
     * Checks that the options which need a batch size have one, and that the segment unlink comes with the email_stats cleanup.
     *
     * @param array<string, bool> $given          each option that needs a batch size, with true when it is given
     * @param int|null            $batchSize      the batch size, or null when it is not given
     * @param bool                $unlinkSegments true when --unlink-segments is given
     * @param InputInterface      $input          the command input
     * @param OutputInterface     $output         prints the error
     *
     * @return bool true when the options fit together
     */
    private function checkBatchSize(array $given, ?int $batchSize, bool $unlinkSegments, InputInterface $input, OutputInterface $output): bool
    {
        foreach ($given as $option => $isGiven) {
            if ($isGiven && null === $batchSize) {
                $output->writeln('<error>--'.$option.' needs --batch-size.</error>');

                return false;
            }
        }

        if ($unlinkSegments && !$input->getOption('email-stats')) {
            $output->writeln('<error>--unlink-segments needs --email-stats.</error>');

            return false;
        }

        return true;
    }

    /**
     * Reads --ip-slice, and prints the error when it is not N/M or comes without --ip-addresses.
     *
     * @param InputInterface  $input       the command input
     * @param OutputInterface $output      prints the error
     * @param bool            $ipAddresses true when --ip-addresses is given
     *
     * @return array{0: int, 1: int}|false|null the values of N and M, null when the option is not given, false when it is wrong
     */
    private function readIpSlice(InputInterface $input, OutputInterface $output, bool $ipAddresses): array|false|null
    {
        $ipSlice = $this->parseIpSlice($input);

        if (false === $ipSlice) {
            $output->writeln('<error>--ip-slice must be N/M, two whole numbers with N from 1 to M and M from 1 to 1000, for example 5/31.</error>');

            return false;
        }

        if (null !== $ipSlice && !$ipAddresses) {
            $output->writeln('<error>--ip-slice needs --ip-addresses.</error>');

            return false;
        }

        return $ipSlice;
    }

    /**
     * Reads the filter fields of --exclude-segment-emails, and prints the error when a name is wrong.
     *
     * @param InputInterface  $input  the command input
     * @param OutputInterface $output prints the error
     *
     * @return list<string>|false|null the fields to read, null when the option is not given, false when a name is wrong
     */
    private function readSegmentEmailFields(InputInterface $input, OutputInterface $output): array|false|null
    {
        $fields = $this->parseSegmentEmailFields($input);

        if (false === $fields) {
            $output->writeln('<error>--exclude-segment-emails takes filter field names made of letters, digits and underscores, separated by commas.</error>');
        }

        return $fields;
    }

    /**
     * Reads --days-old, and prints the error when it is not a whole number of days.
     *
     * @param InputInterface  $input  the command input
     * @param OutputInterface $output prints the error
     *
     * @return int|null the age in days, or null when it is wrong
     */
    private function readDaysOld(InputInterface $input, OutputInterface $output): ?int
    {
        $rawValue = $input->getOption('days-old');
        $daysText = \is_int($rawValue) ? (string) $rawValue : $rawValue;

        if (!\is_string($daysText) || !ctype_digit($daysText)) {
            $output->writeln('<error>--days-old must be a whole number of days.</error>');

            return null;
        }

        return (int) $daysText;
    }

    /**
     * Reads --cmp-id.
     *
     * @param InputInterface $input the command input
     *
     * @return int|null the campaign, or null when the option is not given
     */
    private function readCampaignId(InputInterface $input): ?int
    {
        return 'none' === $input->getOption('cmp-id') ? null : (int) $input->getOption('cmp-id');
    }

    /**
     * Reads --lead-object, and prints the error when it holds no names.
     *
     * @param InputInterface  $input  the command input
     * @param OutputInterface $output prints the error
     *
     * @return list<string>|false|null the objects, null when the option is not given, false when it holds no names
     */
    private function readLeadObjects(InputInterface $input, OutputInterface $output): array|false|null
    {
        $leadObjects = $this->parseLeadObjects($input);

        if ([] === $leadObjects) {
            $output->writeln('<error>--lead-object needs at least one object name.</error>');

            return false;
        }

        return $leadObjects;
    }

    /**
     * Decides which operations run, from the cleanup options given.
     *
     * @param InputInterface    $input             the command input
     * @param int|null          $campaignId        the campaign of --cmp-id, or null
     * @param list<string>|null $leadObjects       the objects of --lead-object, or null
     * @param bool              $anonymousContacts true when --anonymous-contacts is given
     * @param bool              $ipAddresses       true when --ip-addresses is given
     *
     * @return non-empty-array<string, bool> each operation, with true when it runs
     */
    private function operationsOf(InputInterface $input, ?int $campaignId, ?array $leadObjects, bool $anonymousContacts, bool $ipAddresses): array
    {
        return [
            EventLogCleanup::CAMPAIGN_LEAD_EVENTS => $input->getOption('campaign-lead') || null !== $campaignId,
            EventLogCleanup::LEAD_EVENTS          => $input->getOption('lead') || null !== $leadObjects,
            EventLogCleanup::EMAIL_STATS          => $input->getOption('email-stats'),
            EventLogCleanup::EMAIL_STATS_TOKENS   => $input->getOption('email-stats-tokens'),
            EventLogCleanup::PAGE_HITS            => $input->getOption('page-hits'),
            EventLogCleanup::ANONYMOUS_CONTACTS   => $anonymousContacts,
            EventLogCleanup::IP_ADDRESSES         => $ipAddresses,
        ];
    }

    /**
     * Checks that the run names at least one cleanup, and prints the error when it names none, with its own wording when --optimize-tables is the only option.
     *
     * @param non-empty-array<string, bool> $operations     each operation, with true when it runs
     * @param bool                          $optimizeTables true when --optimize-tables is given
     * @param OutputInterface               $output         prints the error
     *
     * @return bool true when at least one cleanup runs
     */
    private function checkCleanupChosen(array $operations, bool $optimizeTables, OutputInterface $output): bool
    {
        if (in_array(true, $operations, true)) {
            return true;
        }

        $output->writeln('<error>'.($optimizeTables ? self::OPTIMIZE_ALONE_ERROR : self::NO_CLEANUP_ERROR).'</error>');

        return false;
    }

    /**
     * Checks that the tokens cleanup does not come with the email_stats or an event log cleanup, and prints the error when it does.
     *
     * @param non-empty-array<string, bool> $operations each operation, with true when it runs
     * @param OutputInterface               $output     prints the error
     *
     * @return bool true when the operations fit together
     */
    private function checkTokensCombination(array $operations, OutputInterface $output): bool
    {
        if ((true === $operations[EventLogCleanup::EMAIL_STATS_TOKENS]) && in_array(true, [$operations[EventLogCleanup::EMAIL_STATS], $operations[EventLogCleanup::CAMPAIGN_LEAD_EVENTS], $operations[EventLogCleanup::LEAD_EVENTS]], true)) {
            $output->writeln('<error>The combination of "-t" flag with either "-m" flag or "-c" flag or "-l" flag is not supported/possible. You can only combine the "-t" flag with "-d" flag and/or "-r" flag.</error>');

            return false;
        }

        return true;
    }

    /**
     * Checks that --exclude-segment-emails comes with a cleanup that can keep the rows of an email, and prints the error when it does not.
     *
     * @param list<string>|null             $segmentEmailFields the filter fields of --exclude-segment-emails, or null when it is not given
     * @param non-empty-array<string, bool> $operations         each operation, with true when it runs
     * @param OutputInterface               $output             prints the error
     *
     * @return bool true when the option is not given or fits the operations
     */
    private function checkSegmentEmailsCleanup(?array $segmentEmailFields, array $operations, OutputInterface $output): bool
    {
        if (null === $segmentEmailFields || $operations[EventLogCleanup::EMAIL_STATS] || $operations[EventLogCleanup::EMAIL_STATS_TOKENS] || $operations[EventLogCleanup::PAGE_HITS]) {
            return true;
        }

        $output->writeln('<error>--exclude-segment-emails needs --email-stats, --email-stats-tokens or --page-hits.</error>');

        return false;
    }

    /**
     * Adds the emails the segment filters name to the excluded emails, after the given ones and each once, and reports them.
     *
     * @param CleanupOptions  $options the options of the run
     * @param OutputInterface $output  prints the error, or the emails found and the segments no email can keep
     *
     * @return list<int>|false|null the excluded emails, null for none, false when the segment filters cannot be read
     */
    private function addSegmentEmails(CleanupOptions $options, OutputInterface $output): array|false|null
    {
        if (null === $options->segmentEmailFields) {
            return $options->excludeEmails;
        }

        try {
            $segmentEmails = $this->eventLogCleanup->findSegmentEmails($options->segmentEmailFields);
        } catch (\Throwable $e) {
            $output->writeln(sprintf('<error>Nothing was deleted, because the segment filters could not be read: %s</error>', $e->getMessage()));

            return false;
        }

        $excludeEmails = array_values(array_unique([...($options->excludeEmails ?? []), ...$segmentEmails['emails']]));

        $this->reportSegmentEmails($segmentEmails, $output);

        return [] === $excludeEmails ? null : $excludeEmails;
    }

    /**
     * Reports the emails the segment filters name, and warns about the segments that no email can keep.
     *
     * @param array{emails: list<int>, segments: list<int>} $segmentEmails the emails, and the segments no email ID can keep
     * @param OutputInterface                               $output        prints the report
     *
     * @return void
     */
    private function reportSegmentEmails(array $segmentEmails, OutputInterface $output): void
    {
        $output->writeln('<info>Segment filters name '.count($segmentEmails['emails']).' emails, which the run excludes too'.([] === $segmentEmails['emails'] ? '' : ': '.implode(', ', $segmentEmails['emails'])).'.</info>');

        if ([] !== $segmentEmails['segments']) {
            $output->writeln('<comment>Warning: segments '.implode(', ', $segmentEmails['segments']).' filter on email activity without naming an email, such as a date or a count, so deleting old rows can still change who is in them.</comment>');
        }
    }

    /**
     * Passes the lead objects, the ip_addresses slice, the segment unlink and, for a run that optimizes, the cascade counting on to the cleanup.
     *
     * @param CleanupOptions $options the options of the run
     *
     * @return void
     */
    private function configureCleanup(CleanupOptions $options): void
    {
        if (null !== $options->leadObjects) {
            $this->eventLogCleanup->setLeadObjects($options->leadObjects);
        }

        if ($options->ipAddresses) {
            [$slice, $slices] = $options->ipSlice ?? [1, 1];
            $this->eventLogCleanup->setIpSlice($slice, $slices);
        }

        $this->eventLogCleanup->setUnlinkSegments($options->unlinkSegments);
        $this->eventLogCleanup->setCascadeCounting($options->optimizeTables && !$options->dryRun);
    }

    /**
     * Warns, when the run selects --email-stats, that an email whose send records the run deletes must not be sent again.
     *
     * @param CleanupOptions  $options the options of the run
     * @param OutputInterface $output  prints the warning
     *
     * @return void
     */
    private function warnAboutEmailStats(CleanupOptions $options, OutputInterface $output): void
    {
        if ($options->operations[EventLogCleanup::EMAIL_STATS]) {
            $output->writeln('<comment>'.self::EMAIL_STATS_WARNING.'</comment>');
        }
    }

    /**
     * Runs the cleanup and prints its message or its error.
     *
     * @param CleanupOptions  $options       the options of the run
     * @param list<int>|null  $excludeEmails the emails whose rows the run keeps, or null for none
     * @param OutputInterface $output        prints the message or the error
     *
     * @return bool false when the cleanup failed
     */
    private function runCleanup(CleanupOptions $options, ?array $excludeEmails, OutputInterface $output): bool
    {
        try {
            $message = $this->eventLogCleanup->deleteEventLogEntries(
                $options->daysOld,
                $options->campaignId,
                $options->dryRun,
                $options->operations,
                $output,
                $excludeEmails,
                $options->batchSize,
                $options->maxRows,
                $options->archive
            );
        } catch (\Throwable $e) {
            $output->writeln(sprintf(self::DATABASE_ERROR, $e->getMessage()));

            return false;
        }

        $output->writeln('<info>'.$message.'</info>');

        return true;
    }

    /**
     * Optimizes the tables the cleanup changed when asked, except on a dry run, and prints its message or its error.
     *
     * @param CleanupOptions  $options the options of the run
     * @param OutputInterface $output  prints the message or the error
     *
     * @return bool false when the optimization failed
     */
    private function runOptimize(CleanupOptions $options, OutputInterface $output): bool
    {
        if ($options->optimizeTables && !$options->dryRun) {
            try {
                $message = $this->eventLogCleanup->optimizeTables($this->eventLogCleanup->changedTables(), $output);
                $output->writeln('<info>'.$message.'</info>');
            } catch (\Throwable $e) {
                $output->writeln(sprintf('<error>Table optimization failed: %s</error>', $e->getMessage()));

                return false;
            }
        }

        return true;
    }

    /**
     * Reads the email IDs of --exclude-emails, and warns when none of them is valid.
     *
     * @param InputInterface  $input  the command input
     * @param OutputInterface $output prints the warning
     *
     * @return list<int>|null the IDs, each once, or null when there is none
     */
    private function parseExcludeEmailIds(InputInterface $input, OutputInterface $output): ?array
    {
        $rawValue = $input->getOption('exclude-emails');

        if (null === $rawValue || '' === $rawValue) {
            return null;
        }

        $ids = [];

        foreach (explode(',', $rawValue) as $part) {
            $part = trim($part);

            if (!ctype_digit($part)) {
                continue;
            }

            $id = (int) $part;

            if ($id > 0) {
                $ids[$id] = $id;
            }
        }

        if ([] === $ids) {
            $output->writeln('<comment>Warning: --exclude-emails contained no valid IDs and will be ignored.</comment>');

            return null;
        }

        return array_values($ids);
    }

    /**
     * Reads the filter fields of --exclude-segment-emails, the core fields first.
     *
     * @param InputInterface $input the command input
     *
     * @return list<string>|false|null the fields to read, null when the option is not given, false when a name is not made of letters, digits and underscores
     */
    private function parseSegmentEmailFields(InputInterface $input): array|false|null
    {
        $rawValue = $input->getOption('exclude-segment-emails');

        if (false === $rawValue) {
            return null;
        }

        $fields = EventLogCleanup::SEGMENT_EMAIL_FIELDS;

        if (is_string($rawValue) && '' !== trim($rawValue)) {
            foreach (explode(',', $rawValue) as $field) {
                $field = trim($field);

                if (1 !== preg_match('/\A[A-Za-z0-9_]+\z/', $field)) {
                    return false;
                }

                $fields[] = $field;
            }
        }

        return array_values(array_unique($fields));
    }

    /**
     * Reads an option that holds a whole number greater than 0.
     * Returns null when the option is not given, and false when it is not a whole number greater than 0.
     *
     * @param InputInterface $input  the command input
     * @param string         $option the option's name
     *
     * @return int|false|null the number, null when the option is not given, false when it is not a whole number greater than 0
     */
    private function parsePositiveInteger(InputInterface $input, string $option): int|false|null
    {
        $rawValue = $input->getOption($option);

        if (null === $rawValue) {
            return null;
        }

        if (!is_scalar($rawValue) || !ctype_digit((string) $rawValue) || 0 === (int) $rawValue) {
            return false;
        }

        return (int) $rawValue;
    }

    /**
     * Reads the object names of --lead-object.
     * Returns null when the option is not given, and an empty list when it holds no names.
     *
     * @param InputInterface $input the command input
     *
     * @return list<string>|null the names, each once
     */
    private function parseLeadObjects(InputInterface $input): ?array
    {
        $rawValue = $input->getOption('lead-object');

        if (null === $rawValue) {
            return null;
        }

        $objects = array_filter(array_map(trim(...), explode(',', (string) $rawValue)), static fn (string $object): bool => '' !== $object);

        return array_values(array_unique($objects));
    }

    /**
     * Reads --ip-slice as slice N of M.
     *
     * @param InputInterface $input the command input
     *
     * @return array{0: int, 1: int}|false|null the values of N and M, null when the option is not given, false when it is not N/M with N from 1 to M and M from 1 to 1000
     */
    private function parseIpSlice(InputInterface $input): array|false|null
    {
        $rawValue = $input->getOption('ip-slice');

        if (null === $rawValue) {
            return null;
        }

        if (1 !== preg_match('/\A(\d{1,4})\/(\d{1,4})\z/', (string) $rawValue, $matches)) {
            return false;
        }

        $slice  = (int) $matches[1];
        $slices = (int) $matches[2];

        if ($slice < 1 || $slice > $slices || $slices > 1000) {
            return false;
        }

        return [$slice, $slices];
    }
}
