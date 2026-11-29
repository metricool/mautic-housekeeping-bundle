<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Features;

use Codeception\Attribute\Then;
use Codeception\Attribute\When;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use PHPUnit\Framework\Assert;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class CommandContext
{
    /**
     * Keeps the records of the scenario.
     *
     * @param ScenarioRecords $records the records of the scenario
     */
    public function __construct(
        private readonly ScenarioRecords $records,
    ) {
    }

    /**
     * Runs a console command line in the test kernel, and checks that it left no transaction open.
     *
     * The line can name an email or a campaign of the scenario as {email:Name} or {campaign:Name}, which becomes its ID.
     *
     * @param string $commandLine the command and its options, as typed after bin/console
     *
     * @return void
     */
    #[When('I run :commandLine')]
    public function runCommand(string $commandLine): void
    {
        $this->records->entityManager()->clear();
        $application = new Application($this->records->kernel());
        $application->setAutoExit(false);
        $output = new BufferedOutput();

        $this->records->exitCode = $application->run(new StringInput($this->commandLineWithIds($commandLine)), $output);
        $this->records->output   = $output->fetch();

        Assert::assertFalse($this->records->connection()->isTransactionActive(), 'The command left a transaction open: '.$this->records->output);
    }

    /**
     * Checks that the command's output holds this text.
     *
     * @param string $text the expected text
     *
     * @return void
     */
    #[Then('the output says :text')]
    public function checkOutputHolds(string $text): void
    {
        Assert::assertStringContainsString($text, $this->records->output);
    }

    /**
     * Checks that the command's output does not hold this text.
     *
     * @param string $text the text that must not show
     *
     * @return void
     */
    #[Then('the output does not say :text')]
    public function checkOutputLacks(string $text): void
    {
        Assert::assertStringNotContainsString($text, $this->records->output);
    }

    /**
     * Checks that the command ended with this exit code.
     *
     * @param string $exitCode the expected exit code
     *
     * @return void
     */
    #[Then('the command ends with exit code :exitCode')]
    public function checkExitCode(string $exitCode): void
    {
        Assert::assertSame((int) $exitCode, $this->records->exitCode, $this->records->output);
    }

    /**
     * Checks how many rows the archive table of a Mautic table holds.
     *
     * @param string $table the Mautic table name without prefix
     * @param string $count the expected number of rows
     *
     * @return void
     */
    #[Then('the archive of :table holds :count row(s)')]
    public function checkArchiveRowCount(string $table, string $count): void
    {
        $archiveTable = $this->records->table(EventLogCleanup::ARCHIVE_PREFIX.$table);
        Assert::assertTrue($this->records->hasTable($archiveTable), 'The table '.$archiveTable.' does not exist.');
        Assert::assertSame((int) $count, $this->records->countOf('SELECT COUNT(*) FROM '.$archiveTable));
    }

    /**
     * Checks that the run created no archive table for a Mautic table.
     *
     * @param string $table the Mautic table name without prefix
     *
     * @return void
     */
    #[Then(':table has no archive')]
    public function checkNoArchive(string $table): void
    {
        $archiveTable = $this->records->table(EventLogCleanup::ARCHIVE_PREFIX.$table);
        Assert::assertFalse($this->records->hasTable($archiveTable), 'The table '.$archiveTable.' exists.');
    }

    /**
     * Replaces each {email:Name} and {campaign:Name} of the command line with the ID it names.
     *
     * @param string $commandLine the command line with names
     *
     * @return string the command line with IDs
     */
    private function commandLineWithIds(string $commandLine): string
    {
        return (string) preg_replace_callback(
            '/\{(email|campaign):([^}]+)\}/',
            fn (array $match): string => (string) ('email' === $match[1]
                ? $this->records->emailId($match[2])
                : $this->records->campaign($match[2])->getId()),
            $commandLine,
        );
    }
}
