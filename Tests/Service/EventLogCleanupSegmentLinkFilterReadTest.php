<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use Doctrine\DBAL\Connection;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupSegmentLinkFilterReadTest extends TestCase
{
    use ScriptedConnection;

    private const SEGMENTS       = 'SELECT id, filters FROM prefix_table_lead_lists ORDER BY id';
    private const FIELDS         = ['lead_email_received', 'lead_email_sent'];
    private const MISSING_ENUM   = 'MauticPlugin\HousekeepingBundle\Tests\Service\MissingSegmentFilterEnum';
    private const AUTOLOAD_ERROR = 'The class '.self::MISSING_ENUM.' cannot be loaded.';

    /**
     * Reads the filters that follow a custom operator filter in the same segment.
     *
     * @return void
     */
    public function testReadsTheFiltersAfterACustomOperatorFilter(): void
    {
        $filters = [
            ['operator' => 'custom_operator', 'properties' => [['field' => 'lead_email_received', 'operator' => 'in', 'properties' => ['filter' => [4]]]]],
            ['field' => 'lead_email_sent', 'operator' => 'in', 'properties' => ['filter' => [6]]],
            ['field' => 'lead_email_read_count', 'operator' => 'gt', 'properties' => ['filter' => '2']],
        ];

        $this->assertSame(
            ['emails' => [4, 6], 'segments' => [3]],
            $this->cleanupOn($this->segmentsConnection('3', serialize($filters)))->findSegmentEmails(self::FIELDS)
        );
    }

    /**
     * Rejects a segment whose filters are damaged with the plugin's own message, and leaves no PHP warning behind.
     *
     * @return void
     */
    public function testRejectsDamagedFiltersWithoutAPhpWarning(): void
    {
        $cleanup = $this->cleanupOn($this->segmentsConnection('4', 'a:1:{i:0;'));

        error_clear_last();

        try {
            $cleanup->findSegmentEmails(self::FIELDS);
            $message = 'no rejection';
        } catch (\UnexpectedValueException $exception) {
            $message = $exception->getMessage();
        }

        $this->assertSame('The filters of segment 4 cannot be read.', $message);
        $this->assertNull(error_get_last());
    }

    /**
     * Puts the error handler back when the read of a segment's filters stops with an exception, such as one an autoloader throws for an enum the filters name.
     *
     * @return void
     */
    public function testPutsTheErrorHandlerBackWhenTheReadThrows(): void
    {
        $enumCase          = self::MISSING_ENUM.':Open';
        $cleanup           = $this->cleanupOn($this->segmentsConnection('5', 'E:'.strlen($enumCase).':"'.$enumCase.'";'));
        $handlerBeforeRead = static fn (): bool => false;
        $autoloader        = static function (string $className): void {
            if (self::MISSING_ENUM === $className) {
                throw new \LogicException(self::AUTOLOAD_ERROR);
            }
        };

        set_error_handler($handlerBeforeRead);
        spl_autoload_register($autoloader);

        try {
            $cleanup->findSegmentEmails(self::FIELDS);
            $message = 'no exception';
        } catch (\LogicException $exception) {
            $message = $exception->getMessage();
        } finally {
            spl_autoload_unregister($autoloader);
            $handlerAfterRead = self::currentErrorHandler();
            restore_error_handler();
        }

        $this->assertSame(self::AUTOLOAD_ERROR, $message);
        $this->assertSame($handlerBeforeRead, $handlerAfterRead);
    }

    /**
     * Returns a connection that answers the read of the segments with one segment.
     *
     * @param string $segmentId the segment's ID, as the database gives it
     * @param string $filters   the segment's stored filters
     *
     * @return Connection the connection
     */
    private function segmentsConnection(string $segmentId, string $filters): Connection
    {
        return $this->scriptedConnection([['query', self::SEGMENTS, [], [], [['id' => $segmentId, 'filters' => $filters]]]], 0, 0, 0);
    }

    /**
     * Returns the error handler in place, and leaves it in place.
     *
     * @return callable|null the error handler, or null for PHP's own
     */
    private static function currentErrorHandler(): ?callable
    {
        $handler = set_error_handler(null);
        restore_error_handler();

        return $handler;
    }
}
