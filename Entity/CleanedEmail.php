<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;

/**
 * An email whose email_stats rows the --email-stats cleanup deleted, so sending it again would reach contacts who already got it.
 */
class CleanedEmail
{
    public const TABLE = 'housekeeping_cleaned_emails';

    /**
     * Records an email whose email_stats rows were deleted.
     *
     * @param int                $emailId   the email's ID
     * @param \DateTimeInterface $dateAdded when its rows were first deleted
     */
    public function __construct(
        private int $emailId,
        private \DateTimeInterface $dateAdded,
    ) {
    }

    /**
     * Maps the entity to its table, one row per email.
     *
     * @param ORM\ClassMetadata<self> $metadata the entity's metadata
     *
     * @return void
     */
    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);
        $builder->setTable(self::TABLE);
        $builder->createField('emailId', 'integer')
            ->columnName('email_id')
            ->makePrimaryKey()
            ->option('unsigned', true)
            ->build();
        $builder->addNamedField('dateAdded', 'datetime', 'date_added');
    }

    /**
     * Gets the ID of the email whose rows were deleted.
     *
     * @return int the email's ID
     */
    public function getEmailId(): int
    {
        return $this->emailId;
    }

    /**
     * Gets when the email's rows were first deleted.
     *
     * @return \DateTimeInterface the date and time of the first cleanup
     */
    public function getDateAdded(): \DateTimeInterface
    {
        return $this->dateAdded;
    }
}
