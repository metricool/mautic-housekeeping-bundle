<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Features;

use Codeception\Attribute\Given;
use Codeception\Attribute\Then;
use PHPUnit\Framework\Assert;

final class ContactContext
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
     * Turns the Housekeeping plugin on.
     *
     * @return void
     */
    #[Given('Housekeeping is enabled')]
    public function enableHousekeeping(): void
    {
        $this->records->fixtures()->enablePlugin();
    }

    /**
     * Saves a contact with this email address.
     *
     * @param string $email the contact's email address, also its name in the scenario
     *
     * @return void
     */
    #[Given('a contact :email')]
    public function createContact(string $email): void
    {
        $this->records->addContact($email, $this->records->fixtures()->createContact($email));
    }

    /**
     * Saves a contact with no email or other identifier, added this many days ago.
     *
     * @param string $name the contact's name in the scenario
     * @param string $days the contact's age in days
     *
     * @return void
     */
    #[Given('an anonymous contact :name added :days days ago')]
    public function createAnonymousContact(string $name, string $days): void
    {
        $fixtures = $this->records->fixtures();
        $this->records->addContact($name, $fixtures->createAnonymousContact($fixtures->daysAgo((int) $days)));
    }

    /**
     * Saves a contact with this email address that was never identified, added this many days ago.
     *
     * @param string $email the contact's email address, also its name in the scenario
     * @param string $days  the contact's age in days
     *
     * @return void
     */
    #[Given('a never identified contact :email added :days days ago')]
    public function createUnidentifiedContact(string $email, string $days): void
    {
        $this->records->addContact($email, $this->records->fixtures()->createContact($email));
        $this->records->connection()->executeStatement(
            'UPDATE '.$this->records->table('leads').' SET date_identified = NULL WHERE id = ?',
            [$this->records->contactId($email)],
        );
        $this->setContactDate($email, 'date_added', (int) $days);
    }

    /**
     * Marks the contact as identified now.
     *
     * @param string $name the contact's name in the scenario
     *
     * @return void
     */
    #[Given(':name was identified')]
    public function identifyContact(string $name): void
    {
        $this->setContactDate($name, 'date_identified', 0);
    }

    /**
     * Marks the contact as active this many days ago.
     *
     * @param string $name the contact's name in the scenario
     * @param string $days how many days ago the contact was active
     *
     * @return void
     */
    #[Given(':name was active :days days ago')]
    public function markContactActive(string $name, string $days): void
    {
        $this->setContactDate($name, 'last_active', (int) $days);
    }

    /**
     * Adds the contact to a new segment.
     *
     * @param string $name    the contact's name in the scenario
     * @param string $segment the segment's name
     *
     * @return void
     */
    #[Given(':name is in the segment :segment')]
    public function addContactToSegment(string $name, string $segment): void
    {
        $savedSegment = $this->records->fixtures()->createSegment($segment);
        $this->records->addSegment($segment, $savedSegment);
        $this->records->fixtures()->addContactToSegment($this->records->contact($name), $savedSegment);
    }

    /**
     * Saves a contact event log of the contact, this many days old.
     *
     * @param string $name the contact's name in the scenario
     * @param string $days the log's age in days
     *
     * @return void
     */
    #[Given(':name has a contact event log :days days old')]
    public function createLeadEventLog(string $name, string $days): void
    {
        $fixtures = $this->records->fixtures();
        $fixtures->createLeadEventLog($this->records->contact($name), $fixtures->daysAgo((int) $days));
    }

    /**
     * Saves a contact event log of the contact for this object, this many days old.
     *
     * @param string $name   the contact's name in the scenario
     * @param string $object the log's object, such as segment or import
     * @param string $days   the log's age in days
     *
     * @return void
     */
    #[Given(':name has a contact event log of the object :object :days days old')]
    public function createObjectLeadEventLog(string $name, string $object, string $days): void
    {
        $fixtures = $this->records->fixtures();
        $fixtures->createLeadEventLog($this->records->contact($name), $fixtures->daysAgo((int) $days), 'lead', $object);
    }

    /**
     * Saves a published campaign with these events, the second one after the first.
     *
     * @param string $campaign        the campaign's name
     * @param string $firstEventName  the name of the campaign's first event
     * @param string $secondEventName the name of the event after it
     *
     * @return void
     */
    #[Given('a campaign :campaign with the events :firstEvent and :secondEvent')]
    public function createCampaign(string $campaign, string $firstEventName, string $secondEventName): void
    {
        $fixtures      = $this->records->fixtures();
        $savedCampaign = $fixtures->createCampaign($campaign);
        $firstEvent    = $fixtures->createCampaignEvent($savedCampaign, $firstEventName, 'email.validate.address', 'condition');
        $this->records->addCampaign($campaign, $savedCampaign);
        $this->records->addEvent($firstEventName, $firstEvent);
        $this->records->addEvent($secondEventName, $fixtures->createCampaignEvent($savedCampaign, $secondEventName, 'email.send', 'action', $firstEvent));
    }

    /**
     * Saves the campaign event log of a contact who passed this event this many days ago.
     *
     * @param string $name  the contact's name in the scenario
     * @param string $event the event's name
     * @param string $days  how many days ago the contact passed the event
     *
     * @return void
     */
    #[Given(':name passed :event :days days ago')]
    public function createCampaignLeadEventLog(string $name, string $event, string $days): void
    {
        $fixtures   = $this->records->fixtures();
        $savedEvent = $this->records->event($event);
        $campaign   = $savedEvent->getCampaign();
        $fixtures->createCampaignLeadEventLog($this->records->contact($name), $campaign, $savedEvent, $fixtures->daysAgo((int) $days));
    }

    /**
     * Checks how many contact event logs the contact has.
     *
     * @param string $name  the contact's name in the scenario
     * @param string $count the expected number of logs
     *
     * @return void
     */
    #[Then(':name has :count contact event log(s)')]
    public function checkLeadEventLogCount(string $name, string $count): void
    {
        Assert::assertSame((int) $count, $this->rowCountOfContact('lead_event_log', $name));
    }

    /**
     * Checks how many contact event logs older than this many days the contact has.
     *
     * @param string $name  the contact's name in the scenario
     * @param string $count the expected number of logs
     * @param string $days  the age in days the logs are older than
     *
     * @return void
     */
    #[Then(':name has :count contact event log(s) older than :days days')]
    public function checkOldLeadEventLogCount(string $name, string $count, string $days): void
    {
        Assert::assertSame((int) $count, $this->records->countOf(
            'SELECT COUNT(*) FROM '.$this->records->table('lead_event_log').' WHERE lead_id = ? AND date_added < ?',
            [$this->records->contactId($name), $this->records->fixtures()->daysAgo((int) $days)->format('Y-m-d H:i:s')],
        ));
    }

    /**
     * Checks how many contact event logs of this object the contact has.
     *
     * @param string $name   the contact's name in the scenario
     * @param string $count  the expected number of logs
     * @param string $object the logs' object, such as segment or import
     *
     * @return void
     */
    #[Then(':name has :count contact event log(s) of the object :object')]
    public function checkObjectLeadEventLogCount(string $name, string $count, string $object): void
    {
        Assert::assertSame((int) $count, $this->records->countOf(
            'SELECT COUNT(*) FROM '.$this->records->table('lead_event_log').' WHERE lead_id = ? AND object = ?',
            [$this->records->contactId($name), $object],
        ));
    }

    /**
     * Checks how many contact event logs of this object, older than this many days, the contact has.
     *
     * @param string $name   the contact's name in the scenario
     * @param string $count  the expected number of logs
     * @param string $object the logs' object, such as segment or import
     * @param string $days   the age in days the logs are older than
     *
     * @return void
     */
    #[Then(':name has :count contact event log(s) of the object :object older than :days days')]
    public function checkOldObjectLeadEventLogCount(string $name, string $count, string $object, string $days): void
    {
        Assert::assertSame((int) $count, $this->records->countOf(
            'SELECT COUNT(*) FROM '.$this->records->table('lead_event_log').' WHERE lead_id = ? AND object = ? AND date_added < ?',
            [$this->records->contactId($name), $object, $this->records->fixtures()->daysAgo((int) $days)->format('Y-m-d H:i:s')],
        ));
    }

    /**
     * Checks how many campaign event logs the contact has.
     *
     * @param string $name  the contact's name in the scenario
     * @param string $count the expected number of logs
     *
     * @return void
     */
    #[Then(':name has :count campaign event log(s)')]
    public function checkCampaignLeadEventLogCount(string $name, string $count): void
    {
        Assert::assertSame((int) $count, $this->rowCountOfContact('campaign_lead_event_log', $name));
    }

    /**
     * Checks how many campaign event logs of this event the contact has.
     *
     * @param string $name  the contact's name in the scenario
     * @param string $count the expected number of logs
     * @param string $event the event's name
     *
     * @return void
     */
    #[Then(':name has :count campaign event log(s) of :event')]
    public function checkCampaignLeadEventLogCountOfEvent(string $name, string $count, string $event): void
    {
        Assert::assertSame((int) $count, $this->records->countOf(
            'SELECT COUNT(*) FROM '.$this->records->table('campaign_lead_event_log').' WHERE lead_id = ? AND event_id = ?',
            [$this->records->contactId($name), (int) $this->records->event($event)->getId()],
        ));
    }

    /**
     * Checks how many segments the contact is in.
     *
     * @param string $name  the contact's name in the scenario
     * @param string $count the expected number of segments
     *
     * @return void
     */
    #[Then(':name is in :count segment(s)')]
    public function checkSegmentMembershipCount(string $name, string $count): void
    {
        Assert::assertSame((int) $count, $this->rowCountOfContact('lead_lists_leads', $name));
    }

    /**
     * Checks that the contact is still saved.
     *
     * @param string $name the contact's name in the scenario
     *
     * @return void
     */
    #[Then('the contact :name is kept')]
    public function checkContactKept(string $name): void
    {
        Assert::assertSame(1, $this->leadsRowCount($name), 'The contact "'.$name.'" was deleted.');
    }

    /**
     * Checks that the contact is no longer saved.
     *
     * @param string $name the contact's name in the scenario
     *
     * @return void
     */
    #[Then('the contact :name is deleted')]
    public function checkContactDeleted(string $name): void
    {
        Assert::assertSame(0, $this->leadsRowCount($name), 'The contact "'.$name.'" was kept.');
    }

    /**
     * Sets a date column of the contact's leads row to this many days ago.
     *
     * @param string $name   the contact's name in the scenario
     * @param string $column the date column, such as date_identified or last_active
     * @param int    $days   how many days ago
     *
     * @return void
     */
    private function setContactDate(string $name, string $column, int $days): void
    {
        $this->records->connection()->executeStatement(
            'UPDATE '.$this->records->table('leads').' SET '.$column.' = ? WHERE id = ?',
            [$this->records->fixtures()->daysAgo($days)->format('Y-m-d H:i:s'), $this->records->contactId($name)],
        );
    }

    /**
     * Counts the rows of a table that belong to the contact.
     *
     * @param string $table the table name without prefix, with a lead_id column
     * @param string $name  the contact's name in the scenario
     *
     * @return int the number of rows
     */
    private function rowCountOfContact(string $table, string $name): int
    {
        return $this->records->countOf(
            'SELECT COUNT(*) FROM '.$this->records->table($table).' WHERE lead_id = ?',
            [$this->records->contactId($name)],
        );
    }

    /**
     * Counts the leads rows with the contact's ID.
     *
     * @param string $name the contact's name in the scenario
     *
     * @return int 1 when the contact is saved, otherwise 0
     */
    private function leadsRowCount(string $name): int
    {
        return $this->records->countOf(
            'SELECT COUNT(*) FROM '.$this->records->table('leads').' WHERE id = ?',
            [$this->records->contactId($name)],
        );
    }
}
