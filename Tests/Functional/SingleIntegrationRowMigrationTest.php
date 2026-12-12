<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Functional;

use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\PluginBundle\Entity\Integration;
use Mautic\PluginBundle\Entity\Plugin;
use MauticPlugin\HousekeepingBundle\Migrations\SingleIntegrationRowMigration;
use MauticPlugin\HousekeepingBundle\Service\DatabaseValue;

final class SingleIntegrationRowMigrationTest extends MauticMysqlTestCase
{
    private ?Plugin $housekeepingPlugin = null;

    /**
     * Renames a single row named in another letter case and keeps it published.
     *
     * @return void
     */
    public function testRenamesTheOnlyRowToTheExactName(): void
    {
        $rowId = $this->createIntegrationRow('housekeeping', true);

        $this->runMigration();

        $this->assertSame([['id' => $rowId, 'name' => 'Housekeeping', 'isPublished' => true]], $this->readHousekeepingRows());
    }

    /**
     * Keeps the row with the exact name, deletes the other one and publishes the kept row when the other one was published.
     *
     * @return void
     */
    public function testKeepsTheExactNameRowPublishedWhenTheOtherRowWasPublished(): void
    {
        $this->createIntegrationRow('housekeeping', true);
        $exactRowId = $this->createIntegrationRow('Housekeeping', false);

        $this->runMigration();

        $this->assertSame([['id' => $exactRowId, 'name' => 'Housekeeping', 'isPublished' => true]], $this->readHousekeepingRows());
    }

    /**
     * Keeps the kept row unpublished when none of the rows was published.
     *
     * @return void
     */
    public function testKeepsTheRowUnpublishedWhenNoRowWasPublished(): void
    {
        $exactRowId = $this->createIntegrationRow('Housekeeping', false);
        $this->createIntegrationRow('housekeeping', false);

        $this->runMigration();

        $this->assertSame([['id' => $exactRowId, 'name' => 'Housekeeping', 'isPublished' => false]], $this->readHousekeepingRows());
    }

    /**
     * Keeps the oldest row, renamed, when no row has the exact name.
     *
     * @return void
     */
    public function testKeepsTheOldestRowWhenNoRowHasTheExactName(): void
    {
        $oldestRowId = $this->createIntegrationRow('housekeeping', false);
        $this->createIntegrationRow('HOUSEKEEPING', true);

        $this->runMigration();

        $this->assertSame([['id' => $oldestRowId, 'name' => 'Housekeeping', 'isPublished' => true]], $this->readHousekeepingRows());
    }

    /**
     * Leaves the rows of other integrations as they are, the old Leuchtfeuer plugin's row included.
     *
     * @return void
     */
    public function testLeavesTheRowsOfOtherIntegrations(): void
    {
        $this->createIntegrationRow('housekeeping', true);
        $this->createIntegrationRow('Housekeeping', false);
        $oldPluginRowId = $this->createIntegrationRow('HousekeepingLeuchtfeuer', false);

        $this->runMigration();

        $this->assertSame(
            [['id' => $oldPluginRowId, 'name' => 'HousekeepingLeuchtfeuer', 'isPublished' => false]],
            array_values(array_filter($this->readHousekeepingRows(), static fn (array $row): bool => 'Housekeeping' !== $row['name']))
        );
    }

    /**
     * Has nothing to do on one row with the exact name, on no row at all, and after it ran once.
     *
     * @return void
     */
    public function testRunsOnlyWhileTheRowsNeedIt(): void
    {
        $this->assertFalse($this->createMigration()->shouldExecute());

        $this->createIntegrationRow('housekeeping', true);
        $this->createIntegrationRow('Housekeeping', true);
        $this->assertTrue($this->createMigration()->shouldExecute());

        $this->runMigration();

        $this->assertFalse($this->createMigration()->shouldExecute());
    }

    /**
     * Changes nothing when it runs while no row has the integration's name.
     *
     * @return void
     */
    public function testChangesNothingWhenItRunsWithoutRows(): void
    {
        $this->createMigration()->execute();

        $this->assertSame([], $this->readHousekeepingRows());
    }

    /**
     * Has nothing to do when the integrations table does not exist.
     *
     * @return void
     */
    public function testHasNothingToDoWithoutTheIntegrationsTable(): void
    {
        $this->createIntegrationRow('housekeeping', true);
        $migration = $this->createMigration();

        $this->assertFalse((new \ReflectionMethod($migration, 'isApplicable'))->invoke($migration, new Schema()));
    }

    /**
     * Builds the migration with the test database's table prefix.
     *
     * @return SingleIntegrationRowMigration the migration
     */
    private function createMigration(): SingleIntegrationRowMigration
    {
        return new SingleIntegrationRowMigration($this->em, MAUTIC_TABLE_PREFIX);
    }

    /**
     * Runs the migration the way a plugin update does: only when it has something to do.
     *
     * @return void
     */
    private function runMigration(): void
    {
        $migration = $this->createMigration();

        if ($migration->shouldExecute()) {
            $migration->execute();
        }
    }

    /**
     * Saves an integration row of the Housekeeping plugin.
     *
     * @param string $name        the row's name
     * @param bool   $isPublished whether the row is published
     *
     * @return int the row's ID
     */
    private function createIntegrationRow(string $name, bool $isPublished): int
    {
        $integration = new Integration();
        $integration->setPlugin($this->housekeepingPlugin());
        $integration->setName($name);
        $integration->setIsPublished($isPublished);
        $this->em->persist($integration);
        $this->em->flush();

        return DatabaseValue::toInt($integration->getId());
    }

    /**
     * Returns the Housekeeping plugin's row, saved on first use, since Mautic allows one row per bundle.
     *
     * @return Plugin the plugin
     */
    private function housekeepingPlugin(): Plugin
    {
        if (null === $this->housekeepingPlugin) {
            $this->housekeepingPlugin = new Plugin();
            $this->housekeepingPlugin->setName('Mautic Housekeeping');
            $this->housekeepingPlugin->setBundle('HousekeepingBundle');
            $this->em->persist($this->housekeepingPlugin);
        }

        return $this->housekeepingPlugin;
    }

    /**
     * Reads the integration rows whose name starts with Housekeeping in any letter case, oldest first.
     *
     * @return list<array{id: int, name: string, isPublished: bool}> the rows
     */
    private function readHousekeepingRows(): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT id, name, is_published FROM '.MAUTIC_TABLE_PREFIX.'plugin_integration_settings WHERE LOWER(name) LIKE ? ORDER BY id',
            ['housekeeping%']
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
}
