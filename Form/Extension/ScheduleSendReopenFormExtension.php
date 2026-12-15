<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Form\Extension;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\EmailBundle\Entity\Email;
use MauticPlugin\HousekeepingBundle\DTO\EmailPublishState;
use MauticPlugin\HousekeepingBundle\Service\EmailReopenGuard;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\ClickableInterface;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Rejects, in the Schedule send window of Mautic 7, a schedule or a cancelled schedule that lets a segment email send again
 * after the cleanup deleted rows of its family. The window saves the email without the email form, so it needs its own check.
 */
final class ScheduleSendReopenFormExtension extends AbstractTypeExtension
{
    public const SCHEDULE_SEND_TYPE = 'Mautic\EmailBundle\Form\Type\ScheduleSendType';

    /**
     * Sets up the extension on the guard, the request and the entity manager.
     *
     * @param EmailReopenGuard       $guard         decides whether the change is rejected
     * @param RequestStack           $requestStack  gives the ID of the email the window belongs to
     * @param EntityManagerInterface $entityManager reads that email
     */
    public function __construct(
        private readonly EmailReopenGuard $guard,
        private readonly RequestStack $requestStack,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Names the form this extension adds to. Mautic 5 has no such form, so the extension is never used there.
     *
     * @return iterable<string> the Schedule send form
     */
    public static function getExtendedTypes(): iterable
    {
        return [self::SCHEDULE_SEND_TYPE];
    }

    /**
     * Checks the submitted schedule before the window saves it.
     *
     * @param FormBuilderInterface<array<string, mixed>|null> $builder the form's builder
     * @param array<string, mixed>                            $options the form's options
     *
     * @return void
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addEventListener(FormEvents::POST_SUBMIT, $this->rejectReopen(...));
    }

    /**
     * Adds the guard's message to the window's form, so the schedule is not saved.
     * Scheduling publishes the email with the end it got, or none. Cancelling clears both dates and keeps its published state.
     *
     * @param FormEvent $event the submitted form and its schedule
     *
     * @return void
     */
    public function rejectReopen(FormEvent $event): void
    {
        $schedule = $event->getData();
        $email    = $this->scheduledEmail();

        if (!is_array($schedule) || null === $email) {
            return;
        }

        $form        = $event->getForm();
        $before      = $this->guard->currentStateOf($email);
        $publishDown = $schedule['publishDown'] ?? null;
        $after       = $this->isCancelClicked($form)
            ? new EmailPublishState($before->isPublished, null)
            : new EmailPublishState(true, $publishDown instanceof \DateTimeInterface ? $publishDown : null);
        $message = $this->guard->rejectionMessageOf($email, $before, $after, new \DateTimeImmutable());

        if (null !== $message) {
            $form->addError(EmailReopenGuard::formErrorOf($message));
        }
    }

    /**
     * Reads the email of the window from the request's objectId.
     *
     * @return Email|null the email, or null when the request names none
     */
    private function scheduledEmail(): ?Email
    {
        $objectId = $this->requestStack->getCurrentRequest()?->attributes->get('objectId');

        if (!is_numeric($objectId)) {
            return null;
        }

        return $this->entityManager->find(Email::class, (int) $objectId);
    }

    /**
     * Tells whether the window's cancel button sent the form.
     *
     * @param FormInterface<mixed> $form the window's form
     *
     * @return bool true when the schedule is being cancelled
     */
    private function isCancelClicked(FormInterface $form): bool
    {
        if (!$form->has('buttons') || !$form->get('buttons')->has('apply')) {
            return false;
        }

        $button = $form->get('buttons')->get('apply');

        return $button instanceof ClickableInterface && $button->isClicked();
    }
}
