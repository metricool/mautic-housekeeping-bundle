<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\PluginBundle\Bundle\PluginDatabase;
use Mautic\PluginBundle\Entity\Integration;
use Mautic\PluginBundle\Entity\Plugin;
use MauticPlugin\HousekeepingBundle\Entity\CleanedEmail;
use MauticPlugin\HousekeepingBundle\Service\DatabaseValue;

final class PluginUpdateMigrationTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    /**
     * Mautic's plugin reload, on a plugin installed at 1.0.0, runs the migration and leaves one published row with the exact name.
     *
     * @return void
     */
    public function testPluginReloadFromVersion100LeavesOneRow(): void
    {
        $plugin = new Plugin();
        $plugin->setName('Mautic Housekeeping');
        $plugin->setBundle('HousekeepingBundle');
        $plugin->setVersion('1.0.0');
        $this->em->persist($plugin);

        $this->createIntegration($plugin, 'housekeeping', true);
        $exactRow = $this->createIntegration($plugin, 'Housekeeping', false);
        $this->em->flush();

        $exactRowId = DatabaseValue::toInt($exactRow->getId());

        $this->testSymfonyCommand('mautic:plugins:reload');

        $rows = $this->em->getConnection()->fetchAllAssociative(
            'SELECT id, name, is_published FROM '.MAUTIC_TABLE_PREFIX.'plugin_integration_settings WHERE LOWER(name) = ?',
            ['housekeeping']
        );

        $this->assertCount(1, $rows);
        $this->assertSame($exactRowId, DatabaseValue::toInt($rows[0]['id']));
        $this->assertSame('Housekeeping', DatabaseValue::toText($rows[0]['name']));
        $this->assertTrue(DatabaseValue::toFlag($rows[0]['is_published']));
    }

    /**
     * A plugin update changes the tables Mautic uses when Mautic gives the migrations an empty prefix, as it does for a prefix set in config/local.php.
     *
     * @return void
     */
    public function testUpdateChangesThePrefixedTablesWhenMauticGivesNoPrefix(): void
    {
        $plugin = new Plugin();
        $plugin->setName('Mautic Housekeeping');
        $plugin->setBundle('HousekeepingBundle');
        $plugin->setVersion('1.0.0');
        $this->em->persist($plugin);
        $this->createIntegration($plugin, 'housekeeping', true);
        $this->em->flush();

        $connection = $this->em->getConnection();
        $connection->executeStatement('DROP TABLE '.MAUTIC_TABLE_PREFIX.CleanedEmail::TABLE);

        (new PluginDatabase($this->em, $connection, ''))->onPluginUpdate($plugin);

        $this->assertSame(
            [MAUTIC_TABLE_PREFIX.CleanedEmail::TABLE],
            array_values(array_filter($connection->createSchemaManager()->listTableNames(), static fn (string $tableName): bool => str_ends_with($tableName, CleanedEmail::TABLE)))
        );
        $this->assertSame(
            ['Housekeeping'],
            $connection->fetchFirstColumn('SELECT name FROM '.MAUTIC_TABLE_PREFIX.'plugin_integration_settings WHERE LOWER(name) = ?', ['housekeeping'])
        );
    }

    /**
     * Adds an integration row of the plugin, saved with the next flush.
     *
     * @param Plugin $plugin      the plugin the row belongs to
     * @param string $name        the row's name
     * @param bool   $isPublished whether the row is published
     *
     * @return Integration the row
     */
    private function createIntegration(Plugin $plugin, string $name, bool $isPublished): Integration
    {
        $integration = new Integration();
        $integration->setPlugin($plugin);
        $integration->setName($name);
        $integration->setIsPublished($isPublished);
        $this->em->persist($integration);

        return $integration;
    }
}
