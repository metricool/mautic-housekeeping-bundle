<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Form\Extension;

use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Form\Type\EmailType;
use MauticPlugin\HousekeepingBundle\DTO\EmailPublishState;
use MauticPlugin\HousekeepingBundle\Form\Extension\EmailReopenFormExtension;
use MauticPlugin\HousekeepingBundle\Service\EmailReopenGuard;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;

final class EmailReopenFormExtensionTest extends TestCase
{
    /**
     * Extends the email form.
     *
     * @return void
     */
    public function testExtendsTheEmailForm(): void
    {
        $this->assertSame([EmailType::class], EmailReopenFormExtension::getExtendedTypes());
    }

    /**
     * Checks the email once the form has written the submitted changes to it.
     *
     * @return void
     */
    public function testListensAfterTheSubmit(): void
    {
        $builder = $this->createMock(FormBuilderInterface::class);
        $builder->expects($this->once())->method('addEventListener')->with(FormEvents::POST_SUBMIT, $this->callback(static fn (mixed $listener): bool => is_callable($listener)));

        (new EmailReopenFormExtension($this->createStub(EmailReopenGuard::class)))->buildForm($builder, []);
    }

    /**
     * Ignores a form whose data is not an email.
     *
     * @return void
     */
    public function testIgnoresDataThatIsNoEmail(): void
    {
        $guard = $this->createMock(EmailReopenGuard::class);
        $guard->expects($this->never())->method('rejectionMessageOf');

        (new EmailReopenFormExtension($guard))->rejectReopen(new FormEvent($this->createStub(FormInterface::class), null));
    }

    /**
     * Adds no error when the guard allows the change.
     *
     * @return void
     */
    public function testAddsNoErrorWhenTheGuardAllowsTheChange(): void
    {
        $email = new Email();
        $form  = $this->createMock(FormInterface::class);
        $form->expects($this->never())->method('addError');
        $form->expects($this->never())->method('get');

        (new EmailReopenFormExtension($this->guardFor($email, false, true, null)))->rejectReopen(new FormEvent($form, $email));
    }

    /**
     * Puts the message on the published field when the change publishes the email.
     *
     * @return void
     */
    public function testPutsTheMessageOnThePublishedFieldWhenTheChangePublishes(): void
    {
        $email = new Email();

        (new EmailReopenFormExtension($this->guardFor($email, false, true, 'Rejected')))->rejectReopen(new FormEvent($this->formWithErrorOn('isPublished'), $email));
    }

    /**
     * Puts the message on the end field when the change keeps the published state and moves the end.
     *
     * @return void
     */
    public function testPutsTheMessageOnTheEndFieldWhenThePublishedStateStays(): void
    {
        $email = new Email();

        (new EmailReopenFormExtension($this->guardFor($email, true, true, 'Rejected')))->rejectReopen(new FormEvent($this->formWithErrorOn('publishDown'), $email));
    }

    /**
     * Puts the message on the form when it has no such field.
     *
     * @return void
     */
    public function testPutsTheMessageOnTheFormWithoutTheField(): void
    {
        $email = new Email();
        $form  = $this->createMock(FormInterface::class);
        $form->method('has')->with('isPublished')->willReturn(false);
        $form->expects($this->never())->method('get');
        $form->expects($this->once())->method('addError')->with($this->callback(static fn (FormError $error): bool => 'Rejected' === $error->getMessage()));

        (new EmailReopenFormExtension($this->guardFor($email, false, true, 'Rejected')))->rejectReopen(new FormEvent($form, $email));
    }

    /**
     * Builds a form whose field gets exactly one error with the message.
     *
     * @param string $field the field that gets the error
     *
     * @return FormInterface<mixed> the form
     */
    private function formWithErrorOn(string $field): FormInterface
    {
        $child = $this->createMock(FormInterface::class);
        $child->expects($this->once())->method('addError')->with($this->callback(static fn (FormError $error): bool => 'Rejected' === $error->getMessage()));

        $form = $this->createMock(FormInterface::class);
        $form->method('has')->with($field)->willReturn(true);
        $form->method('get')->with($field)->willReturn($child);
        $form->expects($this->never())->method('addError');

        return $form;
    }

    /**
     * Builds a guard that reads these published states before and after and answers this message.
     *
     * @param Email       $email        the submitted email
     * @param bool        $wasPublished whether the stored email is published
     * @param bool        $isPublished  whether the changed email is published
     * @param string|null $message      the guard's answer
     *
     * @return EmailReopenGuard the guard
     */
    private function guardFor(Email $email, bool $wasPublished, bool $isPublished, ?string $message): EmailReopenGuard
    {
        $before = new EmailPublishState($wasPublished, null);
        $after  = new EmailPublishState($isPublished, null);

        $guard = $this->createMock(EmailReopenGuard::class);
        $guard->method('storedStateOf')->with($email)->willReturn($before);
        $guard->method('currentStateOf')->with($email)->willReturn($after);
        $guard->expects($this->once())->method('rejectionMessageOf')->with($email, $before, $after, $this->isInstanceOf(\DateTimeInterface::class))->willReturn($message);

        return $guard;
    }
}
