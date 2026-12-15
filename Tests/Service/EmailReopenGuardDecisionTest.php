<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\UnitOfWork;
use Mautic\EmailBundle\Entity\Email;
use MauticPlugin\HousekeepingBundle\DTO\EmailPublishState;
use MauticPlugin\HousekeepingBundle\Integration\Config;
use MauticPlugin\HousekeepingBundle\Service\EmailReopenGuard;
use MauticPlugin\HousekeepingBundle\Tests\Support\ScriptedConnection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Contracts\Translation\TranslatorInterface;

final class EmailReopenGuardDecisionTest extends TestCase
{
    use ScriptedConnection;

    private const NOW        = '2026-12-14 12:00:00';
    private const FAMILY_SQL = 'SELECT id, variant_parent_id, translation_parent_id FROM prefix_emails WHERE id IN (:ids) OR variant_parent_id IN (:ids) OR translation_parent_id IN (:ids)';
    private const RECORD_SQL = 'SELECT email_id FROM prefix_housekeeping_cleaned_emails WHERE email_id IN (:ids) LIMIT 1';
    private const COUNT_SQL  = 'SELECT e.id FROM prefix_emails e WHERE e.id IN (:ids) AND e.sent_count > (SELECT COUNT(*) FROM prefix_email_stats s WHERE s.email_id = e.id) LIMIT 1';
    private const IDS_TYPE   = ['ids' => ArrayParameterType::INTEGER];

    /**
     * Allows a change of a new email without parents without reading the database or the plugin's state.
     *
     * @return void
     */
    public function testAllowsANewEmailWithoutParentsWithoutReadingAnything(): void
    {
        $guard = $this->guardOn($this->scriptedConnection([], 0, 0, 0), null);

        $this->assertNull($guard->rejectionMessageOf($this->segmentEmail(null), $this->closed(), $this->open(), $this->now()));
    }

    /**
     * Allows a template email, which campaigns send, without reading the database or the plugin's state.
     *
     * @return void
     */
    public function testAllowsATemplateEmail(): void
    {
        $email = $this->segmentEmail(10);
        $email->setEmailType('template');
        $guard = $this->guardOn($this->scriptedConnection([], 0, 0, 0), null);

        $this->assertNull($guard->rejectionMessageOf($email, $this->closed(), $this->open(), $this->now()));
    }

    /**
     * Allows a change that leaves the email closed.
     *
     * @return void
     */
    public function testAllowsAChangeThatLeavesTheEmailClosed(): void
    {
        $guard = $this->guardOn($this->scriptedConnection([], 0, 0, 0), null);

        $this->assertNull($guard->rejectionMessageOf($this->segmentEmail(10), $this->closed(), new EmailPublishState(true, new \DateTimeImmutable('2026-12-13')), $this->now()));
    }

    /**
     * Allows a change of an open email whose end does not move later.
     *
     * @return void
     */
    public function testAllowsAnOpenEmailWhoseEndDoesNotMoveLater(): void
    {
        $guard = $this->guardOn($this->scriptedConnection([], 0, 0, 0), null);
        $end   = new EmailPublishState(true, new \DateTimeImmutable('2026-12-20'));

        $this->assertNull($guard->rejectionMessageOf($this->segmentEmail(10), $end, new EmailPublishState(true, new \DateTimeImmutable('2026-12-18')), $this->now()));
    }

    /**
     * Allows a reopen while the plugin is unpublished, without reading the database.
     *
     * @return void
     */
    public function testAllowsAReopenWhileThePluginIsUnpublished(): void
    {
        $guard = $this->guardOn($this->scriptedConnection([], 0, 0, 0), false);

        $this->assertNull($guard->rejectionMessageOf($this->segmentEmail(10), $this->closed(), $this->open(), $this->now()));
    }

    /**
     * Rejects a reopen when the cleanup recorded an email of the family, found by following parents and children until none is new, without counting rows.
     *
     * @return void
     */
    public function testRejectsAReopenWhenAnEmailOfTheFamilyIsRecorded(): void
    {
        $connection = $this->scriptedConnection([
            ...$this->familyCalls(),
            ['query', self::RECORD_SQL, ['ids' => [10, 5, 11, 3]], self::IDS_TYPE, '3'],
        ], 0, 0, 0);

        $this->assertSame('Rejected', $this->guardOn($connection, true)->rejectionMessageOf($this->segmentEmail(10), $this->closed(), $this->open(), $this->now()));
    }

    /**
     * Rejects a reopen when an email of the family has fewer rows than its sent count and none is recorded.
     *
     * @return void
     */
    public function testRejectsAReopenWhenAnEmailHasFewerRowsThanItsSentCount(): void
    {
        $connection = $this->scriptedConnection([
            ...$this->familyCalls(),
            ['query', self::RECORD_SQL, ['ids' => [10, 5, 11, 3]], self::IDS_TYPE, false],
            ['query', self::COUNT_SQL, ['ids' => [10, 5, 11, 3]], self::IDS_TYPE, '11'],
        ], 0, 0, 0);

        $this->assertSame('Rejected', $this->guardOn($connection, true)->rejectionMessageOf($this->segmentEmail(10), $this->closed(), $this->open(), $this->now()));
    }

    /**
     * Allows a reopen when no email of the family is recorded and each keeps as many rows as its sent count.
     *
     * @return void
     */
    public function testAllowsAReopenWhenNoRowWent(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::FAMILY_SQL, ['ids' => [10]], self::IDS_TYPE, [['id' => '10', 'variant_parent_id' => null, 'translation_parent_id' => null]]],
            ['query', self::RECORD_SQL, ['ids' => [10]], self::IDS_TYPE, false],
            ['query', self::COUNT_SQL, ['ids' => [10]], self::IDS_TYPE, false],
        ], 0, 0, 0);

        $this->assertNull($this->guardOn($connection, true)->rejectionMessageOf($this->segmentEmail(10), $this->closed(), $this->open(), $this->now()));
    }

    /**
     * Reads Mautic's plain table names when the tables have no prefix.
     *
     * @return void
     */
    public function testReadsThePlainTablesWithoutAPrefix(): void
    {
        $connection = $this->scriptedConnection([
            ['query', str_replace('prefix_', '', self::FAMILY_SQL), ['ids' => [10]], self::IDS_TYPE, [['id' => '10', 'variant_parent_id' => null, 'translation_parent_id' => null]]],
            ['query', str_replace('prefix_', '', self::RECORD_SQL), ['ids' => [10]], self::IDS_TYPE, false],
            ['query', str_replace('prefix_', '', self::COUNT_SQL), ['ids' => [10]], self::IDS_TYPE, '10'],
        ], 0, 0, 0);

        $this->assertSame('Rejected', $this->guardOn($connection, true, null)->rejectionMessageOf($this->segmentEmail(10), $this->closed(), $this->open(), $this->now()));
    }

    /**
     * Rejects a later end for an open email that lost rows.
     *
     * @return void
     */
    public function testRejectsALaterEndForAnOpenEmailThatLostRows(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::FAMILY_SQL, ['ids' => [10]], self::IDS_TYPE, [['id' => '10', 'variant_parent_id' => null, 'translation_parent_id' => null]]],
            ['query', self::RECORD_SQL, ['ids' => [10]], self::IDS_TYPE, '10'],
        ], 0, 0, 0);
        $before = new EmailPublishState(true, new \DateTimeImmutable('2026-12-20'));

        $this->assertSame('Rejected', $this->guardOn($connection, true)->rejectionMessageOf($this->segmentEmail(10), $before, new EmailPublishState(true, new \DateTimeImmutable('2026-12-30')), $this->now()));
    }

    /**
     * Rejects publishing a new variant of a recorded email, starting the family from its parent.
     *
     * @return void
     */
    public function testRejectsANewVariantOfARecordedEmail(): void
    {
        $variant = $this->segmentEmail(null);
        $variant->setVariantParent($this->segmentEmail(5));
        $connection = $this->scriptedConnection([
            ['query', self::FAMILY_SQL, ['ids' => [5]], self::IDS_TYPE, [['id' => '5', 'variant_parent_id' => null, 'translation_parent_id' => null]]],
            ['query', self::RECORD_SQL, ['ids' => [5]], self::IDS_TYPE, '5'],
        ], 0, 0, 0);

        $this->assertSame('Rejected', $this->guardOn($connection, true)->rejectionMessageOf($variant, $this->closed(), $this->open(), $this->now()));
    }

    /**
     * Starts the family from the email and from the translation parent the change gives it, which the stored family does not hold yet.
     *
     * @return void
     */
    public function testStartsTheFamilyFromAParentTheChangeSets(): void
    {
        $email = $this->segmentEmail(10);
        $email->setTranslationParent($this->segmentEmail(3));
        $connection = $this->scriptedConnection([
            ['query', self::FAMILY_SQL, ['ids' => [10, 3]], self::IDS_TYPE, [
                ['id' => '10', 'variant_parent_id' => null, 'translation_parent_id' => '3'],
                ['id' => '3', 'variant_parent_id' => null, 'translation_parent_id' => null],
            ]],
            ['query', self::RECORD_SQL, ['ids' => [10, 3]], self::IDS_TYPE, '3'],
        ], 0, 0, 0);

        $this->assertSame('Rejected', $this->guardOn($connection, true)->rejectionMessageOf($email, $this->closed(), $this->open(), $this->now()));
    }

    /**
     * Follows parents not saved yet in memory to a saved one: a new published variant of a new translation of a recorded email, saved in one flush.
     *
     * @return void
     */
    public function testFollowsParentsNotSavedYetToASavedOne(): void
    {
        $translation = $this->segmentEmail(null);
        $translation->setTranslationParent($this->segmentEmail(5));
        $variant = $this->segmentEmail(null);
        $variant->setVariantParent($translation);
        $connection = $this->scriptedConnection([
            ['query', self::FAMILY_SQL, ['ids' => [5]], self::IDS_TYPE, [['id' => '5', 'variant_parent_id' => null, 'translation_parent_id' => null]]],
            ['query', self::RECORD_SQL, ['ids' => [5]], self::IDS_TYPE, '5'],
        ], 0, 0, 0);

        $this->assertSame('Rejected', $this->guardOn($connection, true)->rejectionMessageOf($variant, $this->closed(), $this->open(), $this->now()));
    }

    /**
     * Follows the in-memory parents of a new email only, and reads each email once, even when the links loop.
     *
     * @return void
     */
    public function testStopsAtSavedParentsAndAtLoops(): void
    {
        $saved = $this->segmentEmail(7);
        $saved->setVariantParent($this->segmentEmail(8));
        $first  = $this->segmentEmail(null);
        $second = $this->segmentEmail(null);
        $first->setVariantParent($second);
        $second->setVariantParent($saved);
        $second->setTranslationParent($first);
        $connection = $this->scriptedConnection([
            ['query', self::FAMILY_SQL, ['ids' => [7]], self::IDS_TYPE, [['id' => '7', 'variant_parent_id' => null, 'translation_parent_id' => null]]],
            ['query', self::RECORD_SQL, ['ids' => [7]], self::IDS_TYPE, '7'],
        ], 0, 0, 0);

        $this->assertSame('Rejected', $this->guardOn($connection, true)->rejectionMessageOf($first, $this->closed(), $this->open(), $this->now()));
    }

    /**
     * Locks the family's email rows and reads only the record, with a shared lock, inside the save's transaction, and allows the change when none is recorded.
     *
     * @return void
     */
    public function testLockedCheckLocksTheFamilyAndReadsOnlyTheRecord(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::FAMILY_SQL.' FOR UPDATE', ['ids' => [10]], self::IDS_TYPE, [['id' => '10', 'variant_parent_id' => null, 'translation_parent_id' => null]]],
            ['query', self::RECORD_SQL.' LOCK IN SHARE MODE', ['ids' => [10]], self::IDS_TYPE, false],
        ], 0, 0, 0);

        $this->assertNull($this->guardOn($connection, true)->lockedRejectionMessageOf($this->segmentEmail(10), $this->closed(), $this->open(), $this->now()));
    }

    /**
     * Rejects the change inside the save's transaction when the record holds an email of the family.
     *
     * @return void
     */
    public function testLockedCheckRejectsARecordedFamily(): void
    {
        $connection = $this->scriptedConnection([
            ['query', self::FAMILY_SQL.' FOR UPDATE', ['ids' => [10]], self::IDS_TYPE, [['id' => '10', 'variant_parent_id' => null, 'translation_parent_id' => null]]],
            ['query', self::RECORD_SQL.' LOCK IN SHARE MODE', ['ids' => [10]], self::IDS_TYPE, '10'],
        ], 0, 0, 0);

        $this->assertSame('Rejected', $this->guardOn($connection, true)->lockedRejectionMessageOf($this->segmentEmail(10), $this->closed(), $this->open(), $this->now()));
    }

    /**
     * Builds the rejection as the given exception class with the message.
     *
     * @return void
     */
    public function testRejectionIsTheGivenExceptionClass(): void
    {
        $rejection = EmailReopenGuard::rejectionOf('Rejected', \LogicException::class);

        $this->assertInstanceOf(\LogicException::class, $rejection);
        $this->assertSame('Rejected', $rejection->getMessage());
    }

    /**
     * Builds a RuntimeException with the message when the class is missing, as on Mautic 5, or is no exception.
     *
     * @return void
     */
    public function testRejectionFallsBackToARuntimeException(): void
    {
        foreach (['Missing\RejectionClass', \stdClass::class] as $rejectionClass) {
            $rejection = EmailReopenGuard::rejectionOf('Rejected', $rejectionClass);

            $this->assertSame(\RuntimeException::class, $rejection::class);
            $this->assertSame('Rejected', $rejection->getMessage());
        }
    }

    /**
     * Reads the stored fields from the unit of work's original data.
     *
     * @return void
     */
    public function testStoredStateComesFromTheOriginalData(): void
    {
        $end   = new \DateTime('2026-12-01');
        $state = $this->stateGuard(['isPublished' => true, 'publishDown' => $end], [])->storedStateOf($this->segmentEmail(10));

        $this->assertTrue($state->isPublished);
        $this->assertSame($end, $state->publishDown);
    }

    /**
     * Reads a stored state as unpublished and without end when the original data holds other types.
     *
     * @return void
     */
    public function testStoredStateKeepsOnlyABooleanAndADate(): void
    {
        $state = $this->stateGuard(['isPublished' => 1, 'publishDown' => '2026-12-01'], [])->storedStateOf($this->segmentEmail(10));

        $this->assertFalse($state->isPublished);
        $this->assertNull($state->publishDown);
    }

    /**
     * Reads a stored state as unpublished and without end when the original data lacks the fields.
     *
     * @return void
     */
    public function testStoredStateOfOriginalDataWithoutTheFields(): void
    {
        $state = $this->stateGuard(['name' => 'Old'], [])->storedStateOf($this->segmentEmail(10));

        $this->assertFalse($state->isPublished);
        $this->assertNull($state->publishDown);
    }

    /**
     * Reads an email with no original data, which is new, as unpublished without end, whatever its current fields, because it could not send before.
     *
     * @return void
     */
    public function testStoredStateOfANewEmailIsUnpublished(): void
    {
        $state = $this->stateGuard([], ['isPublished' => true, 'publishDown' => new \DateTime('2026-12-01')])->storedStateOf($this->segmentEmail(null));

        $this->assertFalse($state->isPublished);
        $this->assertNull($state->publishDown);
    }

    /**
     * Reads the current fields as Doctrine maps them, unpublished and without end for other types.
     *
     * @return void
     */
    public function testCurrentStateKeepsOnlyABooleanAndADate(): void
    {
        $state = $this->stateGuard([], ['isPublished' => 1, 'publishDown' => '2026-12-01'])->currentStateOf($this->segmentEmail(10));

        $this->assertFalse($state->isPublished);
        $this->assertNull($state->publishDown);
    }

    /**
     * Builds a form error with the message and a constraint violation that carries it, without a code.
     *
     * @return void
     */
    public function testFormErrorCarriesAViolation(): void
    {
        $error = EmailReopenGuard::formErrorOf('Rejected');
        $cause = $error->getCause();

        $this->assertSame('Rejected', $error->getMessage());
        $this->assertInstanceOf(ConstraintViolation::class, $cause);
        $this->assertSame('Rejected', $cause->getMessage());
        $this->assertNull($cause->getCode());
    }

    /**
     * Returns the family reads of email 10: its variant parent 5 and child 11, then 5's translation parent 3, then nothing new.
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>, 3: array<string, int>, 4: mixed}> the calls
     */
    private function familyCalls(): array
    {
        return [
            ['query', self::FAMILY_SQL, ['ids' => [10]], self::IDS_TYPE, [
                ['id' => '10', 'variant_parent_id' => '5', 'translation_parent_id' => null],
                ['id' => '11', 'variant_parent_id' => '10', 'translation_parent_id' => null],
            ]],
            ['query', self::FAMILY_SQL, ['ids' => [5, 11]], self::IDS_TYPE, [
                ['id' => '5', 'variant_parent_id' => null, 'translation_parent_id' => '3'],
                ['id' => '11', 'variant_parent_id' => '10', 'translation_parent_id' => null],
            ]],
            ['query', self::FAMILY_SQL, ['ids' => [3]], self::IDS_TYPE, [
                ['id' => '3', 'variant_parent_id' => null, 'translation_parent_id' => null],
            ]],
        ];
    }

    /**
     * Builds the guard on a connection, with the plugin published or not, or never asked when null.
     *
     * @param Connection  $connection  the scripted connection
     * @param bool|null   $isPublished whether the plugin is published, or null when the guard must not ask
     * @param string|null $tablePrefix the table prefix, or null for none
     *
     * @return EmailReopenGuard the guard
     */
    private function guardOn(Connection $connection, ?bool $isPublished, ?string $tablePrefix = 'prefix_'): EmailReopenGuard
    {
        $config = $this->createMock(Config::class);
        $config->expects(null === $isPublished ? $this->never() : $this->once())->method('isPublished')->willReturn(true === $isPublished);

        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->with(EmailReopenGuard::MESSAGE)->willReturn('Rejected');

        return new EmailReopenGuard($connection, $this->createStub(EntityManagerInterface::class), $config, $translator, $tablePrefix);
    }

    /**
     * Builds a guard whose unit of work holds this original data and whose metadata reads these current fields.
     *
     * @param array<string, mixed> $original the email's original data
     * @param array<string, mixed> $current  the email's current fields
     *
     * @return EmailReopenGuard the guard
     */
    private function stateGuard(array $original, array $current): EmailReopenGuard
    {
        $unitOfWork = $this->createStub(UnitOfWork::class);
        $unitOfWork->method('getOriginalEntityData')->willReturn($original);

        $metadata = $this->createStub(ClassMetadata::class);
        $metadata->method('getFieldValue')->willReturnCallback(static fn (object $entity, string $field): mixed => $current[$field] ?? null);

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);
        $entityManager->method('getClassMetadata')->willReturn($metadata);

        return new EmailReopenGuard($this->createStub(Connection::class), $entityManager, $this->createStub(Config::class), $this->createStub(TranslatorInterface::class), 'prefix_');
    }

    /**
     * Builds a segment email with this ID.
     *
     * @param int|null $id the email's ID, or null for a new email
     *
     * @return Email the email
     */
    private function segmentEmail(?int $id): Email
    {
        $email = new Email();
        $email->setEmailType('list');
        (new \ReflectionProperty(Email::class, 'id'))->setValue($email, $id);

        return $email;
    }

    /**
     * Gets an unpublished state.
     *
     * @return EmailPublishState the state
     */
    private function closed(): EmailPublishState
    {
        return new EmailPublishState(false, null);
    }

    /**
     * Gets a published state without end.
     *
     * @return EmailPublishState the state
     */
    private function open(): EmailPublishState
    {
        return new EmailPublishState(true, null);
    }

    /**
     * Gets the time of every change in these tests.
     *
     * @return \DateTimeImmutable the time
     */
    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::NOW);
    }
}
