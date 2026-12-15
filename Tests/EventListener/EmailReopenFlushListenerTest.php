<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\UnitOfWork;
use Mautic\EmailBundle\Entity\Email;
use MauticPlugin\HousekeepingBundle\DTO\EmailPublishState;
use MauticPlugin\HousekeepingBundle\EventListener\EmailReopenFlushListener;
use MauticPlugin\HousekeepingBundle\Service\EmailReopenGuard;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final class EmailReopenFlushListenerTest extends TestCase
{
    /**
     * Checks a new email as unpublished before the flush, and throws the guard's message as the rejection class.
     *
     * @return void
     */
    public function testRejectsAnInsertedEmailAsUnpublishedBefore(): void
    {
        $email = new Email();
        $guard = $this->guardAnswering($email, 'rejectionMessageOf', new EmailPublishState(false, null), 'Rejected');

        $this->expectExceptionObject(new \LogicException('Rejected'));

        (new EmailReopenFlushListener($guard, \LogicException::class))->onFlush($this->flushOf([$email, new \stdClass()], [], []));
    }

    /**
     * Rebuilds an updated email's fields before the flush from the change set, and lets the flush go on when the guard allows it.
     *
     * @return void
     */
    public function testChecksAnUpdatedEmailWithItsOldFields(): void
    {
        $email   = new Email();
        $oldEnd  = new \DateTime('2026-12-01');
        $guard   = $this->guardAnswering($email, 'rejectionMessageOf', new EmailPublishState(false, $oldEnd), null);
        $changes = ['isPublished' => [false, true], 'publishDown' => [$oldEnd, null]];

        (new EmailReopenFlushListener($guard, \LogicException::class))->onFlush($this->flushOf([], [$email, new \stdClass()], $changes));
    }

    /**
     * Keeps the current value of a field the change set does not hold, and reads an old end that is no date as none.
     *
     * @return void
     */
    public function testKeepsTheCurrentValueOfAnUnchangedField(): void
    {
        $email = new Email();
        $guard = $this->guardAnswering($email, 'rejectionMessageOf', new EmailPublishState(true, null), null);

        (new EmailReopenFlushListener($guard, \LogicException::class))->onFlush($this->flushOf([], [$email], ['publishDown' => ['2026-12-01', null]]));
    }

    /**
     * Throws the guard's message for an updated email.
     *
     * @return void
     */
    public function testRejectsAnUpdatedEmail(): void
    {
        $email = new Email();
        $guard = $this->guardAnswering($email, 'rejectionMessageOf', new EmailPublishState(false, null), 'Rejected');

        $this->expectExceptionObject(new \LogicException('Rejected'));

        (new EmailReopenFlushListener($guard, \LogicException::class))->onFlush($this->flushOf([], [$email], ['isPublished' => [false, true]]));
    }

    /**
     * Checks an email again just before its update with the locked check, and throws its message.
     *
     * @return void
     */
    public function testRejectsAnUpdateWithTheLockedCheck(): void
    {
        $email   = new Email();
        $guard   = $this->guardAnswering($email, 'lockedRejectionMessageOf', new EmailPublishState(false, null), 'Rejected');
        $changes = ['isPublished' => [false, true]];

        $this->expectExceptionObject(new \LogicException('Rejected'));

        (new EmailReopenFlushListener($guard, \LogicException::class))->preUpdate(new PreUpdateEventArgs($email, $this->createStub(EntityManagerInterface::class), $changes));
    }

    /**
     * Lets an update go on when the locked check allows it.
     *
     * @return void
     */
    public function testLetsAnUpdateGoOnWhenTheLockedCheckAllowsIt(): void
    {
        $email   = new Email();
        $guard   = $this->guardAnswering($email, 'lockedRejectionMessageOf', new EmailPublishState(false, null), null);
        $changes = ['isPublished' => [false, true]];

        (new EmailReopenFlushListener($guard, \LogicException::class))->preUpdate(new PreUpdateEventArgs($email, $this->createStub(EntityManagerInterface::class), $changes));
    }

    /**
     * Checks a new email again just after its insert with the locked check, as unpublished before, and throws an HTTP 422 by default.
     *
     * @return void
     */
    public function testRejectsAnInsertWithTheLockedCheckAsAnHttp422(): void
    {
        $email = new Email();
        $guard = $this->guardAnswering($email, 'lockedRejectionMessageOf', new EmailPublishState(false, null), 'Rejected');

        $this->expectExceptionObject(new UnprocessableEntityHttpException('Rejected'));

        (new EmailReopenFlushListener($guard))->postPersist(new PostPersistEventArgs($email, $this->createStub(EntityManagerInterface::class)));
    }

    /**
     * Lets an insert go on when the locked check allows it.
     *
     * @return void
     */
    public function testLetsAnInsertGoOnWhenTheLockedCheckAllowsIt(): void
    {
        $email = new Email();
        $guard = $this->guardAnswering($email, 'lockedRejectionMessageOf', new EmailPublishState(false, null), null);

        (new EmailReopenFlushListener($guard))->postPersist(new PostPersistEventArgs($email, $this->createStub(EntityManagerInterface::class)));
    }

    /**
     * Leaves the insert of another entity alone.
     *
     * @return void
     */
    public function testIgnoresTheInsertOfAnotherEntity(): void
    {
        $guard = $this->createMock(EmailReopenGuard::class);
        $guard->expects($this->never())->method('lockedRejectionMessageOf');

        (new EmailReopenFlushListener($guard))->postPersist(new PostPersistEventArgs(new \stdClass(), $this->createStub(EntityManagerInterface::class)));
    }

    /**
     * Leaves the update of another entity alone.
     *
     * @return void
     */
    public function testIgnoresTheUpdateOfAnotherEntity(): void
    {
        $guard = $this->createMock(EmailReopenGuard::class);
        $guard->expects($this->never())->method('lockedRejectionMessageOf');
        $changes = [];

        (new EmailReopenFlushListener($guard))->preUpdate(new PreUpdateEventArgs(new \stdClass(), $this->createStub(EntityManagerInterface::class), $changes));
    }

    /**
     * Builds a flush whose unit of work holds these insertions and updates, every update with this change set.
     *
     * @param list<object>         $insertions the inserted entities
     * @param list<object>         $updates    the updated entities
     * @param array<string, mixed> $changes    each update's change set
     *
     * @return OnFlushEventArgs the flush
     */
    private function flushOf(array $insertions, array $updates, array $changes): OnFlushEventArgs
    {
        $unitOfWork = $this->createStub(UnitOfWork::class);
        $unitOfWork->method('getScheduledEntityInsertions')->willReturn($insertions);
        $unitOfWork->method('getScheduledEntityUpdates')->willReturn($updates);
        $unitOfWork->method('getEntityChangeSet')->willReturn($changes);

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);

        return new OnFlushEventArgs($entityManager);
    }

    /**
     * Builds a guard whose current fields of the email are published without end, and whose check answers this message once for these fields before.
     *
     * @param Email             $email   the email being flushed
     * @param string            $method  the check the listener must call
     * @param EmailPublishState $before  the fields before the flush the check must get
     * @param string|null       $message the check's answer
     *
     * @return EmailReopenGuard the guard
     */
    private function guardAnswering(Email $email, string $method, EmailPublishState $before, ?string $message): EmailReopenGuard
    {
        $after = new EmailPublishState(true, null);
        $guard = $this->createMock(EmailReopenGuard::class);
        $guard->method('currentStateOf')->with($email)->willReturn($after);
        $guard->expects($this->once())->method($method)->with(
            $email,
            $this->callback(static fn (EmailPublishState $state): bool => $state->isPublished === $before->isPublished && $state->publishDown === $before->publishDown),
            $after,
            $this->isInstanceOf(\DateTimeInterface::class)
        )->willReturn($message);

        return $guard;
    }
}
