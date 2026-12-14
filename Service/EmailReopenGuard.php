<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\EmailBundle\Entity\Email;
use MauticPlugin\HousekeepingBundle\DTO\EmailPublishState;
use MauticPlugin\HousekeepingBundle\Entity\CleanedEmail;
use MauticPlugin\HousekeepingBundle\Integration\Config;
use Symfony\Component\Form\FormError;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Rejects a change that lets a segment email send again after the cleanup deleted the email_stats rows of its family.
 * Mautic sends a segment email to the segment's contacts who have no email_stats row for it or for an email of its family,
 * so once rows are gone, sending again reaches contacts who already got it.
 */
class EmailReopenGuard
{
    public const MESSAGE = 'mautic.housekeeping.email.reopen_rejected';

    private const SEGMENT_EMAIL = 'list';

    /**
     * Sets up the guard on the database, the plugin's state and the translator.
     *
     * @param Connection             $connection    reads the emails and their rows
     * @param EntityManagerInterface $entityManager gives the values an email has in the database before its changes are saved
     * @param Config                 $config        tells whether the plugin is published
     * @param TranslatorInterface    $translator    translates the message
     * @param string                 $tablePrefix   Mautic's table prefix
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly EntityManagerInterface $entityManager,
        private readonly Config $config,
        private readonly TranslatorInterface $translator,
        private readonly string $tablePrefix,
    ) {
    }

    /**
     * Reads the publish fields an email has in the database, before the changes not saved yet. A new email gets its current fields.
     *
     * @param Email $email the email
     *
     * @return EmailPublishState the stored fields
     */
    public function storedStateOf(Email $email): EmailPublishState
    {
        $original = $this->entityManager->getUnitOfWork()->getOriginalEntityData($email);

        if ([] === $original) {
            return $this->currentStateOf($email);
        }

        $publishDown = $original['publishDown'] ?? null;

        return new EmailPublishState(true === ($original['isPublished'] ?? null), $publishDown instanceof \DateTimeInterface ? $publishDown : null);
    }

    /**
     * Reads the publish fields an email has now, its unsaved changes included, as Doctrine stores them.
     * Mautic 7's getPublishDown() hides the end of a segment email without "continue sending", while its broadcast query still reads the column.
     *
     * @param Email $email the email
     *
     * @return EmailPublishState the current fields
     */
    public function currentStateOf(Email $email): EmailPublishState
    {
        $metadata    = $this->entityManager->getClassMetadata(Email::class);
        $publishDown = $metadata->getFieldValue($email, 'publishDown');

        return new EmailPublishState(true === $metadata->getFieldValue($email, 'isPublished'), $publishDown instanceof \DateTimeInterface ? $publishDown : null);
    }

    /**
     * Gets the message that rejects a change of a segment email's publish fields, when the change lets it send again,
     * or later than its end, and the email or an email of its family lost email_stats rows.
     *
     * @param Email              $email  the email being changed
     * @param EmailPublishState  $before its stored fields
     * @param EmailPublishState  $after  its fields after the change
     * @param \DateTimeInterface $now    the time of the change
     *
     * @return string|null the translated message, or null when the change is allowed
     */
    public function rejectionMessageOf(Email $email, EmailPublishState $before, EmailPublishState $after, \DateTimeInterface $now): ?string
    {
        $emailId = $email->getId();

        if (null === $emailId || self::SEGMENT_EMAIL !== $email->getEmailType() || $after->isClosedAt($now)) {
            return null;
        }

        if (!$before->isClosedAt($now) && !$after->hasLaterEndThan($before)) {
            return null;
        }

        if (!$this->config->isPublished() || !$this->hasLostRows($this->familyIdsOf($emailId))) {
            return null;
        }

        return $this->translator->trans(self::MESSAGE);
    }

    /**
     * Builds the form error that carries a message, with a constraint violation as its cause, because Mautic's API reads the cause's code of every form error.
     *
     * @param string $message the guard's message
     *
     * @return FormError the error
     */
    public static function formErrorOf(string $message): FormError
    {
        return new FormError($message, null, [], null, new ConstraintViolation($message, null, [], null, '', null));
    }

    /**
     * Lists the email and every email of its variant and translation family, following parents and children until none is new.
     *
     * @param int $emailId the email to start from
     *
     * @return non-empty-list<int> the family's email IDs
     */
    private function familyIdsOf(int $emailId): array
    {
        $members = [$emailId => true];
        $next    = [$emailId];

        while ([] !== $next) {
            $rows = $this->connection->executeQuery(
                'SELECT id, variant_parent_id, translation_parent_id FROM '.$this->tablePrefix.'emails WHERE id IN (:ids) OR variant_parent_id IN (:ids) OR translation_parent_id IN (:ids)',
                ['ids' => $next],
                ['ids' => ArrayParameterType::INTEGER]
            )->fetchAllAssociative();

            $next = [];

            foreach ($rows as $row) {
                foreach ([$row['id'], $row['variant_parent_id'], $row['translation_parent_id']] as $value) {
                    $relatedId = DatabaseValue::toNullableInt($value);

                    if (null !== $relatedId && !isset($members[$relatedId])) {
                        $members[$relatedId] = true;
                        $next[]              = $relatedId;
                    }
                }
            }
        }

        return array_keys($members);
    }

    /**
     * Tells whether an email of the family lost email_stats rows: the cleanup recorded it,
     * or it has fewer rows than its sent count, which Mautic lowers when a send fails and its row goes.
     *
     * @param non-empty-list<int> $familyIds the family's email IDs
     *
     * @return bool true when rows of the family are gone
     */
    private function hasLostRows(array $familyIds): bool
    {
        $ids   = ['ids' => $familyIds];
        $types = ['ids' => ArrayParameterType::INTEGER];

        $recorded = $this->connection->executeQuery(
            'SELECT email_id FROM '.$this->tablePrefix.CleanedEmail::TABLE.' WHERE email_id IN (:ids) LIMIT 1',
            $ids,
            $types
        )->fetchOne();

        if (false !== $recorded) {
            return true;
        }

        return false !== $this->connection->executeQuery(
            'SELECT e.id FROM '.$this->tablePrefix.'emails e WHERE e.id IN (:ids) AND e.sent_count > (SELECT COUNT(*) FROM '.$this->tablePrefix.'email_stats s WHERE s.email_id = e.id) LIMIT 1',
            $ids,
            $types
        )->fetchOne();
    }
}
