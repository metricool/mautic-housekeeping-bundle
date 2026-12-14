<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\EventListener;

use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Event\EmailEvent;
use MauticPlugin\HousekeepingBundle\Service\EmailReopenGuard;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Stops the save of a change that lets a segment email send again after the cleanup deleted rows of its family,
 * when the change comes from outside the email form: the publish toggle of the email list and the email page, or any other code.
 */
class EmailReopenSubscriber implements EventSubscriberInterface
{
    public const REJECTION_CLASS = 'Mautic\CoreBundle\Exception\RecordCanNotUnpublishException';

    /**
     * Sets up the subscriber on the guard.
     *
     * @param EmailReopenGuard $guard          decides whether the change is rejected
     * @param string           $rejectionClass the exception that rejects the save. Mautic 7's publish toggle shows its message as an error notice.
     *                                         Mautic 5 has no such exception and gets a RuntimeException, so the save still stops
     */
    public function __construct(
        private readonly EmailReopenGuard $guard,
        private readonly string $rejectionClass = self::REJECTION_CLASS,
    ) {
    }

    /**
     * Listens to the save of emails.
     *
     * @return array<string, string> the event and the method that handles it
     */
    public static function getSubscribedEvents(): array
    {
        return [EmailEvents::EMAIL_PRE_SAVE => 'onEmailPreSave'];
    }

    /**
     * Throws the guard's message before the email is saved, when the guard rejects the change.
     *
     * @param EmailEvent $event the email about to be saved
     *
     * @return void
     *
     * @throws \Exception the rejection, with the guard's message
     */
    public function onEmailPreSave(EmailEvent $event): void
    {
        $email   = $event->getEmail();
        $message = $this->guard->rejectionMessageOf($email, $this->guard->storedStateOf($email), $this->guard->currentStateOf($email), new \DateTimeImmutable());

        if (null === $message) {
            return;
        }

        $rejectionClass = $this->rejectionClass;

        if (is_a($rejectionClass, \Exception::class, true)) {
            throw new $rejectionClass($message);
        }

        throw new \RuntimeException($message);
    }
}
