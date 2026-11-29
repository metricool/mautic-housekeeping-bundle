<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Command;

use MauticPlugin\HousekeepingBundle\Command\EventLogCleanupCommand;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class EventLogCleanupCommandLeadObjectsTest extends TestCase
{
    /**
     * Hands the cleanup each name of --lead-object once, trimmed and as a list, and skips the empty ones.
     *
     * @dataProvider leadObjectsProvider
     *
     * @param string       $rawValue    the value of --lead-object
     * @param list<string> $leadObjects the objects the cleanup receives
     *
     * @return void
     */
    #[DataProvider('leadObjectsProvider')]
    public function testHandsTheCleanupEachObjectOnce(string $rawValue, array $leadObjects): void
    {
        $cleanup = $this->createMock(EventLogCleanup::class);
        $cleanup->expects($this->once())
            ->method('setLeadObjects')
            ->with($this->identicalTo($leadObjects));
        $cleanup->expects($this->once())
            ->method('deleteEventLogEntries')
            ->willReturn('done');

        $tester = new CommandTester(new EventLogCleanupCommand($cleanup));

        $this->assertSame(0, $tester->execute(['--lead-object' => $rawValue]));
        $this->assertSame('done', trim($tester->getDisplay()));
    }

    /**
     * Returns values of --lead-object, each with the objects the cleanup receives.
     *
     * @return \Generator<string, array{string, list<string>}>
     */
    public static function leadObjectsProvider(): \Generator
    {
        yield 'spaces around the names' => [' segment , import ', ['segment', 'import']];
        yield 'a repeated name' => ['segment,segment,import', ['segment', 'import']];
        yield 'an empty name between commas' => ['segment,,import', ['segment', 'import']];
    }
}
