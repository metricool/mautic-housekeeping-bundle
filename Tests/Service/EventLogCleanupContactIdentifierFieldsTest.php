<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EventLogCleanupContactIdentifierFieldsTest extends TestCase
{
    use ScriptedConnection;

    private const KEYS_SQL   = 'SELECT k.TABLE_NAME AS child_table, k.COLUMN_NAME AS child_column, k.REFERENCED_COLUMN_NAME AS referenced_column, r.DELETE_RULE AS delete_rule, k.CONSTRAINT_SCHEMA = DATABASE() AS same_schema FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND r.TABLE_NAME = k.TABLE_NAME WHERE k.REFERENCED_TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = :table ORDER BY k.TABLE_NAME, k.COLUMN_NAME';
    private const CONTACTS   = 'prefix_table_leads WHERE prefix_table_leads.date_identified IS NULL AND prefix_table_leads.last_active IS NULL AND prefix_table_leads.date_added < DATE_SUB(NOW(),INTERVAL :daysOld DAY)';
    private const NAME_TYPES = ['table' => \PDO::PARAM_STR];

    /**
     * Requires each unique identifier field to be empty with one condition, email first, however often the field list names it.
     *
     * @dataProvider identifierFieldsProvider
     *
     * @param list<string> $fields     the unique identifier fields Mautic lists
     * @param string       $conditions the conditions the count of the anonymous contacts ends with
     *
     * @return void
     */
    #[DataProvider('identifierFieldsProvider')]
    public function testAddsOneConditionPerIdentifierField(array $fields, string $conditions): void
    {
        $leadsParams = ['table' => 'prefix_table_leads'];
        $connection  = $this->scriptedConnection([
            ['query', 'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table', $leadsParams, self::NAME_TYPES, ['id', 'email', 'phone']],
            ['query', "SELECT alias FROM prefix_table_lead_fields WHERE object = 'lead' AND is_unique_identifer = 1", [], [], $fields],
            ['query', self::KEYS_SQL, $leadsParams, self::NAME_TYPES, []],
            ['query', 'SELECT COUNT(1) as cnt FROM '.self::CONTACTS.$conditions, ['daysOld' => 30], ['daysOld' => \PDO::PARAM_INT], '4'],
            ['query', self::KEYS_SQL, $leadsParams, self::NAME_TYPES, []],
        ], 1, 1, 0);

        $this->assertSame(
            '4 leads rows would have been deleted. This is a dry run.',
            $this->cleanupOn($connection)->deleteEventLogEntries(30, null, true, [EventLogCleanup::ANONYMOUS_CONTACTS => true], $this->scriptedOutput(false))
        );
    }

    /**
     * Returns field lists that name a field more than once, each with the conditions the count ends with.
     *
     * @return \Generator<string, array{0: list<string>, 1: string}> the cases
     */
    public static function identifierFieldsProvider(): \Generator
    {
        $emailCondition = ' AND (prefix_table_leads.email IS NULL OR OCTET_LENGTH(CAST(prefix_table_leads.email AS CHAR)) = 0)';
        $phoneCondition = ' AND (prefix_table_leads.phone IS NULL OR OCTET_LENGTH(CAST(prefix_table_leads.phone AS CHAR)) = 0)';

        yield 'email, which Mautic lists as a unique identifier' => [['email'], $emailCondition];

        yield 'phone twice and email after it' => [['phone', 'email', 'phone'], $emailCondition.$phoneCondition];
    }
}
