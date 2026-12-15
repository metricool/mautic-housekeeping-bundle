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

    private readonly string $tablePrefix;

    /**
     * Sets up the guard on the database, the plugin's state and the translator.
     *
     * @param Connection             $connection    reads the emails and their rows
     * @param EntityManagerInterface $entityManager gives the values an email has in the database before its changes are saved
     * @param Config                 $config        tells whether the plugin is published
     * @param TranslatorInterface    $translator    translates the message
     * @param string|null            $tablePrefix   Mautic's table prefix, or null for none
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly EntityManagerInterface $entityManager,
        private readonly Config $config,
        private readonly TranslatorInterface $translator,
        ?string $tablePrefix,
    ) {
        $this->tablePrefix = $tablePrefix ?? '';
    }

    /**
     * Reads the publish fields an email has in the database, before the changes not saved yet.
     * A new email has no original data, so it reads as unpublished without end: it could not send before.
     *
     * @param Email $email the email
     *
     * @return EmailPublishState the stored fields
     */
    public function storedStateOf(Email $email): EmailPublishState
    {
        $original    = $this->entityManager->getUnitOfWork()->getOriginalEntityData($email);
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
     * The family starts from the email and from the parents the change gives it, so a new variant or translation of a cleaned email counts too.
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
        return $this->messageOf($email, $before, $after, $now, false);
    }

    /**
     * Gets the same message inside the save's transaction, after locking the family's email rows, so the check cannot pass while the cleanup deletes rows of the family.
     * A cleanup batch locks the email rows of the stats it deletes until it commits, so the lock waits for that batch, and the record read after it is current.
     * Only the record is read: the cleanup records every email whose rows it deletes, and rows gone before the record existed were checked before the transaction.
     *
     * @param Email              $email  the email being saved
     * @param EmailPublishState  $before its fields before the change
     * @param EmailPublishState  $after  its fields after the change
     * @param \DateTimeInterface $now    the time of the change
     *
     * @return string|null the translated message, or null when the change is allowed
     */
    public function lockedRejectionMessageOf(Email $email, EmailPublishState $before, EmailPublishState $after, \DateTimeInterface $now): ?string
    {
        return $this->messageOf($email, $before, $after, $now, true);
    }

    /**
     * Builds the exception that stops a save with the guard's message: the rejection class when it is an exception, a RuntimeException otherwise.
     *
     * @param string $message        the guard's message
     * @param string $rejectionClass the exception class to throw
     *
     * @return \Exception the exception
     */
    public static function rejectionOf(string $message, string $rejectionClass): \Exception
    {
        if (is_a($rejectionClass, \Exception::class, true)) {
            return new $rejectionClass($message);
        }

        return new \RuntimeException($message);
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
     * Gets the message for a change, reading the family and its record with or without locks.
     *
     * @param Email              $email         the email being changed
     * @param EmailPublishState  $before        its fields before the change
     * @param EmailPublishState  $after         its fields after the change
     * @param \DateTimeInterface $now           the time of the change
     * @param bool               $isLockingRead true to lock the family's email rows and read only the record, with a shared lock
     *
     * @return string|null the translated message, or null when the change is allowed
     */
    private function messageOf(Email $email, EmailPublishState $before, EmailPublishState $after, \DateTimeInterface $now, bool $isLockingRead): ?string
    {
        if (self::SEGMENT_EMAIL !== $email->getEmailType() || $after->isClosedAt($now)) {
            return null;
        }

        if (!$before->isClosedAt($now) && !$after->hasLaterEndThan($before)) {
            return null;
        }

        $familyStart = $this->familyStartOf($email);

        if ([] === $familyStart || !$this->config->isPublished() || !$this->hasLostRows($this->familyIdsOf($familyStart, $isLockingRead), $isLockingRead)) {
            return null;
        }

        return $this->translator->trans(self::MESSAGE);
    }

    /**
     * Lists the IDs the family read starts from: the email's own, and those of the variant parent and the translation parent it has now, saved or not.
     * A parent not saved yet has no ID, so its own parents are followed in memory, as when two new related emails are saved in one flush.
     *
     * @param Email $email the email being changed
     *
     * @return list<int> the IDs, none for new emails without a saved parent
     */
    private function familyStartOf(Email $email): array
    {
        $ids     = [];
        $visited = [];
        $pending = [$email];

        while ([] !== $pending) {
            $member = array_pop($pending);

            if (in_array($member, $visited, true)) {
                continue;
            }

            $visited[] = $member;
            $id        = $member->getId();

            if (null !== $id && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }

            if ($member === $email || null === $id) {
                foreach ([$member->getVariantParent(), $member->getTranslationParent()] as $parent) {
                    if ($parent instanceof Email) {
                        $pending[] = $parent;
                    }
                }
            }
        }

        return $ids;
    }

    /**
     * Lists these emails and every email of their variant and translation families, following parents and children until none is new.
     *
     * @param non-empty-list<int> $familyStart   the IDs to start from
     * @param bool                $isLockingRead true to lock the rows read until the transaction ends
     *
     * @return non-empty-list<int> the family's email IDs
     */
    private function familyIdsOf(array $familyStart, bool $isLockingRead): array
    {
        $members = $familyStart;
        $next    = $familyStart;

        while ([] !== $next) {
            $rows = $this->connection->executeQuery(
                'SELECT id, variant_parent_id, translation_parent_id FROM '.$this->tablePrefix.'emails WHERE id IN (:ids) OR variant_parent_id IN (:ids) OR translation_parent_id IN (:ids)'.($isLockingRead ? ' FOR UPDATE' : ''),
                ['ids' => $next],
                ['ids' => ArrayParameterType::INTEGER]
            )->fetchAllAssociative();

            $next = [];

            foreach ($rows as $row) {
                foreach ([$row['id'], $row['variant_parent_id'], $row['translation_parent_id']] as $value) {
                    $relatedId = DatabaseValue::toNullableInt($value);

                    if (null !== $relatedId && !in_array($relatedId, $members, true)) {
                        $members[] = $relatedId;
                        $next[]    = $relatedId;
                    }
                }
            }
        }

        return $members;
    }

    /**
     * Tells whether an email of the family lost email_stats rows: the cleanup recorded it,
     * or it has fewer rows than its sent count, which Mautic lowers when a send fails and its row goes.
     *
     * @param non-empty-list<int> $familyIds     the family's email IDs
     * @param bool                $isLockingRead true to read only the record, with a shared lock
     *
     * @return bool true when rows of the family are gone
     */
    private function hasLostRows(array $familyIds, bool $isLockingRead): bool
    {
        $ids   = ['ids' => $familyIds];
        $types = ['ids' => ArrayParameterType::INTEGER];

        $recorded = $this->connection->executeQuery(
            'SELECT email_id FROM '.$this->tablePrefix.CleanedEmail::TABLE.' WHERE email_id IN (:ids) LIMIT 1'.($isLockingRead ? ' LOCK IN SHARE MODE' : ''),
            $ids,
            $types
        )->fetchOne();

        if (false !== $recorded || $isLockingRead) {
            return false !== $recorded;
        }

        return false !== $this->connection->executeQuery(
            'SELECT e.id FROM '.$this->tablePrefix.'emails e WHERE e.id IN (:ids) AND e.sent_count > (SELECT COUNT(*) FROM '.$this->tablePrefix.'email_stats s WHERE s.email_id = e.id) LIMIT 1',
            $ids,
            $types
        )->fetchOne();
    }
}
