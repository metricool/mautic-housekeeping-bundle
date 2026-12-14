<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Form\Extension;

use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Form\Type\EmailType;
use MauticPlugin\HousekeepingBundle\Service\EmailReopenGuard;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;

/**
 * Rejects, in the email form and the email API, a change that lets a segment email send again after the cleanup deleted rows of its family.
 */
final class EmailReopenFormExtension extends AbstractTypeExtension
{
    /**
     * Sets up the extension on the guard.
     *
     * @param EmailReopenGuard $guard decides whether the change is rejected
     */
    public function __construct(private readonly EmailReopenGuard $guard)
    {
    }

    /**
     * Names the form this extension adds to.
     *
     * @return iterable<class-string> the email form
     */
    public static function getExtendedTypes(): iterable
    {
        return [EmailType::class];
    }

    /**
     * Checks the submitted email once the form has written the changes to it.
     *
     * @param FormBuilderInterface<Email|null> $builder the form's builder
     * @param array<string, mixed>             $options the form's options
     *
     * @return void
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addEventListener(FormEvents::POST_SUBMIT, $this->rejectReopen(...));
    }

    /**
     * Adds the guard's message to the publish field the change touched, so the form is not saved.
     *
     * @param FormEvent $event the submitted form and its email
     *
     * @return void
     */
    public function rejectReopen(FormEvent $event): void
    {
        $email = $event->getData();

        if (!$email instanceof Email) {
            return;
        }

        $before  = $this->guard->storedStateOf($email);
        $after   = $this->guard->currentStateOf($email);
        $message = $this->guard->rejectionMessageOf($email, $before, $after, new \DateTimeImmutable());

        if (null === $message) {
            return;
        }

        $form  = $event->getForm();
        $field = $before->isPublished === $after->isPublished ? 'publishDown' : 'isPublished';
        ($form->has($field) ? $form->get($field) : $form)->addError(EmailReopenGuard::formErrorOf($message));
    }
}
