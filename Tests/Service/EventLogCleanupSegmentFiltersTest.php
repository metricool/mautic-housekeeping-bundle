<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupSegmentFiltersTest extends TestCase
{
    use ScriptedConnection;

    private const SEGMENTS = 'SELECT id, filters FROM prefix_table_lead_lists ORDER BY id';
    private const FIELDS   = ['lead_email_received', 'lead_email_sent'];

    /**
     * Collects the email IDs the filters name and the segments no email ID can keep.
     *
     * @dataProvider readableProvider
     *
     * @param list<array{id: string, filters: mixed}>       $rows     the segments the database returns
     * @param list<string>                                  $fields   the filter fields whose values are email IDs
     * @param array{emails: list<int>, segments: list<int>} $expected the emails and segments found
     *
     * @return void
     */
    #[DataProvider('readableProvider')]
    public function testReadsTheEmailsAndSegmentsOfTheFilters(array $rows, array $fields, array $expected): void
    {
        $this->assertSame($expected, $this->cleanupOn($this->segmentsConnection($rows))->findSegmentEmails($fields));
    }

    /**
     * Returns segments whose filters can be read, with the emails and segments found in them.
     *
     * @return \Generator<string, array{list<array{id: string, filters: mixed}>, list<string>, array{emails: list<int>, segments: list<int>}}>
     */
    public static function readableProvider(): \Generator
    {
        yield 'no filters stored as NULL or as a serialized NULL' => [
            [['id' => '1', 'filters' => null], ['id' => '2', 'filters' => 'N;']],
            self::FIELDS,
            ['emails' => [], 'segments' => []],
        ];

        yield 'integer IDs and digits with leading zeros' => [
            [self::segment('1', [self::filter('lead_email_received', 'in', [9, '05'])])],
            self::FIELDS,
            ['emails' => [5, 9], 'segments' => []],
        ];

        yield 'IDs split on the bar only for in and not in' => [
            [self::segment('1', [self::filter('lead_email_received', 'in', '1|2'), self::filter('lead_email_sent', '!in', '3|4')])],
            self::FIELDS,
            ['emails' => [1, 2, 3, 4], 'segments' => []],
        ];

        yield 'an empty value and an empty list mark the segment' => [
            [self::segment('1', [self::filter('lead_email_received', 'in', '')]), self::segment('2', [self::filter('lead_email_sent', 'in', [])])],
            self::FIELDS,
            ['emails' => [], 'segments' => [1, 2]],
        ];

        yield 'every activity field marks the segment' => [
            [
                self::segment('1', [self::filter('email_clicked_link_date', 'gt', '2026-01-01')]),
                self::segment('2', [self::filter('email_id', 'eq', '7')]),
                self::segment('3', [self::filter('lead_email_read_count', 'gt', '2')]),
                self::segment('4', [self::filter('lead_email_read_date', 'lt', '2026-01-01')]),
                self::segment('5', [self::filter('lead_email_sent_date', 'lt', '2026-01-01')]),
                self::segment('6', [self::filter('country', 'eq', 'Spain')]),
            ],
            self::FIELDS,
            ['emails' => [], 'segments' => [1, 2, 3, 4, 5]],
        ];

        yield 'empty and not empty never read the value' => [
            [self::segment('1', [self::filter('lead_email_received', 'empty', 'x'), self::filter('lead_email_sent', '!empty', [-1])])],
            self::FIELDS,
            ['emails' => [], 'segments' => [1]],
        ];

        yield 'emails sorted across segments without duplicates, and segments in ID order' => [
            [
                self::segment('2', [self::filter('lead_email_received', 'in', [8, 3]), self::filter('email_id', 'eq', '1')]),
                self::segment('5', [self::filter('lead_email_sent', 'in', [3, 1])]),
                self::segment('9', [self::filter('lead_email_read_count', 'gt', '1')]),
            ],
            self::FIELDS,
            ['emails' => [1, 3, 8], 'segments' => [2, 9]],
        ];

        yield 'a custom operator filter holds its filters in its properties' => [
            [self::segment('1', [['operator' => 'custom_operator', 'properties' => [self::filter('lead_email_received', 'in', [4]), self::filter('email_id', 'eq', '2')]]])],
            self::FIELDS,
            ['emails' => [4], 'segments' => [1]],
        ];

        yield 'a custom operator filter with no list of filters is read as a plain filter' => [
            [self::segment('1', [['field' => 'lead_email_received', 'operator' => 'custom_operator', 'properties' => 'x', 'filter' => '6']])],
            self::FIELDS,
            ['emails' => [6], 'segments' => []],
        ];

        yield 'an activity field that is also given takes the email ID path' => [
            [self::segment('1', [self::filter('email_id', 'eq', '9')])],
            ['email_id'],
            ['emails' => [9], 'segments' => []],
        ];

        yield 'the older filter key is read with the properties' => [
            [self::segment('1', [['field' => 'lead_email_received', 'operator' => 'in', 'properties' => ['filter' => [3]], 'filter' => [4]]])],
            self::FIELDS,
            ['emails' => [3, 4], 'segments' => []],
        ];
    }

    /**
     * Rejects the first segment, by ID, whose filters cannot be read or name a value that is not an email ID.
     *
     * @dataProvider unreadableProvider
     *
     * @param list<array{id: string, filters: mixed}> $rows    the segments the database returns
     * @param string                                  $message the error the read stops with
     *
     * @return void
     */
    #[DataProvider('unreadableProvider')]
    public function testRejectsTheFirstSegmentThatCannotBeRead(array $rows, string $message): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage($message);

        $this->cleanupOn($this->segmentsConnection($rows))->findSegmentEmails(self::FIELDS);
    }

    /**
     * Returns segments whose filters cannot be read, with the error each one gives.
     *
     * @return \Generator<string, array{list<array{id: string, filters: mixed}>, string}>
     */
    public static function unreadableProvider(): \Generator
    {
        yield 'filters that are not a serialized array' => [
            [['id' => '4', 'filters' => 'not serialized']],
            'The filters of segment 4 cannot be read.',
        ];

        yield 'a filter that is not an array' => [
            [self::segment('4', ['lead_email_received'])],
            'Segment 4 has a filter that cannot be read.',
        ];

        yield 'a filter whose field is not text' => [
            [self::segment('4', [['field' => 5, 'operator' => 'in']])],
            'Segment 4 has a filter that cannot be read.',
        ];

        yield 'a filter whose field is blank' => [
            [self::segment('4', [['field' => '  ', 'operator' => 'in']])],
            'Segment 4 has a filter that cannot be read.',
        ];

        yield 'the ID 0 given as text' => [
            [self::segment('4', [self::filter('lead_email_received', 'in', ['0'])])],
            'Segment 4 has a value in its lead_email_received filter that is not an email ID.',
        ];

        yield 'a negative integer' => [
            [self::segment('4', [self::filter('lead_email_sent', 'in', [-1])])],
            'Segment 4 has a value in its lead_email_sent filter that is not an email ID.',
        ];

        yield 'IDs joined by a bar under the equals operator' => [
            [self::segment('4', [self::filter('lead_email_received', 'eq', '1|2')])],
            'Segment 4 has a value in its lead_email_received filter that is not an email ID.',
        ];

        yield 'the first bad segment by ID' => [
            [self::segment('2', [self::filter('lead_email_received', 'in', ['x'])]), self::segment('3', ['broken'])],
            'Segment 2 has a value in its lead_email_received filter that is not an email ID.',
        ];

        yield 'a filter that cannot be read before a bad value of the same segment' => [
            [self::segment('2', [self::filter('lead_email_received', 'in', ['x']), ['operator' => 'in']])],
            'Segment 2 has a filter that cannot be read.',
        ];
    }

    /**
     * Returns a connection that answers the read of the segments with these rows.
     *
     * @param list<array{id: string, filters: mixed}> $rows the segments
     *
     * @return \Doctrine\DBAL\Connection the connection
     */
    private function segmentsConnection(array $rows): \Doctrine\DBAL\Connection
    {
        return $this->scriptedConnection([['query', self::SEGMENTS, [], [], $rows]], 0, 0, 0);
    }

    /**
     * Returns a segment row with these filters, serialized the way Mautic stores them.
     *
     * @param string       $id      the segment's ID
     * @param array<mixed> $filters the filters
     *
     * @return array{id: string, filters: string} the row
     */
    private static function segment(string $id, array $filters): array
    {
        return ['id' => $id, 'filters' => serialize($filters)];
    }

    /**
     * Returns a filter with its value in its properties.
     *
     * @param string $field    the filter's field
     * @param string $operator the filter's operator
     * @param mixed  $value    the filter's value
     *
     * @return array{field: string, operator: string, properties: array{filter: mixed}} the filter
     */
    private static function filter(string $field, string $operator, mixed $value): array
    {
        return ['field' => $field, 'operator' => $operator, 'properties' => ['filter' => $value]];
    }
}
