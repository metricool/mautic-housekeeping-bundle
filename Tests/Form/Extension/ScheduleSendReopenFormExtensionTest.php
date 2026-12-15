<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Form\Extension;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\EmailBundle\Entity\Email;
use MauticPlugin\HousekeepingBundle\DTO\EmailPublishState;
use MauticPlugin\HousekeepingBundle\Form\Extension\ScheduleSendReopenFormExtension;
use MauticPlugin\HousekeepingBundle\Service\EmailReopenGuard;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\SubmitButton;
use Symfony\Component\Form\SubmitButtonBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class ScheduleSendReopenFormExtensionTest extends TestCase
{
    /**
     * Extends Mautic 7's Schedule send form, named as text so Mautic 5 loads the class.
     *
     * @return void
     */
    public function testExtendsTheScheduleSendForm(): void
    {
        $this->assertSame(['Mautic\EmailBundle\Form\Type\ScheduleSendType'], ScheduleSendReopenFormExtension::getExtendedTypes());
    }

    /**
     * Checks the schedule once the form is submitted.
     *
     * @return void
     */
    public function testListensAfterTheSubmit(): void
    {
        $builder = $this->createMock(FormBuilderInterface::class);
        $builder->expects($this->once())->method('addEventListener')->with(FormEvents::POST_SUBMIT, $this->callback(static fn (mixed $listener): bool => is_callable($listener)));

        $this->extensionOn($this->createStub(EmailReopenGuard::class), null, null)->buildForm($builder, []);
    }

    /**
     * Ignores a form whose data is not a list of fields.
     *
     * @return void
     */
    public function testIgnoresDataThatIsNoArray(): void
    {
        $guard = $this->createMock(EmailReopenGuard::class);
        $guard->expects($this->never())->method('rejectionMessageOf');

        $this->extensionOn($guard, '42', new Email())->rejectReopen(new FormEvent($this->createStub(FormInterface::class), null));
    }

    /**
     * Ignores a schedule outside a request.
     *
     * @return void
     */
    public function testIgnoresAScheduleOutsideARequest(): void
    {
        $guard = $this->createMock(EmailReopenGuard::class);
        $guard->expects($this->never())->method('rejectionMessageOf');

        $this->extensionOn($guard, null, new Email())->rejectReopen(new FormEvent($this->createStub(FormInterface::class), []));
    }

    /**
     * Ignores a request whose objectId is no number.
     *
     * @return void
     */
    public function testIgnoresAnObjectIdThatIsNoNumber(): void
    {
        $guard = $this->createMock(EmailReopenGuard::class);
        $guard->expects($this->never())->method('rejectionMessageOf');
        $requestStack = new RequestStack();
        $requestStack->push(new Request([], [], ['objectId' => 'new']));
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())->method('find');

        (new ScheduleSendReopenFormExtension($guard, $requestStack, $entityManager))->rejectReopen(new FormEvent($this->createStub(FormInterface::class), []));
    }

    /**
     * Ignores a request whose email does not exist.
     *
     * @return void
     */
    public function testIgnoresAMissingEmail(): void
    {
        $guard = $this->createMock(EmailReopenGuard::class);
        $guard->expects($this->never())->method('rejectionMessageOf');

        $this->extensionOn($guard, '42', null)->rejectReopen(new FormEvent($this->createStub(FormInterface::class), []));
    }

    /**
     * Checks a schedule as publishing the email with the end it got, and puts the message on the form.
     *
     * @return void
     */
    public function testChecksAScheduleAsPublishingWithItsEnd(): void
    {
        $email = new Email();
        $end   = new \DateTime('2026-12-30 10:00');
        $form  = $this->formWithButtons(null);
        $form->expects($this->once())->method('addError')->with($this->callback(static fn (FormError $error): bool => 'Rejected' === $error->getMessage()));

        $this->extensionOn($this->guardFor($email, new EmailPublishState(true, $end), 'Rejected'), '42', $email)
            ->rejectReopen(new FormEvent($form, ['publishUp' => new \DateTime('2026-12-20 10:00'), 'publishDown' => $end]));
    }

    /**
     * Checks a schedule whose end is no date as publishing the email without end, and adds no error when the guard allows it.
     *
     * @return void
     */
    public function testChecksAScheduleWithoutADateEndAsPublishingWithoutEnd(): void
    {
        $email = new Email();
        $form  = $this->formWithButtons(null);
        $form->expects($this->never())->method('addError');

        $this->extensionOn($this->guardFor($email, new EmailPublishState(true, null), null), '42', $email)
            ->rejectReopen(new FormEvent($form, ['publishDown' => '2026-12-30']));
    }

    /**
     * Checks a cancelled schedule as keeping the published state and clearing the end.
     *
     * @return void
     */
    public function testChecksACancelledScheduleAsClearingTheEnd(): void
    {
        $email  = new Email();
        $cancel = (new SubmitButtonBuilder('apply'))->getForm();
        $cancel->submit('');
        $form = $this->formWithButtons($cancel);
        $form->expects($this->once())->method('addError');

        $this->extensionOn($this->guardFor($email, new EmailPublishState(true, null), 'Rejected', true), '42', $email)
            ->rejectReopen(new FormEvent($form, ['publishDown' => new \DateTime('2026-12-30')]));
    }

    /**
     * Treats a cancel button that was not clicked as a schedule.
     *
     * @return void
     */
    public function testTreatsAnUnclickedCancelAsASchedule(): void
    {
        $email = new Email();
        $form  = $this->formWithButtons((new SubmitButtonBuilder('apply'))->getForm());

        $this->extensionOn($this->guardFor($email, new EmailPublishState(true, null), null), '42', $email)
            ->rejectReopen(new FormEvent($form, []));
    }

    /**
     * Treats a cancel field that is no button as a schedule.
     *
     * @return void
     */
    public function testTreatsACancelFieldThatIsNoButtonAsASchedule(): void
    {
        $email = new Email();
        $form  = $this->formWithButtons($this->createStub(FormInterface::class));

        $this->extensionOn($this->guardFor($email, new EmailPublishState(true, null), null), '42', $email)
            ->rejectReopen(new FormEvent($form, []));
    }

    /**
     * Treats buttons without a cancel as a schedule.
     *
     * @return void
     */
    public function testTreatsButtonsWithoutCancelAsASchedule(): void
    {
        $email   = new Email();
        $buttons = $this->createMock(FormInterface::class);
        $buttons->method('has')->with('apply')->willReturn(false);
        $buttons->expects($this->never())->method('get');
        $form = $this->createMock(FormInterface::class);
        $form->method('has')->with('buttons')->willReturn(true);
        $form->method('get')->with('buttons')->willReturn($buttons);

        $this->extensionOn($this->guardFor($email, new EmailPublishState(true, null), null), '42', $email)
            ->rejectReopen(new FormEvent($form, []));
    }

    /**
     * Builds a form with buttons holding this cancel, or without buttons when it is null.
     *
     * @param FormInterface<mixed>|SubmitButton|null $cancel the cancel button
     *
     * @return FormInterface<mixed>&\PHPUnit\Framework\MockObject\MockObject the form
     */
    private function formWithButtons(FormInterface|SubmitButton|null $cancel): FormInterface
    {
        $form = $this->createMock(FormInterface::class);

        if (null === $cancel) {
            $form->method('has')->with('buttons')->willReturn(false);
            $form->expects($this->never())->method('get');

            return $form;
        }

        $buttons = $this->createStub(FormInterface::class);
        $buttons->method('has')->willReturn(true);
        $buttons->method('get')->willReturn($cancel);
        $form->method('has')->with('buttons')->willReturn(true);
        $form->method('get')->with('buttons')->willReturn($buttons);

        return $form;
    }

    /**
     * Builds the extension on a request with this objectId, or none when it is null, and an entity manager that finds this email for ID 42.
     *
     * @param EmailReopenGuard $guard    the guard
     * @param string|null      $objectId the request's objectId, or null for no request
     * @param Email|null       $email    the email ID 42 finds, or null for none
     *
     * @return ScheduleSendReopenFormExtension the extension
     */
    private function extensionOn(EmailReopenGuard $guard, ?string $objectId, ?Email $email): ScheduleSendReopenFormExtension
    {
        $requestStack = new RequestStack();

        if (null !== $objectId) {
            $requestStack->push(new Request([], [], ['objectId' => $objectId]));
        }

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('find')->willReturnCallback(static fn (string $class, mixed $id): ?Email => Email::class === $class && 42 === $id ? $email : null);

        return new ScheduleSendReopenFormExtension($guard, $requestStack, $entityManager);
    }

    /**
     * Builds a guard that reads the email with an end on 2026-12-01, unpublished unless told otherwise, expects this state after the change and answers this message.
     *
     * @param Email             $email        the email of the window
     * @param EmailPublishState $after        the state the change must lead to
     * @param string|null       $message      the guard's answer
     * @param bool              $wasPublished whether the stored email is published
     *
     * @return EmailReopenGuard the guard
     */
    private function guardFor(Email $email, EmailPublishState $after, ?string $message, bool $wasPublished = false): EmailReopenGuard
    {
        $before = new EmailPublishState($wasPublished, new \DateTime('2026-12-01'));
        $guard  = $this->createMock(EmailReopenGuard::class);
        $guard->method('currentStateOf')->with($email)->willReturn($before);
        $guard->expects($this->once())->method('rejectionMessageOf')->with(
            $email,
            $before,
            $this->callback(static fn (EmailPublishState $state): bool => $state->isPublished === $after->isPublished && $state->publishDown === $after->publishDown),
            $this->isInstanceOf(\DateTimeInterface::class)
        )->willReturn($message);

        return $guard;
    }
}
