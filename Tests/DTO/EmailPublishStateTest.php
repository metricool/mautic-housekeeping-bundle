<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\DTO;

use MauticPlugin\HousekeepingBundle\DTO\EmailPublishState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EmailPublishStateTest extends TestCase
{
    private const NOW = '2026-12-14 12:00:00';

    /**
     * Tells an email closed when it is unpublished or its end is now or past, and open otherwise.
     *
     * @dataProvider closedCases
     *
     * @param bool        $isPublished whether the email is published
     * @param string|null $publishDown its end, or null for none
     * @param bool        $isClosed    whether it is closed at NOW
     *
     * @return void
     */
    #[DataProvider('closedCases')]
    public function testIsClosedAt(bool $isPublished, ?string $publishDown, bool $isClosed): void
    {
        $state = new EmailPublishState($isPublished, null === $publishDown ? null : new \DateTimeImmutable($publishDown));

        $this->assertSame($isClosed, $state->isClosedAt(new \DateTimeImmutable(self::NOW)));
    }

    /**
     * Lists the published state and end of each case, with whether the email is closed at NOW.
     *
     * @return iterable<string, array{0: bool, 1: string|null, 2: bool}> the cases
     */
    public static function closedCases(): iterable
    {
        yield 'unpublished without end' => [false, null, true];
        yield 'unpublished with a future end' => [false, '2026-12-15 12:00:00', true];
        yield 'published without end' => [true, null, false];
        yield 'published with a future end' => [true, '2026-12-14 12:00:01', false];
        yield 'published with the end now' => [true, self::NOW, true];
        yield 'published with a past end' => [true, '2026-12-14 11:59:59', true];
    }

    /**
     * Tells whether a state sends for longer than an earlier one that had an end.
     *
     * @dataProvider laterEndCases
     *
     * @param string|null $earlierEnd the earlier end, or null for none
     * @param string|null $laterEnd   this state's end, or null for none
     * @param bool        $isLater    whether this state ends later
     *
     * @return void
     */
    #[DataProvider('laterEndCases')]
    public function testHasLaterEndThan(?string $earlierEnd, ?string $laterEnd, bool $isLater): void
    {
        $earlier = new EmailPublishState(true, null === $earlierEnd ? null : new \DateTimeImmutable($earlierEnd));
        $later   = new EmailPublishState(true, null === $laterEnd ? null : new \DateTimeImmutable($laterEnd));

        $this->assertSame($isLater, $later->hasLaterEndThan($earlier));
    }

    /**
     * Lists the earlier and later ends of each case, with whether the later state ends later.
     *
     * @return iterable<string, array{0: string|null, 1: string|null, 2: bool}> the cases
     */
    public static function laterEndCases(): iterable
    {
        yield 'no end before, none after' => [null, null, false];
        yield 'no end before, an end after' => [null, self::NOW, false];
        yield 'an end before, none after' => [self::NOW, null, true];
        yield 'an end before, a later one after' => [self::NOW, '2026-12-14 12:00:01', true];
        yield 'an end before, the same after' => [self::NOW, self::NOW, false];
        yield 'an end before, an earlier one after' => [self::NOW, '2026-12-14 11:59:59', false];
    }
}
