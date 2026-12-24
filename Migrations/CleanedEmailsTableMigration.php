<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Mautic\IntegrationsBundle\Migration\AbstractMigration;
use MauticPlugin\HousekeepingBundle\Entity\CleanedEmail;

/**
 * Creates the table of emails whose email_stats rows the cleanup deleted, on an update from a version without it.
 */
class CleanedEmailsTableMigration extends AbstractMigration
{
    /**
     * Tells whether the table is missing.
     *
     * @param Schema $schema the database schema before the update
     *
     * @return bool true when the table does not exist yet
     */
    protected function isApplicable(Schema $schema): bool
    {
        return !$schema->hasTable($this->cleanedEmailsTableName());
    }

    /**
     * Creates the table as the entity maps it.
     *
     * @return void
     */
    protected function up(): void
    {
        $this->addSql(sprintf(
            'CREATE TABLE %s (email_id INT UNSIGNED NOT NULL, date_added DATETIME NOT NULL, PRIMARY KEY(email_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB ROW_FORMAT = DYNAMIC',
            $this->cleanedEmailsTableName()
        ));
    }

    /**
     * Returns the table's name as Doctrine maps it, because Mautic can give a migration an empty prefix when the tables have one.
     *
     * @return string the table's name, with its prefix
     */
    private function cleanedEmailsTableName(): string
    {
        return $this->entityManager->getClassMetadata(CleanedEmail::class)->getTableName();
    }
}
