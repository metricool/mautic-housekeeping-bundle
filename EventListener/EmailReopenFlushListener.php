<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\EventListener;

use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Mautic\EmailBundle\Entity\Email;
use MauticPlugin\HousekeepingBundle\DTO\EmailPublishState;
use MauticPlugin\HousekeepingBundle\Service\EmailReopenGuard;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Stops a flush that lets a segment email send again after the cleanup deleted rows of its family, when the write skips Mautic's email events:
 * the API v2 of API Platform persists and flushes emails directly. A rejected flush writes nothing.
 * Saves through Mautic's email model meet the email events' check first, so this one rejects with an HTTP 422 by default, which API v2 answers with the message.
 */
class EmailReopenFlushListener
{
    /**
     * Sets up the listener on the guard.
     *
     * @param EmailReopenGuard $guard          decides whether the change is rejected
     * @param string           $rejectionClass the exception that rejects the flush, an HTTP 422 by default
     */
    public function __construct(
        private readonly EmailReopenGuard $guard,
        private readonly string $rejectionClass = UnprocessableEntityHttpException::class,
    ) {
    }

    /**
     * Checks every email the flush inserts or updates, before Doctrine writes anything.
     *
     * @param OnFlushEventArgs $args the flush
     *
     * @return void
     *
     * @throws \Exception the rejection, with the guard's message
     */
    public function onFlush(OnFlushEventArgs $args): void
    {
        $unitOfWork = $args->getObjectManager()->getUnitOfWork();
        $now        = new \DateTimeImmutable();

        foreach ($unitOfWork->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof Email) {
                $this->rejectReopen($entity, new EmailPublishState(false, null), $now);
            }
        }

        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            if ($entity instanceof Email) {
                $this->rejectReopen($entity, $this->stateBefore($entity, $unitOfWork->getEntityChangeSet($entity)), $now);
            }
        }
    }

    /**
     * Checks an email again inside the flush's transaction, just before its update, with the family's email rows locked,
     * so a save that read the email while the cleanup deleted rows of its family fails instead of publishing it.
     * The rejection rolls back the flush, and Doctrine closes the entity manager.
     *
     * @param PreUpdateEventArgs $args the update
     *
     * @return void
     *
     * @throws \Exception the rejection, with the guard's message
     */
    public function preUpdate(PreUpdateEventArgs $args): void
    {
        $email = $args->getObject();

        if ($email instanceof Email) {
            $this->rejectLockedReopen($email, $this->stateBefore($email, $args->getEntityChangeSet()));
        }
    }

    /**
     * Checks a new email again inside the flush's transaction, just after its insert, with the family's email rows locked,
     * so a new published translation whose parent the cleanup was cleaning fails. The rejection rolls back the insert.
     *
     * @param PostPersistEventArgs $args the insert
     *
     * @return void
     *
     * @throws \Exception the rejection, with the guard's message
     */
    public function postPersist(PostPersistEventArgs $args): void
    {
        $email = $args->getObject();

        if ($email instanceof Email) {
            $this->rejectLockedReopen($email, new EmailPublishState(false, null));
        }
    }

    /**
     * Throws the guard's message when its locked check rejects the change.
     *
     * @param Email             $email  the email being written
     * @param EmailPublishState $before its fields before the change
     *
     * @return void
     *
     * @throws \Exception the rejection, with the guard's message
     */
    private function rejectLockedReopen(Email $email, EmailPublishState $before): void
    {
        $message = $this->guard->lockedRejectionMessageOf($email, $before, $this->guard->currentStateOf($email), new \DateTimeImmutable());

        if (null !== $message) {
            throw EmailReopenGuard::rejectionOf($message, $this->rejectionClass);
        }
    }

    /**
     * Throws the guard's message when it rejects the change.
     *
     * @param Email              $email  the email being written
     * @param EmailPublishState  $before its fields before the change
     * @param \DateTimeInterface $now    the time of the flush
     *
     * @return void
     *
     * @throws \Exception the rejection, with the guard's message
     */
    private function rejectReopen(Email $email, EmailPublishState $before, \DateTimeInterface $now): void
    {
        $message = $this->guard->rejectionMessageOf($email, $before, $this->guard->currentStateOf($email), $now);

        if (null !== $message) {
            throw EmailReopenGuard::rejectionOf($message, $this->rejectionClass);
        }
    }

    /**
     * Rebuilds an email's fields before the change from Doctrine's change set, keeping the current value of a field that did not change.
     *
     * @param Email                $email   the email being written
     * @param array<string, mixed> $changes each changed field, with its old and new value
     *
     * @return EmailPublishState the fields before the change
     */
    private function stateBefore(Email $email, array $changes): EmailPublishState
    {
        $current     = $this->guard->currentStateOf($email);
        $isPublished = is_array($changes['isPublished'] ?? null) ? true === ($changes['isPublished'][0] ?? null) : $current->isPublished;
        $publishDown = is_array($changes['publishDown'] ?? null) ? ($changes['publishDown'][0] ?? null) : $current->publishDown;

        return new EmailPublishState($isPublished, $publishDown instanceof \DateTimeInterface ? $publishDown : null);
    }
}
