<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use MauticPlugin\HousekeepingBundle\Integration\Config;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Scripts the database calls of the cleanup in order, and records every call, transaction step and printed line.
 *
 * @phpstan-require-extends \PHPUnit\Framework\TestCase
 *
 * @phpstan-type ScriptedCall array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}
 */
trait ScriptedConnection
{
    /**
     * @var list<string>
     */
    private array $events = [];

    /**
     * Returns a connection that expects these calls in this order and answers each one with the value given for it.
     * A call is a query, through executeQuery, or a statement, through executeStatement, and must come through that method.
     * An array answers the fetch of a list or of rows, an integer the row count or a single value, false a missing row,
     * a Throwable is thrown by the call, and any other value answers a single value.
     *
     * @param list<ScriptedCall> $calls       each call's kind, SQL, parameters, types and answer
     * @param int                $begins      how many transactions must begin
     * @param int                $commits     how many commits must come
     * @param int                $rollBacks   how many roll backs must come
     * @param \Throwable|null    $commitError the error every commit throws, or null when commits succeed
     *
     * @return Connection the scripted connection
     */
    private function scriptedConnection(array $calls, int $begins, int $commits, int $rollBacks, ?\Throwable $commitError = null): Connection
    {
        $queries    = count(array_filter($calls, static fn (array $call): bool => 'query' === $call[0]));
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->exactly($begins))
            ->method('beginTransaction')
            ->willReturnCallback(fn (): bool => $this->record('begin'));
        $connection->expects($this->exactly($commits))
            ->method('commit')
            ->willReturnCallback(fn (): bool => $this->record('commit', $commitError));
        $connection->expects($this->exactly($rollBacks))
            ->method('rollBack')
            ->willReturnCallback(fn (): bool => $this->record('rollBack'));
        $connection->method('isTransactionActive')
            ->willReturn(false);
        $connection->expects($this->exactly($queries))
            ->method('executeQuery')
            ->willReturnCallback(function (string $sql, array $params = [], array $types = []) use (&$calls): Result {
                return $this->answerOf($this->nextCall($calls, 'query', $sql, $params, $types));
            });
        $connection->expects($this->exactly(count($calls) - $queries))
            ->method('executeStatement')
            ->willReturnCallback(function (string $sql, array $params = [], array $types = []) use (&$calls): int {
                return $this->rowsOf($this->nextCall($calls, 'statement', $sql, $params, $types));
            });

        return $connection;
    }

    /**
     * Returns an output that answers whether it is verbose, and records every line it is given.
     *
     * @param bool $verbose true for a verbose output
     *
     * @return OutputInterface the recording output
     */
    private function scriptedOutput(bool $verbose): OutputInterface
    {
        $output = $this->createStub(OutputInterface::class);
        $output->method('isVerbose')
            ->willReturn($verbose);
        $output->method('writeln')
            ->willReturnCallback(function (string $line): void {
                $this->events[] = 'line: '.$line;
            });

        return $output;
    }

    /**
     * Returns the cleanup on this connection, with the plugin published or not, and the table prefix prefix_table_.
     *
     * @param Connection           $connection the connection the cleanup works on
     * @param bool                 $published  true when the plugin is published
     * @param LoggerInterface|null $logger     the logger, or null for one that ignores everything
     *
     * @return EventLogCleanup the cleanup
     */
    private function cleanupOn(Connection $connection, bool $published = true, ?LoggerInterface $logger = null): EventLogCleanup
    {
        $config = $this->createStub(Config::class);
        $config->method('isPublished')
            ->willReturn($published);

        return new EventLogCleanup($connection, 'prefix_table_', $config, $logger ?? $this->createStub(LoggerInterface::class));
    }

    /**
     * Records a transaction step, and throws the error given for it.
     *
     * @param string          $event the step
     * @param \Throwable|null $error the error the step throws, or null
     *
     * @return bool true, as a connection answers a successful step
     */
    private function record(string $event, ?\Throwable $error = null): bool
    {
        $this->events[] = $event;

        if (null !== $error) {
            throw $error;
        }

        return true;
    }

    /**
     * Takes the next scripted call, checks that it matches the call that came, and records it.
     *
     * @param list<ScriptedCall> $calls  the calls still expected
     * @param string             $kind   query or statement, by the method that was called
     * @param string             $sql    the SQL that came
     * @param array<mixed>       $params the parameters that came
     * @param array<mixed>       $types  the types that came
     *
     * @return ScriptedCall the matching call
     */
    private function nextCall(array &$calls, string $kind, string $sql, array $params, array $types): array
    {
        $call = array_shift($calls);

        self::assertNotNull($call, 'No more calls were expected, but this '.$kind.' came: '.$sql);
        self::assertSame($call[0], $kind, 'Expected a '.$call[0].' for: '.$sql);
        self::assertSame($call[1], $sql);
        self::assertSame($call[2], $params);
        self::assertSame($call[3], $types);

        $this->events[] = $kind.': '.$sql;

        return $call;
    }

    /**
     * Answers a query with the value scripted for it, or throws the scripted error.
     *
     * @param ScriptedCall $call the scripted call
     *
     * @return Result the result of the query
     */
    private function answerOf(array $call): Result
    {
        $answer = $call[4];

        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        $result = $this->createStub(Result::class);

        if (is_array($answer)) {
            $result->method('fetchFirstColumn')->willReturn($answer);
            $result->method('fetchAllAssociative')->willReturn($answer);
            $result->method('fetchNumeric')->willReturn($answer);

            return $result;
        }

        if (false === $answer) {
            $result->method('fetchNumeric')->willReturn(false);
        }

        if (is_int($answer)) {
            $result->method('rowCount')->willReturn($answer);
        }

        $result->method('fetchOne')->willReturn($answer);

        return $result;
    }

    /**
     * Answers a statement with the rows scripted for it, or throws the scripted error.
     *
     * @param ScriptedCall $call the scripted call
     *
     * @return int the rows the statement changed
     */
    private function rowsOf(array $call): int
    {
        if ($call[4] instanceof \Throwable) {
            throw $call[4];
        }

        return is_int($call[4]) ? $call[4] : 0;
    }
}
