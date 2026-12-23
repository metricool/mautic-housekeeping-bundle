<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\RetryableException;
use MauticPlugin\HousekeepingBundle\Entity\CleanedEmail;
use MauticPlugin\HousekeepingBundle\Integration\Config;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Deletes old rows from Mautic's largest tables, in batches when asked, and keeps a copy of them on request.
 *
 * @phpstan-type ArchiveChild array{table: string, source: string, column: string, below: list<array{table: string, column: string, referenced: string}>}
 * @phpstan-type ArchivePlan array{copy: string, children: list<ArchiveChild>}
 * @phpstan-type CascadeChild array{table: string, column: string, referenced: string, parent: int}
 * @phpstan-type BatchStatements array{table: string, match: string, write: string, archive: ArchivePlan|null, emails: string|null, record: string|null, cascades: list<CascadeChild>}
 * @phpstan-type AddressUsers array{keys: list<string>, columns: list<string>, users: list<string>}
 * @phpstan-type IpStatements array{table: string, lock: string, check: string, copy: string|null, delete: string}
 * @phpstan-type IpScan array{select: string, count: string, batchSize: int, statements: IpStatements, found: AddressUsers}
 */
class EventLogCleanup
{
    private const PREFIX = '%PREFIX%';
    private readonly string $dbPrefix;

    /**
     * Constant used to indicate where the query can place "SET a = :a" when query is an update.
     */
    private const SET = '%SET%';

    public const DEFAULT_DAYS         = 365;
    public const CAMPAIGN_LEAD_EVENTS = 'campaign_lead_event_log';
    public const LEAD_EVENTS          = 'lead_event_log';
    public const EMAIL_STATS          = 'email_stats';
    public const EMAIL_STATS_TOKENS   = 'email_stats_tokens';
    private const EMAIL_STATS_DEVICES = 'email_stats_devices';
    public const PAGE_HITS            = 'page_hits';
    public const ARCHIVE_PREFIX       = 'housekeeping_archive_';
    public const EMAIL_LIST_XREF      = 'email_list_xref';
    public const ANONYMOUS_CONTACTS   = 'leads';
    public const SEGMENT_EMAIL_FIELDS = ['lead_email_received', 'lead_email_sent'];
    private const ID_RANGE_TYPES      = ['fromId' => \PDO::PARAM_INT, 'toId' => \PDO::PARAM_INT];
    private const MAX_ID_SPAN         = 50000;

    /**
     * What a run prints while the plugin is disabled.
     */
    public const DISABLED_MESSAGE = 'Mautic Housekeeping is currently not enabled. To use it, please enable the plugin in your Mautic plugin management.';

    /**
     * The most IDs one statement that records cleaned emails lists, so MySQL keeps reading email_stats by its primary key.
     */
    private const RECORD_CHUNK = 1000;

    /**
     * The core segment filters that read email_stats rows or email clicks without naming an email, such as a date or a count.
     */
    private const SEGMENT_EMAIL_ACTIVITY_FIELDS = ['email_clicked_link_date', 'email_id', 'lead_email_read_count', 'lead_email_read_date', 'lead_email_sent_date'];

    /**
     * The segment filter operators whose query ignores the filter's value.
     */
    private const SEGMENT_VALUELESS_OPERATORS = ['empty', '!empty'];

    /**
     * The segment filter operators whose text value Mautic splits on | into a list.
     */
    private const SEGMENT_LIST_OPERATORS = ['in', '!in'];

    /**
     * The segment filter operator that holds a list of filters in its properties.
     */
    private const SEGMENT_CUSTOM_OPERATOR = 'custom_operator';

    /**
     * The condition that keeps the rows of the excluded emails, for each operation that can name an email, in the order they are added.
     */
    private const EXCLUDE_EMAIL_CONDITIONS = [
        self::EMAIL_STATS         => ' AND ('.self::PREFIX.'email_stats.email_id IS NULL OR '.self::PREFIX.'email_stats.email_id NOT IN (:excludeEmailIds))',
        self::EMAIL_STATS_TOKENS  => ' AND ('.self::PREFIX.'email_stats.email_id IS NULL OR '.self::PREFIX.'email_stats.email_id NOT IN (:excludeEmailIds))',
        self::EMAIL_STATS_DEVICES => ' AND '.self::PREFIX.'email_stats_devices.stat_id NOT IN (SELECT id FROM '.self::PREFIX.'email_stats WHERE email_id IN (:excludeEmailIds))',
        self::PAGE_HITS           => ' AND ('.self::PREFIX.'page_hits.email_id IS NULL OR '.self::PREFIX.'page_hits.email_id NOT IN (:excludeEmailIds))',
    ];

    public const IP_ADDRESSES          = 'ip_addresses';
    public const IP_KEEP_NEWEST        = 1000000;
    public const IP_SLICE_BLOCK        = 100000;
    private const IP_SCAN_SPAN         = 10000;
    private const IP_INDEX_PREFIX      = 'housekeeping_';
    private const LONGEST_INDEX_NAME   = 64;
    private const IP_LOCK_WAIT_TIMEOUT = 30;
    private const IP_WINDOW_TYPES      = ['lastId' => \PDO::PARAM_INT, 'toId' => \PDO::PARAM_INT];
    private const IP_ISOLATION         = 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED';
    private const IP_PLAIN_NAME        = '/\A[A-Za-z0-9_$]+\z/';

    /**
     * The date column of each table whose IDs grow with that date. The campaign log is left out, because its date_triggered can be set long after the row is created.
     */
    private const DATE_COLUMNS = [
        self::LEAD_EVENTS         => 'date_added',
        self::EMAIL_STATS         => 'date_sent',
        self::EMAIL_STATS_TOKENS  => 'date_sent',
        self::EMAIL_STATS_DEVICES => 'date_opened',
        self::PAGE_HITS           => 'date_hit',
    ];

    /**
     * @var array<string, string>
     */
    private array $queriesTemplate = [
        self::CAMPAIGN_LEAD_EVENTS => self::PREFIX.'campaign_lead_event_log WHERE ('.self::PREFIX.'campaign_lead_event_log.id NOT IN (SELECT maxId FROM (SELECT MAX(clel2.id) as maxId FROM '.self::PREFIX.'campaign_lead_event_log clel2 GROUP BY lead_id, campaign_id) as maxIds) AND '.self::PREFIX.'campaign_lead_event_log.date_triggered < DATE_SUB(NOW(),INTERVAL :daysOld DAY))',
        self::LEAD_EVENTS          => self::PREFIX.'lead_event_log WHERE date_added < DATE_SUB(NOW(),INTERVAL :daysOld DAY)',
        self::EMAIL_STATS          => self::PREFIX.'email_stats LEFT JOIN '.self::PREFIX.'emails ON '.self::PREFIX.'email_stats.email_id = '.self::PREFIX.'emails.id WHERE ('.self::PREFIX.'emails.is_published = 0 OR '.self::PREFIX.'emails.publish_down < DATE_SUB(NOW(),INTERVAL :daysOld DAY) OR '.self::PREFIX.'email_stats.email_id IS NULL) AND '.self::PREFIX.'email_stats.date_sent < DATE_SUB(NOW(),INTERVAL :daysOld DAY)',
        self::EMAIL_STATS_TOKENS   => self::PREFIX.'email_stats '.self::SET.' WHERE date_sent < DATE_SUB(NOW(),INTERVAL :daysOld DAY) AND tokens IS NOT NULL',
        self::EMAIL_STATS_DEVICES  => self::PREFIX.'email_stats_devices WHERE '.self::PREFIX.'email_stats_devices.date_opened < DATE_SUB(NOW(),INTERVAL :daysOld DAY)',
        self::PAGE_HITS            => self::PREFIX.'page_hits WHERE date_hit < DATE_SUB(NOW(),INTERVAL :daysOld DAY)',
        self::ANONYMOUS_CONTACTS   => self::PREFIX.'leads WHERE '.self::PREFIX.'leads.date_identified IS NULL AND '.self::PREFIX.'leads.last_active IS NULL AND '.self::PREFIX.'leads.date_added < DATE_SUB(NOW(),INTERVAL :daysOld DAY)',
    ];

    /**
     * @var array<string, string>
     */
    private array $update = [
        self::EMAIL_STATS_TOKENS => 'SET tokens = NULL',
    ];

    /**
     * @var array<string, array<string, int|list<int>|list<string>>>
     */
    private array $params = [
        self::CAMPAIGN_LEAD_EVENTS => [
            'daysOld' => self::DEFAULT_DAYS,
        ],
        self::LEAD_EVENTS          => [
            'daysOld' => self::DEFAULT_DAYS,
        ],
        self::EMAIL_STATS          => [
            'daysOld' => self::DEFAULT_DAYS,
        ],
        self::EMAIL_STATS_TOKENS   => [
            'daysOld' => self::DEFAULT_DAYS,
        ],
        self::EMAIL_STATS_DEVICES  => [
            'daysOld' => self::DEFAULT_DAYS,
        ],
        self::PAGE_HITS            => [
            'daysOld' => self::DEFAULT_DAYS,
        ],
        self::ANONYMOUS_CONTACTS   => [
            'daysOld' => self::DEFAULT_DAYS,
        ],
    ];

    /**
     * @var array<string, array<string, int>>
     */
    private array $types = [
        self::CAMPAIGN_LEAD_EVENTS => [
            'daysOld' => \PDO::PARAM_INT,
        ],
        self::LEAD_EVENTS          => [
            'daysOld' => \PDO::PARAM_INT,
        ],
        self::EMAIL_STATS          => [
            'daysOld' => \PDO::PARAM_INT,
        ],
        self::EMAIL_STATS_TOKENS   => [
            'daysOld' => \PDO::PARAM_INT,
        ],
        self::EMAIL_STATS_DEVICES  => [
            'daysOld' => \PDO::PARAM_INT,
        ],
        self::PAGE_HITS            => [
            'daysOld' => \PDO::PARAM_INT,
        ],
        self::ANONYMOUS_CONTACTS   => [
            'daysOld' => \PDO::PARAM_INT,
        ],
    ];

    private string $dryRunMessage       = ' This is a dry run.';
    private string $dryRunDeleteMessage = ' rows would have been deleted.';
    private string $runDeleteMessage    = ' rows have been deleted.';
    private string $dryRunUpdateMessage = ' will be set to NULL.';
    private string $runUpdateMessage    = ' have been set to NULL.';

    /**
     * @var list<string>
     */
    private array $leadObjects = [];

    private ?int $rowsLeft = null;

    private bool $archive = false;

    private int $ipSlice = 1;

    private int $ipSlices = 1;

    private string $ipMessage = '';

    private int $ipDeletedRows = 0;

    private int $ipCheckedId = 0;

    private bool $unlinkSegments = false;

    /**
     * @var list<int>
     */
    private array $protectedEmails = [];

    /**
     * @var array<int, true>
     */
    private array $keptEmails = [];

    private int $unlinkedLinks = 0;

    /**
     * @var array<int, true>
     */
    private array $unlinkedEmails = [];

    /**
     * The tables whose foreign key to leads does not cascade, which must have no row for the contacts of a batch.
     *
     * @var list<array{table: string, column: string}>
     */
    private array $contactGuards = [];

    /**
     * The rows that the cascade of the anonymous contacts cleanup removed, or would remove on a dry run, for each table without the prefix.
     *
     * @var array<string, int>
     */
    private array $cascadeRows = [];

    /**
     * The tables, named as in the database, whose rows the last run deleted or changed.
     *
     * @var list<string>
     */
    private array $changedTables = [];

    /**
     * The tables, named as in the database, whose rows a foreign key cascade of this run's deletes removed, as counted or copied by each batch.
     *
     * @var list<string>
     */
    private array $cascadedTables = [];

    private bool $isCascadeCounted = false;

    /**
     * The rows that point at rows the cascade of the anonymous contacts cleanup would remove, for each table without the prefix, counted on a dry run.
     *
     * @var array<string, int>
     */
    private array $belowRows = [];

    /**
     * @var array<string, string>
     */
    private readonly array $defaultQueries;

    /**
     * @var array<string, array<string, int|list<int>|list<string>>>
     */
    private readonly array $defaultParams;

    /**
     * @var array<string, array<string, int>>
     */
    private readonly array $defaultTypes;

    /**
     * Sets up the cleanup on this database connection, and keeps the default conditions every run starts from.
     *
     * @param Connection      $connection the database connection
     * @param string|null     $dbPrefix   the table prefix, or null for none
     * @param Config          $config     tells whether the plugin is published
     * @param LoggerInterface $logger     logs the failed optimizations and the retried ip_addresses batches
     */
    public function __construct(private readonly Connection $connection, ?string $dbPrefix, private readonly Config $config, private readonly LoggerInterface $logger)
    {
        $this->dbPrefix       = $dbPrefix ?? '';
        $this->defaultQueries = $this->queriesTemplate;
        $this->defaultParams  = $this->params;
        $this->defaultTypes   = $this->types;
    }

    /**
     * Tells whether the plugin is disabled in Mautic's plugin management, so no step of a run may start.
     *
     * @return bool true when it is not published or cannot be found
     */
    public function isDisabled(): bool
    {
        return !$this->config->isPublished();
    }

    /**
     * Limits the lead_event_log cleanup to these values of its object column.
     *
     * @param list<string> $leadObjects the objects to clean
     *
     * @return void
     */
    public function setLeadObjects(array $leadObjects): void
    {
        $this->leadObjects = $leadObjects;
    }

    /**
     * Limits the ip_addresses cleanup to one slice of its ID blocks.
     *
     * @param int $slice  the slice to check, from 1 to $slices
     * @param int $slices how many slices share the ID blocks, at least 1
     *
     * @return void
     */
    public function setIpSlice(int $slice, int $slices): void
    {
        if ($slice < 1 || $slice > $slices) {
            throw new \InvalidArgumentException('An ip_addresses slice must be N of M, with N from 1 to M.');
        }

        $this->ipSlice  = $slice;
        $this->ipSlices = $slices;
    }

    /**
     * Makes the email_stats cleanup remove the segments of each email whose stats it deletes, and of that email's variants and translations,
     * and keep the stats of a closed email while one of its variants or translations is still open or excluded.
     *
     * @param bool $unlinkSegments true to remove the segments in the same transaction as the stats
     *
     * @return void
     */
    public function setUnlinkSegments(bool $unlinkSegments): void
    {
        $this->unlinkSegments = $unlinkSegments;
    }

    /**
     * Makes each delete count, before it runs, the rows its foreign key cascades remove from each table they reach, at every level, so changedTables() lists those tables.
     * With the archive on the copies already count them, and without it each batch sends one count per cascading key that reaches rows.
     *
     * @param bool $isCascadeCounted true to count them
     *
     * @return void
     */
    public function setCascadeCounting(bool $isCascadeCounted): void
    {
        $this->isCascadeCounted = $isCascadeCounted;
    }

    /**
     * Reads the filters of every segment, published or not, and collects the email IDs that the filters on these fields name.
     * It also lists the segments with a filter on email activity that names no email, such as a date, a count, or one of these fields with the empty or not empty operator,
     * because no email ID can keep them as they are.
     * It rejects a segment whose filters cannot be read, a filter with no field name, and a value of these fields that is not an email ID.
     *
     * @param list<string> $fields the filter fields whose values are email IDs
     *
     * @return array{emails: list<int>, segments: list<int>} the email IDs, and the segments that no email ID can keep, both in ascending order
     */
    public function findSegmentEmails(array $fields): array
    {
        $emails   = [];
        $segments = [];
        $rows     = $this->connection->executeQuery('SELECT id, filters FROM '.$this->dbPrefix.'lead_lists ORDER BY id', [], [])->fetchAllAssociative();

        foreach ($rows as $row) {
            $segmentId = DatabaseValue::toInt($row['id']);

            foreach ($this->flatFilters($segmentId, $this->filtersOf($segmentId, $row['filters'])) as $filter) {
                $ids = $this->segmentEmailIdsOf($segmentId, $filter, $fields);

                if ([] === $ids) {
                    $segments[$segmentId] = true;
                }

                foreach ($ids ?? [] as $id) {
                    $emails[$id] = true;
                }
            }
        }

        $emails = array_keys($emails);
        sort($emails);

        return ['emails' => $emails, 'segments' => array_keys($segments)];
    }

    /**
     * Reads what one filter of a segment says about emails.
     * A filter on email activity that names no email, or one of these fields with the empty or not empty operator, names no email ID that can keep the segment.
     *
     * @param int          $segmentId the segment the filter belongs to
     * @param array<mixed> $filter    the filter, with a string field name
     * @param list<string> $fields    the filter fields whose values are email IDs
     *
     * @return list<int>|null the email IDs the filter names, an empty list when no email ID can keep the segment, null when the filter has nothing to do with emails
     */
    private function segmentEmailIdsOf(int $segmentId, array $filter, array $fields): ?array
    {
        $field = $filter['field'];

        if (!in_array($field, $fields, true)) {
            return in_array($field, self::SEGMENT_EMAIL_ACTIVITY_FIELDS, true) ? [] : null;
        }

        if (in_array($filter['operator'] ?? null, self::SEGMENT_VALUELESS_OPERATORS, true)) {
            return [];
        }

        $ids = $this->emailIdsOf($filter);

        if (null === $ids) {
            throw new \UnexpectedValueException('Segment '.$segmentId.' has a value in its '.$field.' filter that is not an email ID.');
        }

        return $ids;
    }

    /**
     * Deletes or changes the old rows of the chosen operations, or counts them on a dry run, and describes what it did.
     * Each run starts from the default conditions, so nothing an earlier run added to them is kept.
     * A run with $maxRows stops once it has deleted or changed that many rows in all, and later operations do not start.
     * Rows removed through a foreign key cascade are not counted, and neither are the segment links that the segment unlink removes.
     * With $archive, each batch copies its rows, and the child rows a cascade removes with them, to housekeeping_archive_ tables in the same transaction as the write.
     * Both need $batchSize, and a dry run ignores them.
     * The ip_addresses cleanup runs last, outside the transactions of the other operations, and needs $batchSize outside a dry run.
     * The anonymous contacts cleanup needs $batchSize outside a dry run too, and its rows are counted as contacts, without the rows its cascade removes.
     *
     * @param int                           $daysOld         how old a row must be, in days
     * @param int|null                      $campaignId      the campaign whose event log rows to clean, or null for every campaign
     * @param bool                          $dryRun          true to only count
     * @param non-empty-array<string, bool> $operations      each operation, with true when it runs
     * @param OutputInterface               $output          prints the statements when verbose
     * @param list<int>|null                $excludeEmailIds the emails whose rows the run keeps
     * @param int|null                      $batchSize       the most rows one batch writes, or null to write each operation at once
     * @param int|null                      $maxRows         the most rows the run deletes or changes in all, or null for no limit
     * @param bool                          $archive         true to copy every row to a housekeeping_archive_ table before it is written
     *
     * @return string the run's message
     */
    public function deleteEventLogEntries(int $daysOld, ?int $campaignId, bool $dryRun, array $operations, OutputInterface $output, ?array $excludeEmailIds = null, ?int $batchSize = null, ?int $maxRows = null, bool $archive = false): string
    {
        $this->changedTables  = [];
        $this->cascadedTables = [];

        if ($this->isDisabled()) {
            return self::DISABLED_MESSAGE;
        }

        $this->queriesTemplate = $this->defaultQueries;
        $this->params          = $this->defaultParams;
        $this->types           = $this->defaultTypes;

        $this->setUpBatchGuards($dryRun, $batchSize, $maxRows, $archive);

        $ipAddresses     = (bool) ($operations[self::IP_ADDRESSES] ?? false);
        $this->ipMessage = '';
        unset($operations[self::IP_ADDRESSES]);

        if ($ipAddresses && !$dryRun && null === $batchSize) {
            throw new \InvalidArgumentException('The ip_addresses cleanup needs a batch size.');
        }

        $operations     = $this->addRunConditions($operations, $campaignId, $daysOld, $excludeEmailIds);
        $unlinkSegments = $this->prepareSegmentRun($operations, $dryRun, $batchSize, $excludeEmailIds);
        $this->prepareContactRun($operations, $dryRun, $batchSize);
        $result = $this->runOperations($operations, $dryRun, $batchSize, $unlinkSegments, $output);

        if ($ipAddresses) {
            $operations[self::IP_ADDRESSES] = true;
            $result[self::IP_ADDRESSES]     = 0 === $this->rowsLeft ? 0 : $this->cleanIpAddresses($dryRun, $batchSize ?? 0, $output);
        }

        if (!$dryRun) {
            $this->changedTables = $this->changedTablesOf($result);
        }

        return $this->runMessage($operations, $result, $dryRun, $unlinkSegments, $maxRows).$this->ipMessage;
    }

    /**
     * Sets the age every operation's rows must reach, unless it is the default.
     *
     * @param int $daysOld how old a row must be, in days
     *
     * @return void
     */
    private function setDaysOld(int $daysOld): void
    {
        if (self::DEFAULT_DAYS !== $daysOld) {
            foreach ($this->params as $index => $item) {
                $this->params[$index]['daysOld'] = $daysOld;
            }
        }
    }

    /**
     * Adds the run's own conditions to the operations' queries: the age, the campaign, the lead_event_log objects and the excluded emails.
     * The email_stats cleanup runs after its devices cleanup, so a device row never points at a deleted stat.
     *
     * @param array<string, bool> $operations      each operation, with true when it runs
     * @param int|null            $campaignId      the campaign whose event log rows to clean, or null for every campaign
     * @param int                 $daysOld         how old a row must be, in days
     * @param list<int>|null      $excludeEmailIds the emails whose rows the run keeps
     *
     * @return array<string, bool> the operations in the order they run
     */
    private function addRunConditions(array $operations, ?int $campaignId, int $daysOld, ?array $excludeEmailIds): array
    {
        $this->setDaysOld($daysOld);

        if (null !== $campaignId && $operations[self::CAMPAIGN_LEAD_EVENTS]) {
            $this->params[self::CAMPAIGN_LEAD_EVENTS]['cmpId'] = $campaignId;
            $this->types[self::CAMPAIGN_LEAD_EVENTS]['cmpId']  = \PDO::PARAM_INT;
            $this->queriesTemplate[self::CAMPAIGN_LEAD_EVENTS] .= ' AND campaign_id = :cmpId';
        }

        if ([] !== $this->leadObjects && ($operations[self::LEAD_EVENTS] ?? false)) {
            $this->params[self::LEAD_EVENTS]['leadObjects'] = $this->leadObjects;
            $this->types[self::LEAD_EVENTS]['leadObjects']  = ArrayParameterType::STRING;
            $this->queriesTemplate[self::LEAD_EVENTS] .= ' AND '.self::PREFIX.'lead_event_log.object IN (:leadObjects)';
        }

        if (array_key_exists(self::EMAIL_STATS, $operations) && $operations[self::EMAIL_STATS]) {
            unset($operations[self::EMAIL_STATS]);
            $operations[self::EMAIL_STATS_DEVICES] = true;
            $operations[self::EMAIL_STATS]         = true;
        }

        if (null !== $excludeEmailIds && [] !== $excludeEmailIds) {
            $this->addExcludedEmails($operations, $excludeEmailIds);
        }

        return $operations;
    }

    /**
     * Keeps the rows of the excluded emails in each operation that runs and can name an email.
     *
     * @param array<string, bool> $operations      each operation, with true when it runs
     * @param non-empty-list<int> $excludeEmailIds the emails whose rows the run keeps
     *
     * @return void
     */
    private function addExcludedEmails(array $operations, array $excludeEmailIds): void
    {
        foreach (self::EXCLUDE_EMAIL_CONDITIONS as $operation => $condition) {
            if ($operations[$operation] ?? false) {
                $this->queriesTemplate[$operation] .= $condition;
                $this->params[$operation]['excludeEmailIds'] = $excludeEmailIds;
                $this->types[$operation]['excludeEmailIds']  = ArrayParameterType::INTEGER;
            }
        }
    }

    /**
     * Starts the run's segment unlink counts afresh, and gets the unlink ready when the email_stats cleanup runs with it.
     *
     * @param array<string, bool> $operations      each operation, with true when it runs
     * @param bool                $dryRun          true to only count
     * @param int|null            $batchSize       the most rows one batch writes, or null to write each operation at once
     * @param list<int>|null      $excludeEmailIds the emails whose rows the run keeps
     *
     * @return bool true when the run removes segments
     */
    private function prepareSegmentRun(array $operations, bool $dryRun, ?int $batchSize, ?array $excludeEmailIds): bool
    {
        $unlinkSegments       = $this->unlinkSegments && ($operations[self::EMAIL_STATS] ?? false);
        $this->unlinkedLinks  = 0;
        $this->unlinkedEmails = [];
        $this->keptEmails     = [];

        if ($unlinkSegments) {
            if (!$dryRun && null === $batchSize) {
                throw new \InvalidArgumentException('Removing the segments needs a batch size.');
            }

            $this->prepareSegmentUnlink($dryRun, $excludeEmailIds);
        }

        return $unlinkSegments;
    }

    /**
     * Starts the run's contact guards and cascade counts afresh, and gets the anonymous contacts cleanup ready when it runs.
     *
     * @param array<string, bool> $operations each operation, with true when it runs
     * @param bool                $dryRun     true to only count
     * @param int|null            $batchSize  the most rows one batch writes, or null to write each operation at once
     *
     * @return void
     */
    private function prepareContactRun(array $operations, bool $dryRun, ?int $batchSize): void
    {
        $anonymousContacts   = (bool) ($operations[self::ANONYMOUS_CONTACTS] ?? false);
        $this->contactGuards = [];
        $this->cascadeRows   = [];
        $this->belowRows     = [];

        if ($anonymousContacts) {
            if (!$dryRun && null === $batchSize) {
                throw new \InvalidArgumentException('The anonymous contacts cleanup needs a batch size.');
            }

            $this->prepareAnonymousContacts();
        }
    }

    /**
     * Runs the operations: counts them on a dry run, writes them in batches with a batch size, or writes each at once without one.
     * A dry run and a run without a batch size run in one transaction, which is rolled back only when its commit fails.
     *
     * @param array<string, bool> $operations     each operation, with true when it runs
     * @param bool                $dryRun         true to only count
     * @param int|null            $batchSize      the most rows one batch writes, or null to write each operation at once
     * @param bool                $unlinkSegments true when the run removes segments
     * @param OutputInterface     $output         prints the statements when verbose
     *
     * @return array<string, int> the rows each operation deleted, changed or counted
     */
    private function runOperations(array $operations, bool $dryRun, ?int $batchSize, bool $unlinkSegments, OutputInterface $output): array
    {
        $result = [
            self::CAMPAIGN_LEAD_EVENTS => 0,
            self::LEAD_EVENTS          => 0,
            self::EMAIL_STATS          => 0,
            self::EMAIL_STATS_TOKENS   => 0,
            self::EMAIL_STATS_DEVICES  => 0,
            self::PAGE_HITS            => 0,
            self::ANONYMOUS_CONTACTS   => 0,
        ];

        $useSingleTransaction = ($dryRun || null === $batchSize) && in_array(true, $operations, true);

        if ($useSingleTransaction) {
            $this->connection->beginTransaction();
        }

        if ($dryRun) {
            $result = $this->countOperations($operations, $unlinkSegments, $result, $output);
        } elseif (null !== $batchSize) {
            $result = $this->writeOperationsInBatches($operations, $batchSize, $result, $output);
        } else {
            $result = $this->writeOperationsAtOnce($operations, $result, $output);
        }

        if ($useSingleTransaction) {
            try {
                $this->connection->commit();
            } catch (\Throwable $throwable) {
                $this->connection->rollBack();
                throw $throwable;
            }
        }

        return $result;
    }

    /**
     * Counts the rows each operation would delete or change, after the segment links the run would remove.
     *
     * @param array<string, bool> $operations     each operation, with true when it runs
     * @param bool                $unlinkSegments true when the run removes segments
     * @param array<string, int>  $result         the rows of each operation so far
     * @param OutputInterface     $output         prints each count's SQL when verbose
     *
     * @return array<string, int> the rows of each operation
     */
    private function countOperations(array $operations, bool $unlinkSegments, array $result, OutputInterface $output): array
    {
        if ($unlinkSegments) {
            $this->countSegmentLinks();
        }

        foreach ($operations as $operation => $enabled) {
            if (false === $enabled) {
                continue;
            }

            $queryTemplate = $this->queriesTemplate[$operation];
            $queryTemplate = str_replace(self::SET, '', $queryTemplate);

            $sql                = 'SELECT COUNT(1) as cnt FROM '.str_replace(self::PREFIX, $this->dbPrefix, $queryTemplate);
            $statement          = $this->connection->executeQuery($sql, $this->params[$operation], $this->types[$operation]);
            $result[$operation] = DatabaseValue::toInt($statement->fetchOne());

            if ($output->isVerbose()) {
                $output->writeln($sql);
            }

            if (self::ANONYMOUS_CONTACTS === $operation) {
                $this->countContactCascades();
            }
        }

        return $result;
    }

    /**
     * Writes each operation in batches, and starts none once the row limit is reached.
     *
     * @param array<string, bool> $operations each operation, with true when it runs
     * @param int                 $batchSize  the most rows one batch writes
     * @param array<string, int>  $result     the rows of each operation so far
     * @param OutputInterface     $output     prints the statements when verbose
     *
     * @return array<string, int> the rows of each operation
     */
    private function writeOperationsInBatches(array $operations, int $batchSize, array $result, OutputInterface $output): array
    {
        foreach ($operations as $operation => $enabled) {
            if (false === $enabled || 0 === $this->rowsLeft) {
                continue;
            }

            $result[$operation] = $this->runOperationInBatches($operation, $batchSize, $output);
        }

        return $result;
    }

    /**
     * Deletes or changes the rows of each operation in one statement.
     *
     * @param array<string, bool> $operations each operation, with true when it runs
     * @param array<string, int>  $result     the rows of each operation so far
     * @param OutputInterface     $output     prints each statement when verbose
     *
     * @return array<string, int> the rows of each operation
     */
    private function writeOperationsAtOnce(array $operations, array $result, OutputInterface $output): array
    {
        foreach ($operations as $operation => $enabled) {
            if (false === $enabled) {
                continue;
            }

            $queryTemplate = $this->queriesTemplate[$operation];
            if (array_key_exists($operation, $this->update)) {
                $queryTemplate = str_replace(self::SET, $this->update[$operation], $queryTemplate);
                $sql           = 'UPDATE LOW_PRIORITY '.str_replace(self::PREFIX, $this->dbPrefix, $queryTemplate);
            } else {
                $table = $this->dbPrefix.$operation;
                $rows  = str_replace(self::PREFIX, $this->dbPrefix, $queryTemplate);
                $sql   = 'DELETE LOW_PRIORITY '.$table.' FROM '.$rows;

                if ($this->isCascadeCounted) {
                    $this->recordCascades($operation, $this->cascadeRowCountsOf($this->cascadeChildrenOf($table), $table, $rows, $this->params[$operation], $this->types[$operation]));
                }

                if (self::EMAIL_STATS === $operation) {
                    $result[$operation] = $this->deleteStatsAtOnce($sql, $rows, $table);

                    if ($output->isVerbose()) {
                        $output->writeln($sql);
                    }

                    continue;
                }
            }

            $statement          = $this->connection->executeQuery($sql, $this->params[$operation], $this->types[$operation]);
            $result[$operation] = $statement->rowCount();

            if ($output->isVerbose()) {
                $output->writeln($sql);
            }
        }

        return $result;
    }

    /**
     * Deletes the email_stats rows in one statement, after recording their emails, both on one cutoff:
     * the session's time is held for the two statements, because MySQL reads NOW() again at the start of each statement.
     *
     * @param string $deleteSql the delete
     * @param string $rows      the rows it deletes, as a FROM clause with its WHERE
     * @param string $table     the email_stats table, with its prefix
     *
     * @return int how many rows were deleted
     */
    private function deleteStatsAtOnce(string $deleteSql, string $rows, string $table): int
    {
        $params = $this->params[self::EMAIL_STATS];
        $types  = $this->types[self::EMAIL_STATS];

        $this->connection->executeStatement('SET TIMESTAMP = UNIX_TIMESTAMP()');

        try {
            $this->connection->executeStatement($this->cleanedEmailsInsert($rows, $table), $params, $types);

            return $this->connection->executeQuery($deleteSql, $params, $types)->rowCount();
        } finally {
            $this->connection->executeStatement('SET TIMESTAMP = DEFAULT');
        }
    }

    /**
     * Sorts the rows of the operations that ran into the deletes and the changes.
     *
     * @param array<string, bool> $operations each operation, with true when it ran
     * @param array<string, int>  $result     the rows of each operation
     *
     * @return array{delete: array<string, int>, update: array<string, int>} the rows of the deletes and of the changes, in the order the operations ran
     */
    private function splitResults(array $operations, array $result): array
    {
        $operationsResult = [
            'delete' => [],
            'update' => [],
        ];
        foreach ($operations as $operation => $enabled) {
            if (false === $enabled) {
                continue;
            }

            if (array_key_exists($operation, $this->update)) {
                $operationsResult['update'][$operation] = $result[$operation];
            } else {
                $operationsResult['delete'][$operation] = $result[$operation];
            }
        }

        return $operationsResult;
    }

    /**
     * Describes the rows the run deleted and changed, or would on a dry run, then the segment links, then the run's notes.
     *
     * @param array<string, bool> $operations     each operation, with true when it ran
     * @param array<string, int>  $result         the rows of each operation
     * @param bool                $dryRun         true when the run only counted
     * @param bool                $unlinkSegments true when the run removed segments
     * @param int|null            $maxRows        the run's row limit, or null for none
     *
     * @return string the run's message, without the ip_addresses sentences
     */
    private function runMessage(array $operations, array $result, bool $dryRun, bool $unlinkSegments, ?int $maxRows): string
    {
        $operationsResult = $this->splitResults($operations, $result);

        $message = $this->generateMessage($operationsResult['delete'], $dryRun ? $this->dryRunDeleteMessage : $this->runDeleteMessage);
        if ('' !== $updateMessage = $this->generateMessage($operationsResult['update'], $dryRun ? $this->dryRunUpdateMessage : $this->runUpdateMessage)) {
            $message .= ' '.$updateMessage;
        }

        if ($unlinkSegments) {
            $message .= $this->segmentMessage($dryRun);
        }

        return $message.$this->runNotes($dryRun, $maxRows);
    }

    /**
     * Describes what the contact cascade removed and what points at it, then whether the run was a dry run, archived its rows, or stopped at its limit.
     *
     * @param bool     $dryRun  true when the run only counted
     * @param int|null $maxRows the run's row limit, or null for none
     *
     * @return string the sentences, each starting with a space
     */
    private function runNotes(bool $dryRun, ?int $maxRows): string
    {
        $message = '';

        if ([] !== $this->cascadeRows) {
            $message .= ' With the contacts, the cascade '.($dryRun ? 'would remove ' : 'removed ').$this->generateMessage($this->cascadeRows, ' rows.');
        }

        if ([] !== $this->belowRows) {
            $message .= ' '.$this->generateMessage($this->belowRows, ' rows point at those rows, so a run with --archive would stop, and a run without it would remove or change them, or stop where their key blocks the delete.');
        }

        if ($dryRun) {
            $message .= $this->dryRunMessage;
        }

        if ($this->archive) {
            $message .= ' Every deleted or changed row was copied to a '.self::ARCHIVE_PREFIX.' table first.';
        }

        if (0 === $this->rowsLeft) {
            $message .= ' Stopped at the limit of '.$maxRows.' rows for this run. Any rows left wait for the next run.';
        }

        return $message;
    }

    /**
     * Checks the row limit and the archive against the batch size, and keeps them for the batches. A dry run uses neither.
     *
     * @param bool     $dryRun    true to only count
     * @param int|null $batchSize the most rows one batch writes, or null to write each operation at once
     * @param int|null $maxRows   the most rows the run deletes or changes in all, or null for no limit
     * @param bool     $archive   true to copy every row to a housekeeping_archive_ table before it is written
     *
     * @return void
     */
    private function setUpBatchGuards(bool $dryRun, ?int $batchSize, ?int $maxRows, bool $archive): void
    {
        if (null !== $maxRows && $maxRows < 1) {
            throw new \InvalidArgumentException('A row limit must be greater than 0.');
        }

        if (null === $batchSize && !$dryRun && (null !== $maxRows || $archive)) {
            throw new \InvalidArgumentException('A row limit and an archive need a batch size.');
        }

        $this->rowsLeft = $dryRun ? null : $maxRows;
        $this->archive  = $archive && !$dryRun;
    }

    /**
     * Lists the rows of each table as "N table", joined by commas and a final "and", followed by the postfix.
     *
     * @param array<string, int> $result  the rows of each table, in the order to list them
     * @param string             $postfix the end of the sentence
     *
     * @return string the sentence, or nothing when there is no table
     */
    private function generateMessage(array $result, string $postfix): string
    {
        $message       = '';
        $lastOperation = array_key_last($result);
        foreach ($result as $operation => $resultCount) {
            if ('' !== $message) {
                if ($lastOperation === $operation) {
                    $message .= ' and ';
                } else {
                    $message .= ', ';
                }
            }

            $message .= $resultCount.' '.$operation;
        }

        if ('' === $message) {
            return '';
        }

        return $message.$postfix;
    }

    /**
     * Deletes or updates the rows of one operation in batches, each committed on its own.
     * It selects forward by ID, so rows the conditions keep are not read again for every batch.
     * The write repeats the conditions, so a row that stopped matching after the select stays.
     * The select stops where the rows newer than the cutoff begin, so the last batch does not read on to the end of the table.
     * A row older than the cutoff with an ID past that point waits for a later run.
     * Under a row limit, a batch selects no more rows than the limit has left, and the write never goes past it.
     * Each batch is locked, checked and written by its ID range and its conditions, never by a list of IDs:
     * a long list of IDs can make MySQL give up the range analysis on a table with many indexes and scan the whole table.
     * A selected batch is written in windows of fewer than MAX_ID_SPAN IDs, so rows spread thinly among rows the conditions keep
     * do not lock a long stretch of them, and every window of one select is written before the next select.
     *
     * @param string          $operation the operation to run
     * @param int             $batchSize the most rows one select returns
     * @param OutputInterface $output    prints the select and the write when verbose
     *
     * @return int how many rows were deleted or changed
     */
    private function runOperationInBatches(string $operation, int $batchSize, OutputInterface $output): int
    {
        $table      = $this->dbPrefix.(self::EMAIL_STATS_TOKENS === $operation ? self::EMAIL_STATS : $operation);
        $template   = str_replace(self::PREFIX, $this->dbPrefix, $this->queriesTemplate[$operation]);
        $selectSql  = $this->batchSelectSql($operation, $table, $template);
        $statements = $this->batchStatements($operation, $table, $template);

        if ($output->isVerbose()) {
            $output->writeln($selectSql.$batchSize);
            $output->writeln($statements['write']);
        }

        $affectedRows = 0;
        $lastId       = 0;

        do {
            $limit = null === $this->rowsLeft ? $batchSize : min($batchSize, $this->rowsLeft);
            $ids   = $this->connection->executeQuery(
                $selectSql.$limit,
                $this->params[$operation] + ['lastId' => $lastId],
                $this->types[$operation] + ['lastId' => \PDO::PARAM_INT]
            )->fetchFirstColumn();

            if ([] === $ids) {
                break;
            }

            [$writtenRows, $lastId] = $this->writeWindows($operation, $statements, DatabaseValue::toIntList($ids));
            $affectedRows += $writtenRows;
        } while (count($ids) === $limit && 0 !== $this->rowsLeft);

        return $affectedRows;
    }

    /**
     * Builds the select of an operation's batches, which stops where the rows newer than the cutoff begin.
     *
     * @param string $operation the operation to run
     * @param string $table     the operation's table, with its prefix
     * @param string $template  the operation's conditions, with the prefix in place
     *
     * @return string the select, up to its LIMIT keyword
     */
    private function batchSelectSql(string $operation, string $table, string $template): string
    {
        $idColumn     = $table.'.id';
        $firstNewerId = $this->findFirstNewerId($operation, $table);
        $idBound      = null === $firstNewerId ? '' : ' AND '.$idColumn.' < '.$firstNewerId;

        return 'SELECT '.$idColumn.' FROM '.str_replace(self::SET, '', $template).' AND '.$idColumn.' > :lastId'.$idBound.' ORDER BY '.$idColumn.' LIMIT ';
    }

    /**
     * Builds the statements each batch of an operation runs, and with the archive on creates its archive tables.
     *
     * @param string $operation the operation to run
     * @param string $table     the operation's table, with its prefix
     * @param string $template  the operation's conditions, with the prefix in place
     *
     * @return BatchStatements the statements
     */
    private function batchStatements(string $operation, string $table, string $template): array
    {
        $idColumn   = $table.'.id';
        $idRange    = ' AND '.$idColumn.' BETWEEN :fromId AND :toId';
        $rows       = str_replace(self::SET, '', $template).$idRange;
        $statements = [
            'table'   => $table,
            'match'   => 'SELECT '.$idColumn.' FROM '.$rows.' ORDER BY '.$idColumn.' FOR UPDATE',
            'write'   => 'DELETE LOW_PRIORITY '.$table.' FROM '.$template.$idRange,
            'archive'  => $this->archive ? $this->prepareArchive($operation, $table, $rows) : null,
            'emails'   => $this->unlinkSegments && self::EMAIL_STATS === $operation ? 'SELECT DISTINCT '.$table.'.email_id FROM '.$rows : null,
            'record'   => self::EMAIL_STATS === $operation ? $this->cleanedEmailsInsert($table.' WHERE '.$table.'.id IN (:batchIds)', $table) : null,
            'cascades' => [],
        ];

        if (array_key_exists($operation, $this->update)) {
            $statements['write'] = 'UPDATE LOW_PRIORITY '.str_replace(self::SET, $this->update[$operation], $template).$idRange;
        } elseif ($this->isCascadeCounted && !$this->archive) {
            $statements['cascades'] = $this->cascadeChildrenOf($table);
        }

        return $statements;
    }

    /**
     * Writes every window of one select, until the row limit is reached.
     *
     * @param string              $operation  the operation to run
     * @param BatchStatements     $statements the statements of the operation
     * @param non-empty-list<int> $ids        the IDs the select found, in ascending order
     *
     * @return array{0: int, 1: int} how many rows were deleted or changed, and the last ID of the last window written
     */
    private function writeWindows(string $operation, array $statements, array $ids): array
    {
        $affectedRows = 0;
        $lastId       = 0;

        foreach ($this->windowsOf($ids) as $window) {
            $range       = ['fromId' => $window[0], 'toId' => $window[count($window) - 1]];
            $writtenRows = $this->writeBatch($operation, $statements, $range);
            $affectedRows += $writtenRows;
            $lastId = $range['toId'];

            if (null !== $this->rowsLeft) {
                $this->rowsLeft = max(0, $this->rowsLeft - $writtenRows);
            }

            if (0 === $this->rowsLeft) {
                break;
            }
        }

        return [$affectedRows, $lastId];
    }

    /**
     * Splits IDs in ascending order into windows that each span fewer than MAX_ID_SPAN IDs, so one select feeds every window.
     *
     * @param list<int> $ids
     *
     * @return list<non-empty-list<int>>
     */
    private function windowsOf(array $ids): array
    {
        $windows = [];

        foreach ($ids as $id) {
            $last = array_key_last($windows);

            if (null === $last || $id >= $windows[$last][0] + self::MAX_ID_SPAN) {
                $windows[] = [$id];
            } else {
                $windows[$last][] = $id;
            }
        }

        return $windows;
    }

    /**
     * Creates the archive tables an operation needs, and returns the statements each batch uses to copy its rows.
     * A delete also copies the rows of each child table that a foreign key cascade empties with it.
     * The ip_addresses cleanup has no child rows to copy, because it deletes only addresses that no table uses, so no foreign key acts on its delete.
     * The anonymous contacts cleanup accepts a child table that further tables point at, because each batch checks that those tables have no row for it.
     *
     * @param string $operation the operation to archive
     * @param string $table     the operation's table, with its prefix
     * @param string $rows      the operation's table and conditions that a batch's copy reads
     *
     * @return ArchivePlan the copy of the batch's rows, and the child tables to copy with them
     */
    private function prepareArchive(string $operation, string $table, string $rows): array
    {
        $children = [];

        if (!array_key_exists($operation, $this->update) && self::IP_ADDRESSES !== $operation) {
            $isGuarded = self::ANONYMOUS_CONTACTS === $operation;

            foreach ($this->findCascadeChildren($table, $isGuarded) as $child => $column) {
                $keysToChild = [];

                if ($isGuarded) {
                    foreach ($this->readForeignKeys($child) as $key) {
                        $keysToChild[] = ['table' => $key['child_table'], 'column' => $key['child_column'], 'referenced' => $key['referenced_column']];
                    }
                } elseif ([] !== $this->findCascadeChildren($child)) {
                    throw new \RuntimeException('Cannot archive '.$table.', because a delete there cascades from '.$child.' to further tables.');
                }

                $children[] = ['table' => $this->archiveTableName(substr($child, strlen($this->dbPrefix))), 'source' => $child, 'column' => $column, 'below' => $keysToChild];
            }
        }

        $archiveTable = $this->archiveTableName($operation);

        foreach ([...$children, ['table' => $archiveTable, 'source' => $table]] as $copy) {
            $this->createArchiveTable($copy['table'], $copy['source']);
        }

        return [
            'copy'     => 'INSERT INTO '.$archiveTable.' SELECT '.$table.'.* FROM '.$rows,
            'children' => $children,
        ];
    }

    /**
     * Creates the archive table of a table unless it exists, and rejects one whose columns no longer match.
     * It is made with CREATE TABLE ... SELECT, so it has the same columns as its source, without the keys of its source, and generated columns become plain ones.
     * The same statement defines an index on each column whose foreign key on the source points at ip_addresses, so the ip_addresses cleanup checks it quickly.
     * An archive table that already exists, even one another run created a moment before, keeps its indexes as they are.
     * Rows are copied by column position, so an archive table whose columns differ from its source in name, order, type, size, nullability,
     * character set or collation is rejected. Without strict SQL mode a narrower column would cut values with only a warning.
     *
     * @param string $archiveTable the archive table, with its prefix
     * @param string $sourceTable  the table it copies, with its prefix
     *
     * @return void
     */
    private function createArchiveTable(string $archiveTable, string $sourceTable): void
    {
        $indexDefinitions = array_map($this->archiveIndexDefinition(...), $this->addressColumnsOf($sourceTable));
        $indexClause      = [] === $indexDefinitions ? '' : ' ('.implode(', ', $indexDefinitions).')';

        $this->connection->executeQuery('CREATE TABLE IF NOT EXISTS '.$archiveTable.$indexClause.' SELECT * FROM '.$sourceTable.' LIMIT 0', [], []);

        if ($this->columnsOf($archiveTable) !== $this->columnsOf($sourceTable)) {
            throw new \RuntimeException('Cannot archive into '.$archiveTable.', because its columns no longer match '.$sourceTable.'. Rename or drop it, and the next run makes a new one.');
        }
    }

    /**
     * Lists the columns of a table whose foreign key points at ip_addresses.
     *
     * @param string $table the table, with its prefix
     *
     * @return list<string> the column names in sorted order
     */
    private function addressColumnsOf(string $table): array
    {
        return DatabaseValue::toTextList($this->connection->executeQuery(
            'SELECT DISTINCT k.COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE k WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME = :table AND k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :addresses ORDER BY k.COLUMN_NAME',
            ['table' => $table, 'addresses' => $this->dbPrefix.self::IP_ADDRESSES],
            ['table' => \PDO::PARAM_STR, 'addresses' => \PDO::PARAM_STR]
        )->fetchFirstColumn());
    }

    /**
     * Builds the definition of the index the ip_addresses cleanup needs on an archive table column that can hold an address ID.
     * The index is named after the column. A name above the 64 characters MySQL allows is cut and ends with a hash of the column,
     * so two columns with the same long beginning get two index names.
     *
     * @param string $column the column that can hold an address ID
     *
     * @return string the definition, for a CREATE TABLE or an ALTER TABLE ... ADD
     */
    private function archiveIndexDefinition(string $column): string
    {
        $indexName = self::IP_INDEX_PREFIX.$column;

        if (mb_strlen($indexName) > self::LONGEST_INDEX_NAME) {
            $hashSuffix = '_'.hash('crc32b', $column);
            $indexName  = mb_substr($indexName, 0, self::LONGEST_INDEX_NAME - strlen($hashSuffix)).$hashSuffix;
        }

        return 'INDEX '.$this->quotedName($indexName).' ('.$this->quotedName($column).')';
    }

    /**
     * Quotes a table, column or index name, so a reserved word or a special character in it is valid in a statement.
     *
     * @param string $name the name as the database gives it
     *
     * @return string the name in backticks
     */
    private function quotedName(string $name): string
    {
        return '`'.str_replace('`', '``', $name).'`';
    }

    /**
     * Builds the statement that adds the index the ip_addresses cleanup needs on an archive table column that can hold an address ID.
     *
     * @param string $archiveTable the archive table, with its prefix
     * @param string $column       the column that can hold an address ID
     *
     * @return string the statement
     */
    private function archiveIndexStatement(string $archiveTable, string $column): string
    {
        return 'ALTER TABLE '.$this->quotedName($archiveTable).' ADD '.$this->archiveIndexDefinition($column).', ALGORITHM=INPLACE, LOCK=NONE';
    }

    /**
     * Lists the child tables whose rows a delete on this table removes through a foreign key cascade, each with its column that points here.
     * Rejects a table that a delete would change through SET NULL or SET DEFAULT, because a copy of the deleted rows could not undo that,
     * unless $guarded says the rows to delete never have such child rows.
     * Rejects a cascade that does not come through one single-column key on the parent's id, because the copy finds the child rows by that key.
     *
     * @param string $table   the table rows are deleted from, with its prefix
     * @param bool   $guarded true when the conditions of the delete leave out every row that a SET NULL or SET DEFAULT child points at
     *
     * @return array<string, string> each child table, with its prefix, and its column that points here
     */
    private function findCascadeChildren(string $table, bool $guarded = false): array
    {
        $children = [];

        foreach ($this->readForeignKeys($table) as $key) {
            if (!$guarded && in_array($key['delete_rule'], ['SET NULL', 'SET DEFAULT'], true)) {
                throw new \RuntimeException('Cannot archive '.$table.', because a delete there changes '.$key['child_table'].' through '.$key['delete_rule'].'.');
            }

            if ('CASCADE' === $key['delete_rule']) {
                if ('id' !== $key['referenced_column'] || array_key_exists($key['child_table'], $children)) {
                    throw new \RuntimeException('Cannot archive '.$table.', because the cascade to '.$key['child_table'].' does not come through one key on its id.');
                }

                $children[$key['child_table']] = $key['child_column'];
            }
        }

        return $children;
    }

    /**
     * Reads every foreign key that points at a table of this database, one row per column, ordered by the table and column that point.
     * Rejects a key that comes from a table in another database, because a copy, a count or a check here could not reach it.
     * With $isCascadeOnly it keeps only the keys whose delete cascades, so a key from another database that does not cascade is left out before that check.
     *
     * @param string $table         the table pointed at, with its prefix
     * @param bool   $isCascadeOnly true to read only the keys whose delete cascades
     *
     * @return list<array{child_table: string, child_column: string, referenced_column: string, delete_rule: string}> each key's table and column, the column it points at, and what a delete does to it
     */
    private function readForeignKeys(string $table, bool $isCascadeOnly = false): array
    {
        $keys = $this->connection->executeQuery(
            'SELECT k.TABLE_NAME AS child_table, k.COLUMN_NAME AS child_column, k.REFERENCED_COLUMN_NAME AS referenced_column, r.DELETE_RULE AS delete_rule, k.CONSTRAINT_SCHEMA = DATABASE() AS same_schema FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :table ORDER BY k.TABLE_NAME, k.COLUMN_NAME',
            ['table' => $table],
            ['table' => \PDO::PARAM_STR]
        )->fetchAllAssociative();

        $foreignKeys = [];

        foreach ($keys as $key) {
            $deleteRule = DatabaseValue::toText($key['delete_rule']);

            if ($isCascadeOnly && 'CASCADE' !== $deleteRule) {
                continue;
            }

            if (1 !== DatabaseValue::toInt($key['same_schema'])) {
                throw new \RuntimeException('Cannot work on '.$table.', because '.DatabaseValue::toText($key['child_table']).' in another database points at it.');
            }

            $foreignKeys[] = [
                'child_table'       => DatabaseValue::toText($key['child_table']),
                'child_column'      => DatabaseValue::toText($key['child_column']),
                'referenced_column' => DatabaseValue::toText($key['referenced_column']),
                'delete_rule'       => $deleteRule,
            ];
        }

        return $foreignKeys;
    }

    /**
     * Returns each column's name, type with its size, nullability, character set and collation, in table order.
     *
     * @param string $table the table, with its prefix
     *
     * @return list<string>
     */
    private function columnsOf(string $table): array
    {
        return DatabaseValue::toTextList($this->connection->executeQuery(
            "SELECT CONCAT_WS(' ', COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, CHARACTER_SET_NAME, COLLATION_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table ORDER BY ORDINAL_POSITION",
            ['table' => $table],
            ['table' => \PDO::PARAM_STR]
        )->fetchFirstColumn());
    }

    /**
     * Locks, checks and writes one batch in a single transaction, and with the archive on copies it first.
     * It locks the rows of the batch's ID range that still match, in ID order. If more match than the row limit has left,
     * the range ends at the last row the limit allows, so a row that started to match after the select cannot take the run past it.
     * With the segment unlink on, it locks the variant and translation families of the batch's emails. If one of them has to stay whole,
     * it rolls back and writes the same range again without that family's emails. Otherwise it removes their segments before anything else is written.
     * The anonymous contacts cleanup runs each batch at READ COMMITTED, so it keeps locks only on the contacts it deletes, not on every contact its ID range scans.
     * It checks that no table whose foreign key to leads does not cascade points at a locked contact.
     * The contacts are locked first, so no such row can be added before the batch ends.
     * With the archive on it then locks and copies their child rows and copies the rows themselves.
     * For the anonymous contacts cleanup it first checks that no table points at the locked child rows, because the delete would change those rows without a copy.
     * Every row stays locked from its copy to the write, whatever the isolation level, so the archive holds the values that were removed.
     * If the write or a copy counts differently from the rows locked, the batch is rolled back.
     *
     * @param string                        $operation  the operation the batch belongs to
     * @param BatchStatements               $statements the statements of the operation
     * @param array{fromId: int, toId: int} $range      the first and last ID of the batch
     *
     * @return int how many rows were deleted or changed
     */
    private function writeBatch(string $operation, array $statements, array $range): int
    {
        $params   = $this->params[$operation] + $range;
        $types    = $this->types[$operation] + self::ID_RANGE_TYPES;
        $cascaded = [];

        if (self::ANONYMOUS_CONTACTS === $operation) {
            $this->connection->executeStatement(self::IP_ISOLATION);
        }

        $this->connection->beginTransaction();
        $familyKept = false;

        try {
            $matchingIds = DatabaseValue::toIntList($this->connection->executeQuery($statements['match'], $params, $types)->fetchFirstColumn());

            if (null !== $this->rowsLeft && count($matchingIds) > $this->rowsLeft) {
                $matchingIds    = array_slice($matchingIds, 0, $this->rowsLeft);
                $params['toId'] = $matchingIds[count($matchingIds) - 1];
            }

            $writtenRows = 0;

            if ([] !== $matchingIds && null !== $statements['emails']) {
                $familyKept = !$this->unlinkSegmentsOf($statements['emails'], $params, $types);
            }

            if ([] !== $matchingIds && !$familyKept) {
                $this->checkContactGuards($operation, $matchingIds);
                $batchRows   = $statements['table'].' WHERE '.$statements['table'].'.id IN (:batchIds)';
                $cascaded    = $this->archiveChildRows($statements['archive'], $matchingIds)
                    + $this->cascadeRowCountsOf($statements['cascades'], $statements['table'], $batchRows, ['batchIds' => $matchingIds], ['batchIds' => ArrayParameterType::INTEGER]);

                $this->recordCleanedEmails($statements, $matchingIds);
                $writtenRows = $this->writeRows($statements, $params, $types, count($matchingIds));
            }

            if (!$familyKept) {
                $this->connection->commit();
            }
        } catch (\Throwable $throwable) {
            $this->connection->rollBack();
            throw $throwable;
        }

        if ($familyKept) {
            $this->connection->rollBack();

            return $this->writeBatch($operation, $statements, $range);
        }

        $this->recordCascades($operation, $cascaded);

        return $writtenRows;
    }

    /**
     * Checks, for the anonymous contacts cleanup, that no table whose foreign key to leads does not cascade points at a contact of the batch.
     *
     * @param string              $operation the operation the batch belongs to
     * @param non-empty-list<int> $batchIds  the IDs of the batch's locked rows
     *
     * @return void
     */
    private function checkContactGuards(string $operation, array $batchIds): void
    {
        foreach (self::ANONYMOUS_CONTACTS === $operation ? $this->contactGuards : [] as $guard) {
            $foundRows = DatabaseValue::toInt($this->connection->executeQuery(
                'SELECT COUNT(*) FROM '.$guard['table'].' WHERE '.$guard['column'].' IN (:batchIds)',
                ['batchIds' => $batchIds],
                ['batchIds' => ArrayParameterType::INTEGER]
            )->fetchOne());

            if (0 !== $foundRows) {
                throw new \RuntimeException('Contact check failed on '.$guard['table'].': '.$foundRows.' rows point at contacts of the batch. The batch was rolled back.');
            }
        }
    }

    /**
     * Locks and copies, with the archive on, the child rows that the cascade of the batch's delete removes,
     * after checking that no further table points at them.
     *
     * @param ArchivePlan|null    $archive  the archive statements, or null when the archive is off
     * @param non-empty-list<int> $batchIds the IDs of the batch's locked rows
     *
     * @return array<string, int> the rows copied from each child table, by table with its prefix
     */
    private function archiveChildRows(?array $archive, array $batchIds): array
    {
        $batchTypes = ['batchIds' => ArrayParameterType::INTEGER];
        $cascaded   = [];

        foreach (null === $archive ? [] : $archive['children'] as $child) {
            $lockedRows = DatabaseValue::toInt($this->connection->executeQuery(
                'SELECT COUNT(*) FROM '.$child['source'].' WHERE '.$child['column'].' IN (:batchIds) FOR UPDATE',
                ['batchIds' => $batchIds],
                $batchTypes
            )->fetchOne());

            foreach ($child['below'] as $below) {
                $foundRows = DatabaseValue::toInt($this->connection->executeQuery(
                    'SELECT COUNT(*) FROM '.$below['table'].' WHERE '.$below['column'].' IN (SELECT '.$below['referenced'].' FROM '.$child['source'].' WHERE '.$child['column'].' IN (:batchIds))',
                    ['batchIds' => $batchIds],
                    $batchTypes
                )->fetchOne());

                if (0 !== $foundRows) {
                    throw new \RuntimeException('Archive check failed on '.$below['table'].': '.$foundRows.' rows point at '.$child['source'].' rows of the batch and would change without a copy. The batch was rolled back.');
                }
            }

            $copiedRows = $this->copyRows($child['table'], $child['source'], $child['column'], $batchIds);

            if ($copiedRows !== $lockedRows) {
                throw new \RuntimeException('Archive check failed on '.$child['source'].': '.$copiedRows.' rows copied, '.$lockedRows.' expected. The batch was rolled back.');
            }

            $cascaded[$child['source']] = $copiedRows;
        }

        return $cascaded;
    }

    /**
     * Copies the batch's rows with the archive on, then deletes or changes them, and checks both counts against the rows locked.
     *
     * @param BatchStatements                           $statements the statements of the operation
     * @param array<string, int|list<int>|list<string>> $params     the batch's parameters
     * @param array<string, int>                        $types      the batch's parameter types
     * @param int                                       $expected   how many rows the batch locked
     *
     * @return int how many rows were deleted or changed
     */
    private function writeRows(array $statements, array $params, array $types, int $expected): int
    {
        $archive     = $statements['archive'];
        $copiedRows  = null === $archive ? null : $this->connection->executeQuery($archive['copy'], $params, $types)->rowCount();
        $writtenRows = $this->connection->executeQuery($statements['write'], $params, $types)->rowCount();

        if (null !== $copiedRows && ($copiedRows !== $expected || $writtenRows !== $copiedRows)) {
            throw new \RuntimeException('Archive check failed on '.$statements['table'].': '.$copiedRows.' rows copied, '.$writtenRows.' written, '.$expected.' expected. The batch was rolled back.');
        }

        if ($writtenRows !== $expected) {
            throw new \RuntimeException('Batch check failed on '.$statements['table'].': '.$writtenRows.' rows written, '.$expected.' expected. The batch was rolled back.');
        }

        return $writtenRows;
    }

    /**
     * Lists every table that a delete on this table reaches through foreign key cascades, at every level, each table once per cascading key that reaches it.
     * Each entry follows the entry of its parent, and a table already on the way down to it is left out, so a loop of keys ends.
     *
     * @param string $table the table rows are deleted from, with its prefix
     *
     * @return list<CascadeChild> each table as named in the database, its column, the parent column it points at, and its parent's place in the list, or -1 for $table
     */
    private function cascadeChildrenOf(string $table): array
    {
        $children = [];
        $this->addCascadeChildren($table, -1, [$table], $children);

        return $children;
    }

    /**
     * Adds to the list each table whose rows a delete on this table removes through a cascading key, followed by the tables below it.
     *
     * @param string             $table    the table rows are deleted from, as named in the database
     * @param int                $parent   the place of $table in the list, or -1 for the table of the operation
     * @param list<string>       $path     the tables from the operation's table down to $table
     * @param list<CascadeChild> $children the list so far
     *
     * @return void
     */
    private function addCascadeChildren(string $table, int $parent, array $path, array &$children): void
    {
        foreach ($this->readForeignKeys($table, true) as $key) {
            if (in_array($key['child_table'], $path, true)) {
                continue;
            }

            $children[] = ['table' => $key['child_table'], 'column' => $key['child_column'], 'referenced' => $key['referenced_column'], 'parent' => $parent];
            $this->addCascadeChildren($key['child_table'], count($children) - 1, [...$path, $key['child_table']], $children);
        }
    }

    /**
     * Counts, before a delete, the rows its cascades remove from each table they reach: the rows that point at the deleted rows, then the rows that point at those, level by level.
     * A table below rows that no row points at is not counted, because nothing reaches it.
     *
     * @param list<CascadeChild>                        $children the tables the cascades reach, from cascadeChildrenOf()
     * @param string                                    $table    the table rows are deleted from, with its prefix
     * @param string                                    $rows     the table and the conditions of the rows the delete removes
     * @param array<string, int|list<int>|list<string>> $params   the parameters of $rows
     * @param array<string, int>                        $types    the types of $params
     *
     * @return array<string, int> the rows each table loses, by table as named in the database
     */
    private function cascadeRowCountsOf(array $children, string $table, string $rows, array $params, array $types): array
    {
        $reachedRows = [-1 => ['table' => $table, 'rows' => $rows]];
        $cascaded    = [];

        foreach ($children as $place => $child) {
            $parent = $reachedRows[$child['parent']] ?? null;

            if (null === $parent) {
                continue;
            }

            $childRows = $child['table'].' WHERE '.$child['table'].'.'.$child['column'].' IN (SELECT '.$parent['table'].'.'.$child['referenced'].' FROM '.$parent['rows'].')';
            $count     = DatabaseValue::toInt($this->connection->executeQuery('SELECT COUNT(*) FROM '.$childRows, $params, $types)->fetchOne());

            if ($count > 0) {
                $reachedRows[$place]       = ['table' => $child['table'], 'rows' => $childRows];
                $cascaded[$child['table']] = ($cascaded[$child['table']] ?? 0) + $count;
            }
        }

        return $cascaded;
    }

    /**
     * Adds each table whose rows a committed batch's cascade removed to the run's cascaded tables, and, for the anonymous contacts cleanup, its rows to the run's cascade counts.
     *
     * @param string             $operation the operation the batch belongs to
     * @param array<string, int> $cascaded  the rows copied or counted in each table, by table as named in the database
     *
     * @return void
     */
    private function recordCascades(string $operation, array $cascaded): void
    {
        foreach ($cascaded as $table => $rows) {
            if ($rows < 1) {
                continue;
            }

            if (!in_array($table, $this->cascadedTables, true)) {
                $this->cascadedTables[] = $table;
            }

            if (self::ANONYMOUS_CONTACTS === $operation) {
                $name                     = $this->unprefixedNameOf($table);
                $this->cascadeRows[$name] = ($this->cascadeRows[$name] ?? 0) + $rows;
            }
        }
    }

    /**
     * Records the emails of a batch's locked email_stats rows, in chunks of RECORD_CHUNK IDs.
     *
     * @param BatchStatements     $statements the statements of the operation
     * @param non-empty-list<int> $batchIds   the IDs of the batch's locked rows
     *
     * @return void
     */
    private function recordCleanedEmails(array $statements, array $batchIds): void
    {
        if (null === $statements['record']) {
            return;
        }

        foreach (array_chunk($batchIds, self::RECORD_CHUNK) as $chunk) {
            $this->connection->executeStatement($statements['record'], ['batchIds' => $chunk], ['batchIds' => ArrayParameterType::INTEGER]);
        }
    }

    /**
     * Builds the statement that records the emails of the email_stats rows a write is about to delete, so the reopen guard knows their rows went.
     * It runs in the write's transaction, before the delete, and keeps the date an email was first recorded.
     *
     * @param string $rows  the rows about to be deleted, as a FROM clause with its WHERE
     * @param string $table the email_stats table, with its prefix
     *
     * @return string the statement
     */
    private function cleanedEmailsInsert(string $rows, string $table): string
    {
        return 'INSERT IGNORE INTO '.$this->dbPrefix.CleanedEmail::TABLE.' (email_id, date_added) SELECT DISTINCT '.$table.'.email_id, UTC_TIMESTAMP() FROM '.$rows.' AND '.$table.'.email_id IS NOT NULL';
    }

    /**
     * Returns a table's name without the prefix, or its whole name when it does not start with the prefix.
     *
     * @param string $table the table as named in the database
     *
     * @return string the name without the prefix
     */
    private function unprefixedNameOf(string $table): string
    {
        return str_starts_with($table, $this->dbPrefix) ? substr($table, strlen($this->dbPrefix)) : $table;
    }

    /**
     * Copies the rows of a table whose column holds one of these IDs to its archive table.
     *
     * @param string    $archiveTable the archive table, with its prefix
     * @param string    $sourceTable  the table to copy from, with its prefix
     * @param string    $column       the column that holds the IDs
     * @param list<int> $ids          the IDs to copy the rows of
     *
     * @return int how many rows were copied
     */
    private function copyRows(string $archiveTable, string $sourceTable, string $column, array $ids): int
    {
        return $this->connection->executeQuery(
            'INSERT INTO '.$archiveTable.' SELECT * FROM '.$sourceTable.' WHERE '.$column.' IN (:batchIds)',
            ['batchIds' => $ids],
            ['batchIds' => ArrayParameterType::INTEGER]
        )->rowCount();
    }

    /**
     * Names the archive table of a table or an operation.
     *
     * @param string $name the table or the operation, without the prefix
     *
     * @return string the archive table, with its prefix
     */
    private function archiveTableName(string $name): string
    {
        return $this->dbPrefix.self::ARCHIVE_PREFIX.$name;
    }

    /**
     * Adds the conditions of the anonymous contacts cleanup that come from the database.
     * Every unique identifier field, email included, must be empty, so a contact that has any value that could identify it stays, even one of only spaces.
     * No table whose foreign key to leads does not cascade may point at the contact, so a contact with a page hit, a send or a form submission stays.
     * Those tables are kept, so each batch can check them again.
     * Rejects an identifier field with no column in leads, and a foreign key that does not come through one column on the contact's id.
     * Rejects a foreign key from leads to itself, because MySQL cannot delete from a table that the same statement reads.
     * Reads the foreign keys of every table the contact cascade reaches, so a key there from another database or from leads stops the run as well.
     *
     * @return void
     */
    private function prepareAnonymousContacts(): void
    {
        $table   = $this->dbPrefix.self::ANONYMOUS_CONTACTS;
        $column  = self::PREFIX.self::ANONYMOUS_CONTACTS.'.';
        $columns = $this->connection->executeQuery(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table',
            ['table' => $table],
            ['table' => \PDO::PARAM_STR]
        )->fetchFirstColumn();
        $fields = $this->connection->executeQuery(
            'SELECT alias FROM '.$this->dbPrefix."lead_fields WHERE object = 'lead' AND is_unique_identifer = 1",
            [],
            []
        )->fetchFirstColumn();

        foreach (array_unique(['email', ...DatabaseValue::toTextList($fields)]) as $field) {
            if (1 !== preg_match(self::IP_PLAIN_NAME, $field) || !in_array($field, $columns, true)) {
                throw new \RuntimeException('Cannot tell anonymous contacts apart, because the identifier field '.$field.' has no column in '.$table.'.');
            }

            $this->queriesTemplate[self::ANONYMOUS_CONTACTS] .= ' AND ('.$column.$field.' IS NULL OR OCTET_LENGTH(CAST('.$column.$field.' AS CHAR)) = 0)';
        }

        $cascades = [];

        foreach ($this->readForeignKeys($table) as $key) {
            if ($table === $key['child_table']) {
                throw new \RuntimeException('Cannot delete anonymous contacts, because '.$table.' points at itself through '.$key['child_column'].'.');
            }

            if ('CASCADE' === $key['delete_rule']) {
                $cascades[] = $key['child_table'];

                continue;
            }

            if ('id' !== $key['referenced_column']) {
                throw new \RuntimeException('Cannot delete anonymous contacts, because '.$key['child_table'].' points at '.$table.' through '.$key['referenced_column'].', not its id.');
            }

            $this->contactGuards[] = ['table' => $key['child_table'], 'column' => $key['child_column']];
            $this->queriesTemplate[self::ANONYMOUS_CONTACTS] .= ' AND NOT EXISTS (SELECT 1 FROM '.$key['child_table'].' WHERE '.$key['child_table'].'.'.$key['child_column'].' = '.$column.'id)';
        }

        $seen = [$table => true];

        foreach ($cascades as $child) {
            $this->readCascadeKeys($child, $seen);
        }
    }

    /**
     * Reads the foreign keys of a table that the contact cascade reaches, then of every table its own cascade reaches, each table once.
     * A key from another database stops the run there, before anything is written, because the cascade would change rows this run cannot see.
     * A key from leads stops it too, because the delete would then remove, change or stop on contacts that are not anonymous.
     *
     * @param string              $table the table the cascade reaches, with its prefix
     * @param array<string, bool> $seen  the tables already read, each with its prefix
     *
     * @return void
     */
    private function readCascadeKeys(string $table, array &$seen): void
    {
        if (isset($seen[$table])) {
            return;
        }

        $seen[$table] = true;
        $contacts     = $this->dbPrefix.self::ANONYMOUS_CONTACTS;

        foreach ($this->readForeignKeys($table) as $key) {
            if ($contacts === $key['child_table']) {
                throw new \RuntimeException('Cannot delete anonymous contacts, because '.$contacts.' points at '.$table.', which the contact cascade reaches, through '.$key['child_column'].'.');
            }

            if ('CASCADE' === $key['delete_rule']) {
                $this->readCascadeKeys($key['child_table'], $seen);
            }
        }
    }

    /**
     * Counts, on a dry run, the rows that the cascade would remove with the anonymous contacts, for each child table that has some.
     * It also counts, for each table one level further down, the rows that point at those child rows, each row once.
     * A run with the archive stops on such a row, and a run without it removes or changes it, or stops where its key blocks the delete.
     *
     * @return void
     */
    private function countContactCascades(): void
    {
        $contacts   = 'SELECT '.$this->dbPrefix.self::ANONYMOUS_CONTACTS.'.id FROM '.str_replace(self::PREFIX, $this->dbPrefix, $this->queriesTemplate[self::ANONYMOUS_CONTACTS]);
        $conditions = [];

        foreach ($this->findCascadeChildren($this->dbPrefix.self::ANONYMOUS_CONTACTS, true) as $child => $childColumn) {
            $childRows = $child.' WHERE '.$child.'.'.$childColumn.' IN ('.$contacts.')';
            $rows      = DatabaseValue::toInt($this->connection->executeQuery(
                'SELECT COUNT(*) FROM '.$childRows,
                $this->params[self::ANONYMOUS_CONTACTS],
                $this->types[self::ANONYMOUS_CONTACTS]
            )->fetchOne());

            if ($rows > 0) {
                $this->cascadeRows[substr($child, strlen($this->dbPrefix))] = $rows;
            }

            foreach ($this->readForeignKeys($child) as $key) {
                $conditions[$key['child_table']][] = $key['child_table'].'.'.$key['child_column'].' IN (SELECT '.$child.'.'.$key['referenced_column'].' FROM '.$childRows.')';
            }
        }

        foreach ($conditions as $below => $pointers) {
            $rows = DatabaseValue::toInt($this->connection->executeQuery(
                'SELECT COUNT(*) FROM '.$below.' WHERE '.implode(' OR ', $pointers),
                $this->params[self::ANONYMOUS_CONTACTS],
                $this->types[self::ANONYMOUS_CONTACTS]
            )->fetchOne());

            if ($rows > 0) {
                $this->belowRows[substr($below, strlen($this->dbPrefix))] = $rows;
            }
        }
    }

    /**
     * Gets the email_stats cleanup ready to remove segments. It adds the condition that keeps the rows of the closed emails whose family has to stay whole,
     * which starts with only the ID 0, as no email has it, and grows as the batches find such families.
     * Outside a dry run it also creates the archive table for the removed segment links, and rejects one whose columns no longer match.
     *
     * @param bool           $dryRun          true to only count, so no table is created
     * @param list<int>|null $excludeEmailIds the emails whose rows the run keeps, so their whole family keeps its rows and segments too
     *
     * @return void
     */
    private function prepareSegmentUnlink(bool $dryRun, ?array $excludeEmailIds): void
    {
        $this->protectedEmails = $excludeEmailIds ?? [];

        $this->queriesTemplate[self::EMAIL_STATS] .= ' AND ('.self::PREFIX.'email_stats.email_id IS NULL OR '.self::PREFIX.'email_stats.email_id NOT IN (:keptFamilyEmailIds))';
        $this->params[self::EMAIL_STATS]['keptFamilyEmailIds'] = [0];
        $this->types[self::EMAIL_STATS]['keptFamilyEmailIds']  = ArrayParameterType::INTEGER;

        if (!$dryRun) {
            $archiveTable = $this->archiveTableName(self::EMAIL_LIST_XREF);
            $source       = $this->dbPrefix.self::EMAIL_LIST_XREF;

            $this->connection->executeQuery('CREATE TABLE IF NOT EXISTS '.$archiveTable.' SELECT * FROM '.$source.' LIMIT 0', [], []);

            if ($this->columnsOf($archiveTable) !== $this->columnsOf($source)) {
                throw new \RuntimeException('Cannot keep the removed segment links in '.$archiveTable.', because its columns no longer match '.$source.'. Rename or drop it, and the next run makes a new one.');
            }
        }
    }

    /**
     * Reads every email in the variant and translation family of an email, with whether each one is closed.
     * With $lock the rows are locked in share mode until the transaction ends, so no email of the family can be published, moved or added to it before then.
     *
     * @param int  $emailId the email to start from
     * @param bool $lock    true to lock the rows it reads
     *
     * @return array<int, bool> each family member's ID, with true when it is closed
     */
    private function readFamily(int $emailId, bool $lock): array
    {
        $members = [];
        $queried = [];
        $next    = [$emailId];

        while ([] !== $next) {
            foreach ($next as $id) {
                $queried[$id] = true;
            }

            $rows = $this->connection->executeQuery(
                'SELECT id, variant_parent_id, translation_parent_id, (is_published = 0 OR publish_down < DATE_SUB(NOW(),INTERVAL :daysOld DAY)) AS closed FROM '.$this->dbPrefix.'emails WHERE id IN (:ids) OR variant_parent_id IN (:variantParents) OR translation_parent_id IN (:translationParents)'.($lock ? ' LOCK IN SHARE MODE' : ''),
                ['ids' => $next, 'variantParents' => $next, 'translationParents' => $next, 'daysOld' => $this->params[self::EMAIL_STATS]['daysOld']],
                ['ids' => ArrayParameterType::INTEGER, 'variantParents' => ArrayParameterType::INTEGER, 'translationParents' => ArrayParameterType::INTEGER, 'daysOld' => \PDO::PARAM_INT]
            )->fetchAllAssociative();

            $found = [];

            foreach ($rows as $row) {
                $id           = DatabaseValue::toInt($row['id']);
                $members[$id] = 1 === DatabaseValue::toNullableInt($row['closed']);

                foreach ([$id, DatabaseValue::toNullableInt($row['variant_parent_id']), DatabaseValue::toNullableInt($row['translation_parent_id'])] as $relatedId) {
                    if (null !== $relatedId && !isset($queried[$relatedId])) {
                        $found[$relatedId] = true;
                    }
                }
            }

            $next = array_keys($found);
        }

        return $members;
    }

    /**
     * Tells whether a family keeps all its rows and segments, because one of its emails is still open or is in the excluded emails.
     *
     * @param array<int, bool> $family each family member's ID, with true when it is closed
     *
     * @return bool true when the family has to stay whole
     */
    private function mustStayWhole(array $family): bool
    {
        foreach ($family as $id => $closed) {
            if (!$closed || in_array($id, $this->protectedEmails, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sorts the emails of a set of rows into the families that keep their rows, whose closed emails are added to $this->keptEmails,
     * and the families that lose their segments.
     *
     * @param array<int, mixed> $emailIds the email ID of each row, where null stands for a deleted email
     * @param bool              $lock     true to lock the families it reads
     *
     * @return array{members: list<int>, kept: list<int>} the emails that lose their segments, and the closed emails newly kept for their family
     */
    private function sortFamilies(array $emailIds, bool $lock): array
    {
        $seen    = [];
        $members = [];
        $kept    = [];

        foreach ($emailIds as $rawEmailId) {
            $emailId = DatabaseValue::toNullableInt($rawEmailId);

            if (null === $emailId || isset($seen[$emailId])) {
                continue;
            }

            $family = $this->readFamily($emailId, $lock);
            $seen += $family;

            if (!$this->mustStayWhole($family)) {
                $members += $family;

                continue;
            }

            foreach ($family as $id => $closed) {
                if ($closed && !isset($this->keptEmails[$id])) {
                    $this->keptEmails[$id] = true;
                    $kept[]                = $id;
                }
            }
        }

        return ['members' => array_keys($members), 'kept' => $kept];
    }

    /**
     * Reads the segment links of these emails, one email ID per link.
     *
     * @param list<int> $emailIds the emails to read
     * @param bool      $lock     true to lock the links until the transaction ends
     *
     * @return list<int> the email ID of each link
     */
    private function readSegmentLinks(array $emailIds, bool $lock): array
    {
        if ([] === $emailIds) {
            return [];
        }

        return DatabaseValue::toIntList($this->connection->executeQuery(
            'SELECT email_id FROM '.$this->dbPrefix.self::EMAIL_LIST_XREF.' WHERE email_id IN (:emailIds)'.($lock ? ' FOR UPDATE' : ''),
            ['emailIds' => $emailIds],
            ['emailIds' => ArrayParameterType::INTEGER]
        )->fetchFirstColumn());
    }

    /**
     * Counts, on a dry run, the segment links the email_stats cleanup would remove and the emails they belong to,
     * and keeps the rows of the closed emails whose family has to stay whole, so the counts that follow leave them out.
     *
     * @return void
     */
    private function countSegmentLinks(): void
    {
        $emailIds = $this->connection->executeQuery(
            'SELECT DISTINCT '.$this->dbPrefix.'email_stats.email_id FROM '.str_replace([self::SET, self::PREFIX], ['', $this->dbPrefix], $this->queriesTemplate[self::EMAIL_STATS]),
            $this->params[self::EMAIL_STATS],
            $this->types[self::EMAIL_STATS]
        )->fetchFirstColumn();

        $families = $this->sortFamilies($emailIds, false);

        if ([] !== $this->keptEmails) {
            $this->params[self::EMAIL_STATS]['keptFamilyEmailIds'] = array_keys($this->keptEmails);
        }

        $links               = $this->readSegmentLinks($families['members'], false);
        $this->unlinkedLinks = count($links);

        foreach ($links as $emailId) {
            $this->unlinkedEmails[$emailId] = true;
        }
    }

    /**
     * Removes the segments of the emails whose email_stats this batch deletes, and of their variants and translations, in the batch's transaction.
     * The families are read with locks first. If one of them has to stay whole, nothing is removed, its closed emails join the kept emails,
     * and the caller rolls back and writes the batch again without them.
     * The links are locked and copied to the archive table before they are removed. If the copy or the delete counts differently from the links locked, the batch is rolled back.
     *
     * @param string                                    $emailsSql selects the email ID of each row the batch deletes
     * @param array<string, int|list<int>|list<string>> $params    the batch's parameters
     * @param array<string, int>                        $types     the batch's parameter types
     *
     * @return bool false when a family has to stay whole and the batch must be written again
     */
    private function unlinkSegmentsOf(string $emailsSql, array $params, array $types): bool
    {
        $families = $this->sortFamilies($this->connection->executeQuery($emailsSql, $params, $types)->fetchFirstColumn(), true);

        if ([] !== $families['kept']) {
            $this->params[self::EMAIL_STATS]['keptFamilyEmailIds'] = array_keys($this->keptEmails);

            return false;
        }

        $emailIds = $families['members'];
        $links    = $this->readSegmentLinks($emailIds, true);

        if ([] === $links) {
            return true;
        }

        $source     = $this->dbPrefix.self::EMAIL_LIST_XREF;
        $batch      = ['emailIds' => $emailIds];
        $batchTypes = ['emailIds' => ArrayParameterType::INTEGER];
        $copied     = $this->connection->executeQuery('INSERT INTO '.$this->archiveTableName(self::EMAIL_LIST_XREF).' SELECT * FROM '.$source.' WHERE email_id IN (:emailIds)', $batch, $batchTypes)->rowCount();
        $removed    = $this->connection->executeQuery('DELETE FROM '.$source.' WHERE email_id IN (:emailIds)', $batch, $batchTypes)->rowCount();

        if ($copied !== count($links) || $removed !== count($links)) {
            throw new \RuntimeException('Segment check failed on '.$source.': '.$copied.' links copied, '.$removed.' removed, '.count($links).' expected. The batch was rolled back.');
        }

        $this->unlinkedLinks += $removed;

        foreach ($links as $emailId) {
            $this->unlinkedEmails[$emailId] = true;
        }

        return true;
    }

    /**
     * Describes the segment links the email_stats cleanup removed, or would remove on a dry run, and the closed emails it kept for their family.
     *
     * @param bool $dryRun true when the run only counted
     *
     * @return string the sentences to add to the run's message, each starting with a space
     */
    private function segmentMessage(bool $dryRun): string
    {
        $message = ' '.$this->unlinkedLinks.' segment links of '.count($this->unlinkedEmails).' emails '.($dryRun ? 'would be removed.' : 'were removed first and kept in '.$this->archiveTableName(self::EMAIL_LIST_XREF).'.');

        if ([] !== $this->keptEmails) {
            $message .= ' '.count($this->keptEmails).' closed emails keep their email_stats, because a variant or translation of each is still open or excluded.';
        }

        return $message;
    }

    /**
     * Unserializes the filters of a segment, which Mautic stores as a serialized PHP array.
     *
     * @param int   $segmentId the segment the filters belong to
     * @param mixed $raw       the stored value of its filters column
     *
     * @return array<mixed> the filters, or none when the column holds null
     */
    private function filtersOf(int $segmentId, mixed $raw): array
    {
        if (null === $raw || 'N;' === $raw) {
            return [];
        }

        $filters = false;

        if (is_string($raw)) {
            set_error_handler(static fn (): bool => true);

            try {
                $filters = unserialize($raw, ['allowed_classes' => false]);
            } finally {
                restore_error_handler();
            }
        }

        if (!is_array($filters)) {
            throw new \UnexpectedValueException('The filters of segment '.$segmentId.' cannot be read.');
        }

        return $filters;
    }

    /**
     * Lists the filters of a segment one by one, with the filters that a custom operator filter holds in its properties in its place.
     * Rejects a filter that is not an array or has no field name, or an empty one, because what it reads cannot be known.
     *
     * @param int          $segmentId the segment the filters belong to
     * @param array<mixed> $filters   the filters as stored
     *
     * @return list<array<mixed>> the filters, each with a string field name
     */
    private function flatFilters(int $segmentId, array $filters): array
    {
        $flat = [];

        foreach ($filters as $filter) {
            if (is_array($filter) && self::SEGMENT_CUSTOM_OPERATOR === ($filter['operator'] ?? null) && is_array($filter['properties'] ?? null)) {
                array_push($flat, ...$this->flatFilters($segmentId, $filter['properties']));

                continue;
            }

            if (!is_array($filter) || !isset($filter['field']) || !is_string($filter['field']) || '' === trim($filter['field'])) {
                throw new \UnexpectedValueException('Segment '.$segmentId.' has a filter that cannot be read.');
            }

            $flat[] = $filter;
        }

        return $flat;
    }

    /**
     * Reads the email IDs that a filter names, from its properties and from the older filter key.
     * With the in and not in operators, a text value holds IDs separated by |, the way Mautic reads it.
     *
     * @param array<mixed> $filter one filter of a segment
     *
     * @return list<int>|null the IDs, or null when a value is not an email ID
     */
    private function emailIdsOf(array $filter): ?array
    {
        $ids   = [];
        $split = in_array($filter['operator'] ?? null, self::SEGMENT_LIST_OPERATORS, true);

        foreach ($this->filterValuesOf($filter) as $value) {
            foreach ($this->itemsOf($value, $split) as $item) {
                $id = $this->emailIdOf($item);

                if (false === $id) {
                    return null;
                }

                if (null !== $id) {
                    $ids[] = $id;
                }
            }
        }

        return $ids;
    }

    /**
     * Lists the items of one value of a filter. With the in and not in operators, a text value holds items separated by |.
     *
     * @param mixed $value the value
     * @param bool  $split true to split a text value on |
     *
     * @return array<mixed> the items
     */
    private function itemsOf(mixed $value, bool $split): array
    {
        if ($split && is_string($value)) {
            $value = explode('|', $value);
        }

        return is_array($value) ? $value : [$value];
    }

    /**
     * Reads one item of a filter's value as an email ID.
     *
     * @param mixed $item the item
     *
     * @return int|false|null the email ID, null for an empty item, false when the item is not an email ID
     */
    private function emailIdOf(mixed $item): int|false|null
    {
        if (null === $item || '' === $item) {
            return null;
        }

        if (is_string($item) && ctype_digit($item)) {
            $item = (int) $item;
        }

        return is_int($item) && $item >= 1 ? $item : false;
    }

    /**
     * Reads the two places a filter keeps its value: the filter key of its properties, and the older filter key.
     * Properties that are not an array hold no value, except an object, which stops the read as PHP would.
     *
     * @param array<mixed> $filter one filter of a segment
     *
     * @return array{mixed, mixed} the value in its properties, then the older value, each null when missing
     */
    private function filterValuesOf(array $filter): array
    {
        $properties = $filter['properties'] ?? null;

        if (is_object($properties)) {
            throw new \Error('Cannot use object of type '.$properties::class.' as array');
        }

        return [is_array($properties) ? ($properties['filter'] ?? null) : null, $filter['filter'] ?? null];
    }

    /**
     * Finds where the rows newer than the cutoff begin, by a binary search on the ID, so it reads about 30 rows whatever the size of the table.
     * Returns null when the search finds no newer row, or the table has no date column to go by.
     * The result only limits how far the select reads. The select and the write still check the conditions, so a row out of date order
     * can move the result, but a row newer than the cutoff is never removed, and an older one is at most left for a later run.
     *
     * @param string $operation the operation whose rows are searched
     * @param string $table     the operation's table, with its prefix
     *
     * @return int|null the first ID newer than the cutoff, or null when there is none to go by
     */
    private function findFirstNewerId(string $operation, string $table): ?int
    {
        if (!array_key_exists($operation, self::DATE_COLUMNS)) {
            return null;
        }

        $bounds = $this->connection->executeQuery('SELECT MIN(id), MAX(id) FROM '.$table, [], [])->fetchNumeric();

        if (false === $bounds) {
            return null;
        }

        [$low, $high] = $bounds;

        if (null === $high) {
            return null;
        }

        $low  = DatabaseValue::toInt($low);
        $high = DatabaseValue::toInt($high);

        while ($low < $high) {
            $middle = $low + (int) (($high - $low) / 2);

            if ($this->isNewerFromId($operation, $table, $middle)) {
                $high = $middle;
            } else {
                $low = $middle + 1;
            }
        }

        return $this->isNewerFromId($operation, $table, $low) ? $low : null;
    }

    /**
     * Tells whether the first row at or after this ID is newer than the cutoff.
     *
     * @param string $operation the operation whose rows are searched
     * @param string $table     the operation's table, with its prefix
     * @param int    $id        the ID to probe from
     *
     * @return bool true when that row is newer than the cutoff
     */
    private function isNewerFromId(string $operation, string $table, int $id): bool
    {
        return DatabaseValue::toFlag($this->connection->executeQuery(
            'SELECT '.self::DATE_COLUMNS[$operation].' >= DATE_SUB(NOW(),INTERVAL :daysOld DAY) FROM '.$table.' WHERE id >= :probeId ORDER BY id LIMIT 1',
            ['daysOld' => $this->params[$operation]['daysOld'], 'probeId' => $id],
            ['daysOld' => \PDO::PARAM_INT, 'probeId' => \PDO::PARAM_INT]
        )->fetchOne());
    }

    /**
     * Deletes the ip_addresses rows that no table uses in this run's slice, or counts them on a dry run.
     * Before the first batch it lowers the session's lock waits, and puts them back when the run ends or fails.
     *
     * @param bool            $isDryRun  true to count only
     * @param int             $batchSize the most rows one batch deletes, unused on a dry run
     * @param OutputInterface $output    prints the statements and one line per block when verbose
     *
     * @return int how many rows were deleted, or would be on a dry run
     */
    private function cleanIpAddresses(bool $isDryRun, int $batchSize, OutputInterface $output): int
    {
        if ($this->connection->isTransactionActive()) {
            throw new \LogicException('The ip_addresses cleanup cannot run inside an open transaction.');
        }

        $this->ipDeletedRows = 0;
        $this->ipCheckedId   = 0;

        $table        = $this->dbPrefix.self::IP_ADDRESSES;
        $copy         = $this->archive ? $this->prepareArchive(self::IP_ADDRESSES, $table, $table.' WHERE '.$table.'.id IN (:batchIds)')['copy'] : null;
        $addressUsers = $this->findAddressUsers($table, $isDryRun, $output);

        $unusedCondition = implode(' AND ', array_map(static function (string $user): string {
            [$userTable, $column] = explode('.', $user, 2);

            return 'NOT EXISTS (SELECT 1 FROM '.$userTable.' u WHERE u.'.$column.' = a.id)';
        }, $addressUsers['users']));

        $max    = $this->connection->executeQuery('SELECT MAX(id) FROM '.$table, [], [])->fetchOne();
        $upper  = null === $max ? 0 : DatabaseValue::toInt($max) - self::IP_KEEP_NEWEST;
        $ranges = $this->ipRanges($upper);

        $scan = [
            'select'     => 'SELECT a.id FROM '.$table.' a WHERE a.id > :lastId AND a.id <= :toId AND '.$unusedCondition.' ORDER BY a.id LIMIT ',
            'count'      => 'SELECT COUNT(*) FROM '.$table.' a WHERE a.id > :lastId AND a.id <= :toId AND '.$unusedCondition,
            'batchSize'  => $batchSize,
            'statements' => [
                'table'  => $table,
                'lock'   => 'SELECT id FROM '.$table.' WHERE id IN (:batchIds) ORDER BY id FOR UPDATE SKIP LOCKED',
                'check'  => 'SELECT a.id FROM '.$table.' a WHERE a.id IN (:batchIds) AND '.$unusedCondition.' ORDER BY a.id',
                'copy'   => $copy,
                'delete' => 'DELETE LOW_PRIORITY FROM '.$table.' WHERE '.$table.'.id IN (:batchIds)',
            ],
            'found'      => $addressUsers,
        ];

        $this->printIpPlan($upper, $isDryRun, $scan, $output);

        [$total, $keptRows, $lastReachedId] = $this->scanIpRanges($ranges, $scan, $isDryRun, $output);

        $this->ipMessage = $this->ipRunMessage($upper, $ranges, $lastReachedId, $keptRows, $isDryRun);

        return $total;
    }

    /**
     * Prints, when verbose, the IDs the ip_addresses cleanup checks and the statements it runs.
     *
     * @param int             $upper  the highest ID to check
     * @param bool            $dryRun true when the run only counts
     * @param IpScan          $scan   the statements of the run
     * @param OutputInterface $output prints the plan
     *
     * @return void
     */
    private function printIpPlan(int $upper, bool $dryRun, array $scan, OutputInterface $output): void
    {
        if (!$output->isVerbose()) {
            return;
        }

        if ($upper >= 1) {
            $output->writeln('Checking ip_addresses IDs up to '.$upper.', slice '.$this->ipSlice.' of '.$this->ipSlices.', in blocks of '.self::IP_SLICE_BLOCK.'. The newest '.self::IP_KEEP_NEWEST.' IDs are left out.');
        }

        $statements = $scan['statements'];
        $printed    = $dryRun ? [$scan['count']] : array_filter([$scan['select'].$scan['batchSize'], self::IP_ISOLATION, $statements['lock'], $statements['check'], $statements['copy'], $statements['delete']]);

        foreach ($printed as $sql) {
            $output->writeln($sql);
        }
    }

    /**
     * Checks every range of the run's slice until the row limit is reached, and puts back the lock waits it lowered, also when a batch fails.
     * When a batch or a read fails, it logs how far the run got before it throws that error on.
     *
     * @param list<array{0: int, 1: int}> $ranges the first and last ID of each range, in ID order
     * @param IpScan                      $scan   the statements of the run
     * @param bool                        $dryRun true to count only
     * @param OutputInterface             $output prints one line per range when verbose
     *
     * @return array{0: int, 1: int, 2: int} the rows deleted or counted, the rows kept for a later run, and the last ID reached
     */
    private function scanIpRanges(array $ranges, array $scan, bool $dryRun, OutputInterface $output): array
    {
        $total   = 0;
        $kept    = 0;
        $reached = 0;
        $saved   = null;

        try {
            foreach ($ranges as [$from, $to]) {
                if (0 === $this->rowsLeft) {
                    break;
                }

                [$rangeTotal, $rangeKept, $lastId] = $this->scanIpRange($from, $to, $scan, $dryRun, $saved, $output);
                $this->printIpRange($from, $lastId, $rangeTotal, $rangeKept, $dryRun, $output);

                $total += $rangeTotal;
                $kept += $rangeKept;
                $reached = $lastId;
            }
        } catch (\Throwable $throwable) {
            $this->logger->error('The ip_addresses cleanup stopped after deleting '.$this->ipDeletedRows.' rows, with slice '.$this->ipSlice.' of '.$this->ipSlices.' checked up to ID '.$this->ipCheckedId.': '.$throwable->getMessage());
            $this->restoreIpLockWaitsAfterRun($saved, $output);

            throw $throwable;
        }

        $this->restoreIpLockWaitsAfterRun($saved, $output);

        return [$total, $kept, $reached];
    }

    /**
     * Puts back the lock waits when the run lowered them, and logs a warning when that fails instead of throwing, so it never turns a finished run into a failed one or hides the error of a failed batch.
     *
     * @param array{0: int, 1: int}|null $saved  the lock waits to put back, or null when the run did not lower them
     * @param OutputInterface            $output prints the statement when verbose
     *
     * @return void
     */
    private function restoreIpLockWaitsAfterRun(?array $saved, OutputInterface $output): void
    {
        if (null === $saved) {
            return;
        }

        try {
            $this->restoreIpLockWaits($saved, $output);
        } catch (\Throwable $throwable) {
            $this->logger->warning('The lock waits of this session could not be put back after the ip_addresses cleanup: '.$throwable->getMessage());
        }
    }

    /**
     * Checks the windows of one range, counting their unused rows on a dry run and deleting them otherwise.
     *
     * @param int                        $from   the first ID of the range
     * @param int                        $to     the last ID of the range
     * @param IpScan                     $scan   the statements of the run
     * @param bool                       $dryRun true to count only
     * @param array{0: int, 1: int}|null $saved  the lock waits before the run lowered them, or null until it does
     * @param OutputInterface            $output prints the lowered lock waits when verbose
     *
     * @return array{0: int, 1: int, 2: int} the rows deleted or counted, the rows kept for a later run, and the last ID reached
     */
    private function scanIpRange(int $from, int $to, array $scan, bool $dryRun, ?array &$saved, OutputInterface $output): array
    {
        $rangeTotal = 0;
        $rangeKept  = 0;
        $lastId     = $from - 1;

        while ($lastId < $to && 0 !== $this->rowsLeft) {
            $window = ['lastId' => $lastId, 'toId' => min($lastId + self::IP_SCAN_SPAN, $to)];

            if ($dryRun) {
                $rangeTotal += DatabaseValue::toInt($this->connection->executeQuery($scan['count'], $window, self::IP_WINDOW_TYPES)->fetchOne());
                $lastId = $window['toId'];

                continue;
            }

            [$written, $kept, $lastId] = $this->writeIpWindow($window, $scan, $saved, $output);
            $rangeTotal += $written;
            $rangeKept += $kept;
        }

        return [$rangeTotal, $rangeKept, $lastId];
    }

    /**
     * Deletes the unused rows of one window in batches, and lowers the lock waits before the first batch of the run.
     *
     * @param array{lastId: int, toId: int} $window the ID after which the window starts, and its last ID
     * @param IpScan                        $scan   the statements of the run
     * @param array{0: int, 1: int}|null    $saved  the lock waits before the run lowered them, or null until it does
     * @param OutputInterface               $output prints the lowered lock waits when verbose
     *
     * @return array{0: int, 1: int, 2: int} the rows deleted, the rows kept for a later run, and the last ID reached
     */
    private function writeIpWindow(array $window, array $scan, ?array &$saved, OutputInterface $output): array
    {
        $written = 0;
        $kept    = 0;

        do {
            $limit = null === $this->rowsLeft ? $scan['batchSize'] : min($scan['batchSize'], $this->rowsLeft);
            $ids   = $this->readUnusedIpIds($scan['select'].$limit, $window);

            if ([] !== $ids) {
                $saved ??= $this->limitIpLockWaits($output);
                $batchWritten = $this->writeIpBatch($scan['statements'], $ids, $scan['found']);
                $written += $batchWritten;
                $kept += count($ids) - $batchWritten;
                $this->ipDeletedRows += $batchWritten;

                if (null !== $this->rowsLeft) {
                    $this->rowsLeft = max(0, $this->rowsLeft - $batchWritten);
                }
            }

            $window['lastId']  = [] !== $ids && count($ids) === $limit ? $ids[count($ids) - 1] : $window['toId'];
            $this->ipCheckedId = $window['lastId'];
        } while ($window['lastId'] < $window['toId'] && 0 !== $this->rowsLeft);

        return [$written, $kept, $window['lastId']];
    }

    /**
     * Reads the IDs of the next unused addresses of a window, and reads them once more when a lock wait timed out, as a batch tries once more.
     * The run has lowered the lock waits to IP_LOCK_WAIT_TIMEOUT seconds after its first batch, so a read that waits on a metadata lock gives up after that time.
     *
     * @param string                        $sql    the select of the window, with its row limit
     * @param array{lastId: int, toId: int} $window the ID after which the window starts, and its last ID
     *
     * @return list<int> the IDs found, in ID order
     */
    private function readUnusedIpIds(string $sql, array $window): array
    {
        try {
            return DatabaseValue::toIntList($this->connection->executeQuery($sql, $window, self::IP_WINDOW_TYPES)->fetchFirstColumn());
        } catch (RetryableException $exception) {
            $this->logger->warning('The ip_addresses read after ID '.$window['lastId'].' waited too long for a lock and runs once more: '.$exception->getMessage());

            return DatabaseValue::toIntList($this->connection->executeQuery($sql, $window, self::IP_WINDOW_TYPES)->fetchFirstColumn());
        }
    }

    /**
     * Prints, when verbose, what one range of the run's slice found.
     *
     * @param int             $from       the first ID of the range
     * @param int             $lastId     the last ID the range reached
     * @param int             $rangeTotal the rows deleted or counted
     * @param int             $rangeKept  the rows kept for a later run
     * @param bool            $dryRun     true when the run only counts
     * @param OutputInterface $output     prints the line
     *
     * @return void
     */
    private function printIpRange(int $from, int $lastId, int $rangeTotal, int $rangeKept, bool $dryRun, OutputInterface $output): void
    {
        if ($output->isVerbose()) {
            $output->writeln('IDs '.$from.' to '.$lastId.': '.($dryRun ? $rangeTotal.' would be deleted.' : $rangeTotal.' deleted, '.$rangeKept.' kept for a later run.'));
        }
    }

    /**
     * Describes which IDs the ip_addresses cleanup checked, and the rows it kept for a later run.
     *
     * @param int                         $upper   the highest ID to check
     * @param list<array{0: int, 1: int}> $ranges  the first and last ID of each range, in ID order
     * @param int                         $reached the last ID the run reached
     * @param int                         $kept    the rows kept for a later run
     * @param bool                        $dryRun  true when the run only counted
     *
     * @return string the sentences to add to the run's message, each starting with a space
     */
    private function ipRunMessage(int $upper, array $ranges, int $reached, int $kept, bool $dryRun): string
    {
        if ($upper < 1) {
            $message = ' The ip_addresses cleanup checked no IDs, because none is older than the newest '.self::IP_KEEP_NEWEST.'.';
        } elseif ([] !== $ranges && $reached < $ranges[array_key_last($ranges)][1]) {
            $message = ' The ip_addresses cleanup stopped at ID '.$reached.', before it checked '.(1 === $this->ipSlices ? 'every ID' : 'all of slice '.$this->ipSlice.' of '.$this->ipSlices.' of the IDs').' up to '.$upper.'.';
        } elseif (1 === $this->ipSlices) {
            $message = ' The ip_addresses cleanup checked every ID up to '.$upper.' and left out the newest '.self::IP_KEEP_NEWEST.' IDs.';
        } else {
            $message = ' The ip_addresses cleanup checked slice '.$this->ipSlice.' of '.$this->ipSlices.' of the IDs up to '.$upper.' and left out the newest '.self::IP_KEEP_NEWEST.' IDs.';
        }

        if (!$dryRun && $kept > 0) {
            $message .= ' '.$kept.' ip_addresses rows were in use or locked when their batch ran, so they were kept for a later run.';
        }

        return $message;
    }

    /**
     * Finds every table column that can hold an ip_addresses ID, and checks that each archive table column has an index.
     * A user is a table with a foreign key to ip_addresses, or a housekeeping_archive_ table, whose rows come only from tables with such a key.
     * Any other table with the same column stops the run, because a row added there takes no lock on its address and so does not wait for the delete.
     *
     * @param string          $table    the ip_addresses table with its prefix
     * @param bool            $isDryRun true when the run only counts
     * @param OutputInterface $output   prints the users when verbose, and the missing archive indexes on a dry run
     *
     * @return AddressUsers the keys and the users as table.column in sorted order, and the key column names
     */
    private function findAddressUsers(string $table, bool $isDryRun, OutputInterface $output): array
    {
        $addressKeys = $this->readAddressKeys($table);
        $users       = $this->listAddressColumns($addressKeys['columns']);
        $keyUsers    = array_flip($addressKeys['keys']);
        $archives    = [];

        foreach ($users as $user) {
            foreach (explode('.', $user, 2) as $name) {
                if (1 !== preg_match(self::IP_PLAIN_NAME, $name)) {
                    throw new \RuntimeException('Cannot clean '.$table.', because '.$name.' is not a plain table or column name.');
                }
            }

            if (isset($keyUsers[$user])) {
                continue;
            }

            if (!str_starts_with($user, $this->dbPrefix.self::ARCHIVE_PREFIX)) {
                throw new \RuntimeException('Cannot clean '.$table.', because '.$user.' can hold an address ID but has no foreign key to it, so a row added there would not wait for the delete. Add a foreign key on it to the id of '.$table.', or drop the table.');
            }

            $archives[] = $user;
        }

        if ([] !== $archives) {
            $this->checkArchiveIndexes($table, $archives, $addressKeys['columns'], $isDryRun, $output);
        }

        if ($output->isVerbose()) {
            $output->writeln('Tables that can hold an ip_addresses ID: '.implode(', ', $users));
        }

        return ['keys' => $addressKeys['keys'], 'columns' => $addressKeys['columns'], 'users' => $users];
    }

    /**
     * Stops a real run when one of these archive table columns has no index, because each address check would then read that whole table.
     * A dry run prints the same finding as a warning and goes on counting. Neither adds an index: both give the statements to run once.
     *
     * @param string                 $table    the ip_addresses table with its prefix
     * @param non-empty-list<string> $archives the archive tables and columns as table.column
     * @param list<string>           $columns  the column names that point at ip_addresses
     * @param bool                   $isDryRun true when the run only counts
     * @param OutputInterface        $output   prints the warning and the statements on a dry run
     *
     * @return void
     */
    private function checkArchiveIndexes(string $table, array $archives, array $columns, bool $isDryRun, OutputInterface $output): void
    {
        $unindexedColumns = $this->unindexedArchiveColumns($archives, $columns);

        if ([] === $unindexedColumns) {
            return;
        }

        $statements = array_map(function (string $user): string {
            [$userTable, $column] = explode('.', $user);

            return $this->archiveIndexStatement($userTable, $column);
        }, $unindexedColumns);
        $missingIndexReason = 'the address column of these archive tables has no index: '.implode(', ', $unindexedColumns).'. Without it, each address check reads the whole table';

        if (!$isDryRun) {
            throw new \RuntimeException('Cannot clean '.$table.', because '.$missingIndexReason.'. Run each statement below once, then run the command again:'."\n".implode("\n", $statements));
        }

        $output->writeln('<comment>Warning: '.$missingIndexReason.', and the real run stops. Run each statement below once before the real run:</comment>');

        foreach ($statements as $statement) {
            $output->writeln($statement);
        }
    }

    /**
     * Lists the archive table columns among these that no index starts with.
     *
     * @param non-empty-list<string> $archives the archive tables and columns as table.column
     * @param list<string>           $columns  the column names that point at ip_addresses
     *
     * @return array<int, string> the columns with no index, as table.column in the order given
     */
    private function unindexedArchiveColumns(array $archives, array $columns): array
    {
        $indexedColumns = array_map(
            static fn (array $index): string => DatabaseValue::toText($index['table_name']).'.'.DatabaseValue::toText($index['column_name']),
            $this->connection->executeQuery(
                'SELECT DISTINCT TABLE_NAME AS table_name, COLUMN_NAME AS column_name FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND SEQ_IN_INDEX = 1 AND COLUMN_NAME IN (:columns)',
                ['columns' => $columns],
                ['columns' => ArrayParameterType::STRING]
            )->fetchAllAssociative()
        );

        return array_diff($archives, $indexedColumns);
    }

    /**
     * Reads the foreign keys that point at ip_addresses, and rejects any that the cleanup cannot check.
     *
     * @param string $table the ip_addresses table with its prefix
     *
     * @return array{keys: list<string>, columns: list<string>} each key as table.column in sorted order, and the key column names in sorted order
     */
    private function readAddressKeys(string $table): array
    {
        $rows = $this->connection->executeQuery(
            'SELECT k.TABLE_SCHEMA = k.REFERENCED_TABLE_SCHEMA AS same_database, k.TABLE_SCHEMA AS child_schema, k.TABLE_NAME AS child_table, k.COLUMN_NAME AS child_column, k.REFERENCED_COLUMN_NAME AS referenced_column FROM information_schema.KEY_COLUMN_USAGE k WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :table',
            ['table' => $table],
            ['table' => \PDO::PARAM_STR]
        )->fetchAllAssociative();

        if ([] === $rows) {
            throw new \RuntimeException('Cannot clean '.$table.', because no foreign key points at it, so the tables that use an address cannot be found.');
        }

        $keys    = [];
        $columns = [];

        foreach ($rows as $key) {
            if (1 !== DatabaseValue::toInt($key['same_database'])) {
                throw new \RuntimeException('Cannot clean '.$table.', because '.DatabaseValue::toText($key['child_schema']).'.'.DatabaseValue::toText($key['child_table']).' in another database points at it.');
            }

            if ('id' !== $key['referenced_column']) {
                throw new \RuntimeException('Cannot clean '.$table.', because the key from '.DatabaseValue::toText($key['child_table']).'.'.DatabaseValue::toText($key['child_column']).' points at its '.DatabaseValue::toText($key['referenced_column']).' column instead of its id.');
            }

            $childTable  = DatabaseValue::toText($key['child_table']);
            $childColumn = DatabaseValue::toText($key['child_column']);

            foreach ([$childTable, $childColumn] as $name) {
                if (1 !== preg_match(self::IP_PLAIN_NAME, $name)) {
                    throw new \RuntimeException('Cannot clean '.$table.', because '.$name.' is not a plain table or column name.');
                }
            }

            $keys[]    = $childTable.'.'.$childColumn;
            $columns[] = $childColumn;
        }

        $keys    = array_values(array_unique($keys));
        $columns = array_values(array_unique($columns));
        sort($keys, SORT_STRING);
        sort($columns, SORT_STRING);

        return ['keys' => $keys, 'columns' => $columns];
    }

    /**
     * Lists the base tables of this database that have one of these columns.
     *
     * @param list<string> $columns the column names that point at ip_addresses
     *
     * @return list<string> each table and column as table.column, in sorted order
     */
    private function listAddressColumns(array $columns): array
    {
        $list = array_map(
            static fn (array $row): string => DatabaseValue::toText($row['table_name']).'.'.DatabaseValue::toText($row['column_name']),
            $this->connection->executeQuery(
                "SELECT c.TABLE_NAME AS table_name, c.COLUMN_NAME AS column_name FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE' AND c.COLUMN_NAME IN (:columns)",
                ['columns' => $columns],
                ['columns' => ArrayParameterType::STRING]
            )->fetchAllAssociative()
        );

        sort($list, SORT_STRING);

        return $list;
    }

    /**
     * Lowers this session's row and metadata lock waits to IP_LOCK_WAIT_TIMEOUT seconds, or keeps a lower wait the session already has, so a batch never holds its locks for long while it waits.
     *
     * @param OutputInterface $output prints the statement when verbose
     *
     * @return array{0: int, 1: int} the session's innodb_lock_wait_timeout and lock_wait_timeout before the change
     */
    private function limitIpLockWaits(OutputInterface $output): array
    {
        $saved = $this->connection->executeQuery('SELECT @@SESSION.innodb_lock_wait_timeout, @@SESSION.lock_wait_timeout', [], [])->fetchNumeric();

        if (false === $saved) {
            throw new \RuntimeException('Cannot read the lock wait timeouts of this session.');
        }

        $waits = [DatabaseValue::toInt($saved[0]), DatabaseValue::toInt($saved[1])];
        $sql   = 'SET SESSION innodb_lock_wait_timeout = '.min($waits[0], self::IP_LOCK_WAIT_TIMEOUT).', lock_wait_timeout = '.min($waits[1], self::IP_LOCK_WAIT_TIMEOUT);

        if ($output->isVerbose()) {
            $output->writeln($sql);
        }

        $this->connection->executeStatement($sql);

        return $waits;
    }

    /**
     * Puts back this session's row and metadata lock waits.
     *
     * @param array{0: int, 1: int} $saved  the innodb_lock_wait_timeout and lock_wait_timeout to put back
     * @param OutputInterface       $output prints the statement when verbose
     *
     * @return void
     */
    private function restoreIpLockWaits(array $saved, OutputInterface $output): void
    {
        $sql = 'SET SESSION innodb_lock_wait_timeout = '.$saved[0].', lock_wait_timeout = '.$saved[1];

        if ($output->isVerbose()) {
            $output->writeln($sql);
        }

        $this->connection->executeStatement($sql);
    }

    /**
     * Lists the ID ranges of this run's slice, one per block of IP_SLICE_BLOCK IDs, up to the given ID.
     *
     * @param int $upper the highest ID to check
     *
     * @return list<array{0: int, 1: int}> the first and last ID of each range, in ID order
     */
    private function ipRanges(int $upper): array
    {
        $ranges = [];

        for ($start = ($this->ipSlice - 1) * self::IP_SLICE_BLOCK; $start < $upper; $start += $this->ipSlices * self::IP_SLICE_BLOCK) {
            $ranges[] = [$start + 1, min($start + self::IP_SLICE_BLOCK, $upper)];
        }

        return $ranges;
    }

    /**
     * Deletes the rows of one batch that are still unused, and tries the batch once more when a deadlock or a lock wait timeout rolled it back.
     * A row that another transaction holds, or that came into use since the select, is left for a later run.
     * The run has lowered the lock waits to IP_LOCK_WAIT_TIMEOUT seconds, so a blocked try gives up its locks after that time.
     *
     * @param array{table: string, lock: string, check: string, copy: string|null, delete: string} $statements the statements of this run
     * @param non-empty-list<int>                                                                  $ids        the IDs the select found unused
     * @param array{keys: list<string>, columns: list<string>, users: list<string>}                $found      the keys and users found at the start of the run
     *
     * @return int how many rows were deleted
     */
    private function writeIpBatch(array $statements, array $ids, array $found): int
    {
        try {
            return $this->tryIpBatch($statements, $ids, $found);
        } catch (RetryableException $exception) {
            $this->logger->warning('The ip_addresses batch from ID '.$ids[0].' was rolled back and runs once more: '.$exception->getMessage());

            return $this->tryIpBatch($statements, $ids, $found);
        }
    }

    /**
     * Runs one try of a batch in a single transaction, and with the archive on copies the rows first. Any error rolls the try back.
     * The try runs at READ COMMITTED, so the foreign key checks of the delete lock no gaps in the tables that use an address.
     * Before the delete it reads the foreign keys and the tables with the address column again, and rolls back when either changed since the start of the run.
     *
     * @param array{table: string, lock: string, check: string, copy: string|null, delete: string} $statements the statements of this run
     * @param non-empty-list<int>                                                                  $ids        the IDs the select found unused
     * @param array{keys: list<string>, columns: list<string>, users: list<string>}                $found      the keys and users found at the start of the run
     *
     * @return int how many rows were deleted
     */
    private function tryIpBatch(array $statements, array $ids, array $found): int
    {
        $batchTypes = ['batchIds' => ArrayParameterType::INTEGER];

        $this->connection->executeStatement(self::IP_ISOLATION);
        $this->connection->beginTransaction();

        try {
            $free    = DatabaseValue::toIntList($this->connection->executeQuery($statements['lock'], ['batchIds' => $ids], $batchTypes)->fetchFirstColumn());
            $written = 0;

            if ([] !== $free) {
                $free = DatabaseValue::toIntList($this->connection->executeQuery($statements['check'], ['batchIds' => $free], $batchTypes)->fetchFirstColumn());
            }

            if ([] !== $free) {
                $current = $this->readAddressKeys($statements['table']);

                if ($current['keys'] !== $found['keys'] || $this->listAddressColumns($current['columns']) !== $found['users']) {
                    throw new \RuntimeException('Cannot clean '.$statements['table'].', because the tables that can hold an address ID changed during the run. The batch was rolled back. Run it again.');
                }

                $copied  = null === $statements['copy'] ? null : $this->connection->executeQuery($statements['copy'], ['batchIds' => $free], $batchTypes)->rowCount();
                $written = $this->connection->executeQuery($statements['delete'], ['batchIds' => $free], $batchTypes)->rowCount();

                if (null !== $copied && ($copied !== count($free) || $written !== $copied)) {
                    throw new \RuntimeException('Archive check failed on '.$statements['table'].': '.$copied.' rows copied, '.$written.' written, '.count($free).' expected. The batch was rolled back.');
                }

                if ($written !== count($free)) {
                    throw new \RuntimeException('Batch check failed on '.$statements['table'].': '.$written.' rows written, '.count($free).' expected. The batch was rolled back.');
                }
            }

            $this->connection->commit();

            return $written;
        } catch (\Throwable $throwable) {
            $this->connection->rollBack();

            throw $throwable;
        }
    }

    /**
     * Lists the tables whose rows the last run deleted or changed, named as in the database. A dry run, a disabled plugin and a run that found nothing list none.
     * A table whose rows only a foreign key cascade removed is listed when setCascadeCounting() was on or the archive copied those rows.
     *
     * @return list<string> the table names, with their prefix, in the order the run changed them
     */
    public function changedTables(): array
    {
        return $this->changedTables;
    }

    /**
     * Optimizes the given tables in one statement, and logs a failure before it throws it on.
     * A table without this installation's prefix is left out, because it belongs to another application in the same database.
     *
     * @param list<string>    $tables the table names as in the database, with their prefix
     * @param OutputInterface $output prints the statement when verbose
     *
     * @return string what was optimized
     */
    public function optimizeTables(array $tables, OutputInterface $output): string
    {
        $ownTables = array_filter($tables, fn (string $table): bool => str_starts_with($table, $this->dbPrefix));

        if ([] === $ownTables) {
            return 'The run changed no table, so none was optimized.';
        }

        $sql = 'OPTIMIZE TABLE `'.implode('`, `', $ownTables).'`';

        if ($output->isVerbose()) {
            $output->writeln($sql);
        }

        try {
            $this->connection->executeQuery($sql)->fetchAllAssociative();
        } catch (\Throwable $throwable) {
            $this->logger->error('Table optimization failed: '.$throwable->getMessage());

            throw $throwable;
        }

        return 'Optimized the '.(1 === count($ownTables) ? 'table' : count($ownTables).' tables').' the run changed: '.implode(', ', $ownTables).'.';
    }

    /**
     * Lists the tables whose rows a run deleted or changed, named as in the database: the table of each operation with rows, email_stats for the tokens,
     * email_list_xref when the segment unlink removed links, and each table whose rows a counted or copied cascade removed.
     *
     * @param array<string, int> $result the rows each operation deleted or changed
     *
     * @return list<string> the table names, with their prefix, each once, in the order the run changed them
     */
    private function changedTablesOf(array $result): array
    {
        $tables = [];

        foreach ($result as $operation => $rows) {
            if ($rows > 0) {
                $tables[] = $this->dbPrefix.(self::EMAIL_STATS_TOKENS === $operation ? self::EMAIL_STATS : $operation);
            }
        }

        if ($this->unlinkedLinks > 0) {
            $tables[] = $this->dbPrefix.self::EMAIL_LIST_XREF;
        }

        return array_values(array_unique([...$tables, ...$this->cascadedTables]));
    }
}
