<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Features;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use MauticPlugin\HousekeepingBundle\Service\DatabaseValue;
use MauticPlugin\HousekeepingBundle\Tests\Fixtures\FixtureHelper;
use PHPUnit\Framework\Assert;

final class ScenarioRecords
{
    public string $output = '';

    public int $exitCode = 0;

    /**
     * @var array<string, Lead>
     */
    private array $contacts = [];

    /**
     * @var array<string, Email>
     */
    private array $emails = [];

    /**
     * @var array<string, Campaign>
     */
    private array $campaigns = [];

    /**
     * @var array<string, Event>
     */
    private array $events = [];

    /**
     * @var array<string, LeadList>
     */
    private array $segments = [];

    /**
     * @var array<string, Stat>
     */
    private array $stats = [];

    /**
     * Boots a kernel for the scenario on the database as it was right after the install.
     */
    public function __construct()
    {
        TestInstall::bootKernel($this);
    }

    /**
     * Returns the kernel of the scenario.
     *
     * @return \AppTestKernel the booted kernel
     */
    public function kernel(): \AppTestKernel
    {
        return TestInstall::kernel();
    }

    /**
     * Returns the database connection of the scenario.
     *
     * @return Connection the connection
     */
    public function connection(): Connection
    {
        return TestInstall::connection();
    }

    /**
     * Returns the entity manager of the scenario.
     *
     * @return EntityManagerInterface the entity manager
     */
    public function entityManager(): EntityManagerInterface
    {
        return TestInstall::entityManager();
    }

    /**
     * Returns the plugin's fixture helper on the scenario's entity manager.
     *
     * @return FixtureHelper the fixture helper
     */
    public function fixtures(): FixtureHelper
    {
        return new FixtureHelper(TestInstall::entityManager());
    }

    /**
     * Forgets every row the scenario saved, so a finished scenario keeps no entity of its kernel.
     *
     * @return void
     */
    public function clearSavedRows(): void
    {
        $this->contacts  = [];
        $this->emails    = [];
        $this->campaigns = [];
        $this->events    = [];
        $this->segments  = [];
        $this->stats     = [];
    }

    /**
     * Keeps a contact under the name the scenario gives it.
     *
     * @param string $name    the contact's name in the scenario
     * @param Lead   $contact the saved contact
     *
     * @return void
     */
    public function addContact(string $name, Lead $contact): void
    {
        $this->contacts[$name] = $contact;
    }

    /**
     * Returns the contact saved under this name.
     *
     * @param string $name the contact's name in the scenario
     *
     * @return Lead the contact
     */
    public function contact(string $name): Lead
    {
        Assert::assertArrayHasKey($name, $this->contacts, 'No contact "'.$name.'" was saved in this scenario.');

        return $this->contacts[$name];
    }

    /**
     * Returns the ID of the contact saved under this name.
     *
     * @param string $name the contact's name in the scenario
     *
     * @return int the contact's ID
     */
    public function contactId(string $name): int
    {
        return (int) $this->contact($name)->getId();
    }

    /**
     * Keeps an email under its name.
     *
     * @param string $name  the email's name
     * @param Email  $email the saved email
     *
     * @return void
     */
    public function addEmail(string $name, Email $email): void
    {
        $this->emails[$name] = $email;
    }

    /**
     * Returns the email saved under this name.
     *
     * @param string $name the email's name
     *
     * @return Email the email
     */
    public function email(string $name): Email
    {
        Assert::assertArrayHasKey($name, $this->emails, 'No email "'.$name.'" was saved in this scenario.');

        return $this->emails[$name];
    }

    /**
     * Returns the ID of the email saved under this name.
     *
     * @param string $name the email's name
     *
     * @return int the email's ID
     */
    public function emailId(string $name): int
    {
        return (int) $this->email($name)->getId();
    }

    /**
     * Keeps a campaign under its name.
     *
     * @param string   $name     the campaign's name
     * @param Campaign $campaign the saved campaign
     *
     * @return void
     */
    public function addCampaign(string $name, Campaign $campaign): void
    {
        $this->campaigns[$name] = $campaign;
    }

    /**
     * Returns the campaign saved under this name.
     *
     * @param string $name the campaign's name
     *
     * @return Campaign the campaign
     */
    public function campaign(string $name): Campaign
    {
        Assert::assertArrayHasKey($name, $this->campaigns, 'No campaign "'.$name.'" was saved in this scenario.');

        return $this->campaigns[$name];
    }

    /**
     * Keeps a campaign event under its name.
     *
     * @param string $name  the event's name
     * @param Event  $event the saved event
     *
     * @return void
     */
    public function addEvent(string $name, Event $event): void
    {
        $this->events[$name] = $event;
    }

    /**
     * Returns the campaign event saved under this name.
     *
     * @param string $name the event's name
     *
     * @return Event the event
     */
    public function event(string $name): Event
    {
        Assert::assertArrayHasKey($name, $this->events, 'No campaign event "'.$name.'" was saved in this scenario.');

        return $this->events[$name];
    }

    /**
     * Keeps a segment under its name.
     *
     * @param string   $name    the segment's name
     * @param LeadList $segment the saved segment
     *
     * @return void
     */
    public function addSegment(string $name, LeadList $segment): void
    {
        $this->segments[$name] = $segment;
    }

    /**
     * Checks whether the scenario saved a segment under this name.
     *
     * @param string $name the segment's name
     *
     * @return bool whether the segment is saved
     */
    public function hasSegment(string $name): bool
    {
        return isset($this->segments[$name]);
    }

    /**
     * Returns the segment saved under this name.
     *
     * @param string $name the segment's name
     *
     * @return LeadList the segment
     */
    public function segment(string $name): LeadList
    {
        Assert::assertArrayHasKey($name, $this->segments, 'No segment "'.$name.'" was saved in this scenario.');

        return $this->segments[$name];
    }

    /**
     * Keeps the email stat of a contact and an email.
     *
     * @param string $contactName the contact's name in the scenario
     * @param string $emailName   the email's name
     * @param Stat   $stat        the saved stat
     *
     * @return void
     */
    public function addStat(string $contactName, string $emailName, Stat $stat): void
    {
        $this->stats[$contactName."\n".$emailName] = $stat;
    }

    /**
     * Returns the email stat saved for a contact and an email.
     *
     * @param string $contactName the contact's name in the scenario
     * @param string $emailName   the email's name
     *
     * @return Stat the stat
     */
    public function stat(string $contactName, string $emailName): Stat
    {
        $key = $contactName."\n".$emailName;
        Assert::assertArrayHasKey($key, $this->stats, 'No stat of "'.$emailName.'" for "'.$contactName.'" was saved in this scenario.');

        return $this->stats[$key];
    }

    /**
     * Returns the IDs of the stats the scenario saved for an email, whether or not the run deleted them.
     *
     * @param string $emailName the email's name
     *
     * @return list<int> the stat IDs
     */
    public function statIdsOf(string $emailName): array
    {
        $statIds = [];

        foreach ($this->stats as $key => $stat) {
            if (str_ends_with($key, "\n".$emailName)) {
                $statIds[] = (int) $stat->getId();
            }
        }

        return $statIds;
    }

    /**
     * Returns the name of a Mautic table with the test prefix.
     *
     * @param string $table the table name without prefix
     *
     * @return string the prefixed table name
     */
    public function table(string $table): string
    {
        return MAUTIC_TABLE_PREFIX.$table;
    }

    /**
     * Returns the number a counting query gives.
     *
     * @param string           $sql        the query, which selects one number
     * @param list<int|string> $parameters the query's parameters
     *
     * @return int the number
     */
    public function countOf(string $sql, array $parameters = []): int
    {
        return DatabaseValue::toInt($this->connection()->fetchOne($sql, $parameters));
    }

    /**
     * Checks whether a table exists in the test database.
     *
     * @param string $table the table name with its prefix
     *
     * @return bool whether the table exists
     */
    public function hasTable(string $table): bool
    {
        return 1 === $this->countOf(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$table],
        );
    }
}
