<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\EventListener;

use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Event\EmailEvent;
use MauticPlugin\HousekeepingBundle\DTO\EmailPublishState;
use MauticPlugin\HousekeepingBundle\EventListener\EmailReopenSubscriber;
use MauticPlugin\HousekeepingBundle\Service\EmailReopenGuard;
use PHPUnit\Framework\TestCase;

final class EmailReopenSubscriberTest extends TestCase
{
    /**
     * Listens to the event fired before an email is saved.
     *
     * @return void
     */
    public function testSubscribesToTheEmailPreSaveEvent(): void
    {
        $this->assertSame([EmailEvents::EMAIL_PRE_SAVE => 'onEmailPreSave'], EmailReopenSubscriber::getSubscribedEvents());
    }

    /**
     * Throws the rejection class with the guard's message, after asking the guard about the stored and current fields.
     *
     * @return void
     */
    public function testThrowsTheRejectionClassWithTheMessage(): void
    {
        $email      = new Email();
        $subscriber = new EmailReopenSubscriber($this->guardFor($email, 'Rejected'), \LogicException::class);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Rejected');

        $subscriber->onEmailPreSave(new EmailEvent($email));
    }

    /**
     * Throws a RuntimeException with the message when the rejection class does not exist, as on Mautic 5.
     *
     * @return void
     */
    public function testThrowsARuntimeExceptionWhenTheRejectionClassIsMissing(): void
    {
        $email      = new Email();
        $subscriber = new EmailReopenSubscriber($this->guardFor($email, 'Rejected'), 'Missing\RejectionClass');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Rejected');

        $subscriber->onEmailPreSave(new EmailEvent($email));
    }

    /**
     * Throws a RuntimeException when the rejection class is not an exception.
     *
     * @return void
     */
    public function testThrowsARuntimeExceptionWhenTheRejectionClassIsNoException(): void
    {
        $email      = new Email();
        $subscriber = new EmailReopenSubscriber($this->guardFor($email, 'Rejected'), \stdClass::class);

        $this->expectExceptionObject(new \RuntimeException('Rejected'));

        $subscriber->onEmailPreSave(new EmailEvent($email));
    }

    /**
     * Lets the save go on when the guard allows the change.
     *
     * @return void
     */
    public function testLetsTheSaveGoOnWhenTheGuardAllowsIt(): void
    {
        $email = new Email();

        (new EmailReopenSubscriber($this->guardFor($email, null), \LogicException::class))->onEmailPreSave(new EmailEvent($email));

        $this->addToAssertionCount(1);
    }

    /**
     * Builds a guard that answers this message for the email's stored and current fields, at the time of the save.
     *
     * @param Email       $email   the email being saved
     * @param string|null $message the guard's answer
     *
     * @return EmailReopenGuard the guard
     */
    private function guardFor(Email $email, ?string $message): EmailReopenGuard
    {
        $before = new EmailPublishState(false, null);
        $after  = new EmailPublishState(true, null);
        $start  = new \DateTimeImmutable();

        $guard = $this->createMock(EmailReopenGuard::class);
        $guard->expects($this->once())->method('storedStateOf')->with($email)->willReturn($before);
        $guard->expects($this->once())->method('currentStateOf')->with($email)->willReturn($after);
        $guard->expects($this->once())->method('rejectionMessageOf')
            ->with($email, $before, $after, $this->callback(static fn (\DateTimeInterface $now): bool => $now >= $start && $now <= new \DateTimeImmutable()))
            ->willReturn($message);

        return $guard;
    }
}
