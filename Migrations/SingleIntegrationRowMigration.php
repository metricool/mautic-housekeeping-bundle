<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\IntegrationsBundle\Migration\AbstractMigration;
use Mautic\PluginBundle\Entity\Integration;
use MauticPlugin\HousekeepingBundle\Integration\HousekeepingIntegration;
use MauticPlugin\HousekeepingBundle\Service\DatabaseValue;

/**
 * Leaves one integration row named exactly as the integration, where an older version or a hand-made row left another letter case or a second row.
 */
class SingleIntegrationRowMigration extends AbstractMigration
{
    /**
     * Tells whether the integration's rows are anything other than one row with the exact name.
     *
     * @param Schema $schema the database schema before the update
     *
     * @return bool true when a row has the name in another letter case, or more than one row has the name
     */
    protected function isApplicable(Schema $schema): bool
    {
        if (!$schema->hasTable($this->integrationSettingsTableName())) {
            return false;
        }

        $names = array_column($this->readIntegrationRows(), 'name');

        return [] !== $names && [HousekeepingIntegration::INTEGRATION_NAME] !== $names;
    }

    /**
     * Keeps one row under the exact name, published when any of the rows was, and deletes the others.
     *
     * @return void
     */
    protected function up(): void
    {
        $rows = $this->readIntegrationRows();

        if ([] === $rows) {
            return;
        }

        $keptRowId = $this->keptRowId($rows);
        $tableName = $this->integrationSettingsTableName();

        foreach ($rows as $row) {
            if ($keptRowId !== $row['id']) {
                $this->addSql(sprintf('DELETE FROM %s WHERE id = %d', $tableName, $row['id']));
            }
        }

        $this->addSql(sprintf(
            "UPDATE %s SET name = '%s', is_published = %d WHERE id = %d",
            $tableName,
            HousekeepingIntegration::INTEGRATION_NAME,
            $this->isAnyRowPublished($rows) ? 1 : 0,
            $keptRowId
        ));
    }

    /**
     * Returns the integration settings table's name as Doctrine maps it, because Mautic can give a migration an empty prefix when the tables have one.
     *
     * @return string the table's name, with its prefix
     */
    private function integrationSettingsTableName(): string
    {
        return $this->entityManager->getClassMetadata(Integration::class)->getTableName();
    }

    /**
     * Reads every row named as the integration in any letter case, oldest first.
     *
     * @return list<array{id: int, name: string, isPublished: bool}> the rows
     */
    private function readIntegrationRows(): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            sprintf('SELECT id, name, is_published FROM %s WHERE LOWER(name) = LOWER(?) ORDER BY id', $this->integrationSettingsTableName()),
            [HousekeepingIntegration::INTEGRATION_NAME]
        );

        return array_map(
            static fn (array $row): array => [
                'id'          => DatabaseValue::toInt($row['id']),
                'name'        => DatabaseValue::toText($row['name']),
                'isPublished' => DatabaseValue::toFlag($row['is_published']),
            ],
            $rows
        );
    }

    /**
     * Picks the row to keep: the one with the exact name, otherwise the oldest.
     *
     * @param non-empty-list<array{id: int, name: string, isPublished: bool}> $rows the integration's rows, oldest first
     *
     * @return int the ID of the row to keep
     */
    private function keptRowId(array $rows): int
    {
        foreach ($rows as $row) {
            if (HousekeepingIntegration::INTEGRATION_NAME === $row['name']) {
                return $row['id'];
            }
        }

        return $rows[0]['id'];
    }

    /**
     * Tells whether any of the rows is published.
     *
     * @param list<array{id: int, name: string, isPublished: bool}> $rows the integration's rows
     *
     * @return bool true when at least one row is published
     */
    private function isAnyRowPublished(array $rows): bool
    {
        return in_array(true, array_column($rows, 'isPublished'), true);
    }
}
