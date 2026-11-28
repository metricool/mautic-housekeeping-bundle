<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use MauticPlugin\HousekeepingBundle\Integration\Config;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\OutputInterface;

final class EventLogCleanupLeadObjectsTest extends TestCase
{
    /**
     * Limits the lead_event_log count and delete to the lead objects given.
     *
     * @dataProvider leadObjectsProvider
     *
     * @param bool   $dryRun       true to count only
     * @param string $sql          the query the run should send
     * @param string $resultMethod the result method that gives the row count
     * @param string $message      the message the run returns
     *
     * @return void
     */
    #[DataProvider('leadObjectsProvider')]
    public function testLeadObjectsLimitTheLeadEventLogQuery(bool $dryRun, string $sql, string $resultMethod, string $message): void
    {
        $statement = $this->createMock(Result::class);
        $statement->expects($this->once())
            ->method($resultMethod)
            ->willReturn(5);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('executeQuery')
            ->with(
                $sql,
                ['daysOld' => 4, 'leadObjects' => ['segment', 'import']],
                ['daysOld' => \PDO::PARAM_INT, 'leadObjects' => ArrayParameterType::STRING]
            )
            ->willReturn($statement);

        $eventLogCleanup = $this->createEventLogCleanup($connection);
        $eventLogCleanup->setLeadObjects(['segment', 'import']);

        $this->assertSame(
            $message,
            $eventLogCleanup->deleteEventLogEntries(4, null, $dryRun, [EventLogCleanup::LEAD_EVENTS => true], $this->createStub(OutputInterface::class))
        );
    }

    /**
     * Lists a dry run and a real run with the query and message each one gives.
     *
     * @return \Generator<string, array{0: bool, 1: string, 2: string, 3: string}> the cases
     */
    public static function leadObjectsProvider(): \Generator
    {
        yield 'dry run' => [
            true,
            'SELECT COUNT(1) as cnt FROM prefix_table_lead_event_log WHERE date_added < DATE_SUB(NOW(),INTERVAL :daysOld DAY) AND prefix_table_lead_event_log.object IN (:leadObjects)',
            'fetchOne',
            '5 lead_event_log rows would have been deleted. This is a dry run.',
        ];

        yield 'real run' => [
            false,
            'DELETE LOW_PRIORITY prefix_table_lead_event_log FROM prefix_table_lead_event_log WHERE date_added < DATE_SUB(NOW(),INTERVAL :daysOld DAY) AND prefix_table_lead_event_log.object IN (:leadObjects)',
            'rowCount',
            '5 lead_event_log rows have been deleted.',
        ];
    }

    /**
     * Leaves the page_hits delete without a lead object filter when lead objects are set.
     *
     * @return void
     */
    public function testLeadObjectsDoNotAffectOtherTables(): void
    {
        $statement = $this->createMock(Result::class);
        $statement->method('rowCount')
            ->willReturn(1);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('executeQuery')
            ->with(
                'DELETE LOW_PRIORITY prefix_table_page_hits FROM prefix_table_page_hits WHERE date_hit < DATE_SUB(NOW(),INTERVAL :daysOld DAY)',
                ['daysOld' => 4],
                ['daysOld' => \PDO::PARAM_INT]
            )
            ->willReturn($statement);

        $eventLogCleanup = $this->createEventLogCleanup($connection);
        $eventLogCleanup->setLeadObjects(['segment']);
        $eventLogCleanup->deleteEventLogEntries(4, null, false, [EventLogCleanup::PAGE_HITS => true], $this->createStub(OutputInterface::class));
    }

    /**
     * Returns the cleanup service on this connection, with the plugin published.
     *
     * @param Connection $connection the mocked connection
     *
     * @return EventLogCleanup the service
     */
    private function createEventLogCleanup(Connection $connection): EventLogCleanup
    {
        $config = $this->createMock(Config::class);
        $config->method('isPublished')
            ->willReturn(true);

        return new EventLogCleanup($connection, 'prefix_table_', $config, $this->createStub(\Psr\Log\LoggerInterface::class));
    }
}
