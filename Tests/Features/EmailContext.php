<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Features;

use Codeception\Attribute\Given;
use Codeception\Attribute\Then;
use MauticPlugin\HousekeepingBundle\Service\EventLogCleanup;
use PHPUnit\Framework\Assert;

final class EmailContext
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
     * Saves a published template email.
     *
     * @param string $name the email's name
     *
     * @return void
     */
    #[Given('a published email :name')]
    public function createPublishedEmail(string $name): void
    {
        $this->records->addEmail($name, $this->records->fixtures()->createEmail($name));
    }

    /**
     * Saves an unpublished template email.
     *
     * @param string $name the email's name
     *
     * @return void
     */
    #[Given('an unpublished email :name')]
    public function createUnpublishedEmail(string $name): void
    {
        $this->records->addEmail($name, $this->records->fixtures()->createEmail($name, false));
    }

    /**
     * Saves a published template email whose end date passed this many days ago.
     *
     * @param string $name the email's name
     * @param string $days how many days ago the email ended
     *
     * @return void
     */
    #[Given('an email :name that ended :days days ago')]
    public function createEndedEmail(string $name, string $days): void
    {
        $fixtures = $this->records->fixtures();
        $this->records->addEmail($name, $fixtures->createEmail($name, true, $fixtures->daysAgo((int) $days)));
    }

    /**
     * Saves a published segment email sent to these segments.
     *
     * @param string $name     the email's name
     * @param string $segments the names of the segments, separated by commas
     *
     * @return void
     */
    #[Given('a published segment email :name sent to :segments')]
    public function createPublishedSegmentEmail(string $name, string $segments): void
    {
        $this->records->addEmail($name, $this->records->fixtures()->createSegmentEmail($name, true, $this->segmentsOf($segments)));
    }

    /**
     * Saves an unpublished segment email sent to these segments.
     *
     * @param string $name     the email's name
     * @param string $segments the names of the segments, separated by commas
     *
     * @return void
     */
    #[Given('an unpublished segment email :name sent to :segments')]
    public function createUnpublishedSegmentEmail(string $name, string $segments): void
    {
        $this->records->addEmail($name, $this->records->fixtures()->createSegmentEmail($name, false, $this->segmentsOf($segments)));
    }

    /**
     * Saves an unpublished segment email that is an A/B variant of another email.
     *
     * @param string $name     the variant's name
     * @param string $parent   the parent email's name
     * @param string $segments the names of the segments, separated by commas
     *
     * @return void
     */
    #[Given('an unpublished variant :name of :parent sent to :segments')]
    public function createUnpublishedVariant(string $name, string $parent, string $segments): void
    {
        $this->records->addEmail(
            $name,
            $this->records->fixtures()->createSegmentEmail($name, false, $this->segmentsOf($segments), $this->records->email($parent)),
        );
    }

    /**
     * Saves a segment whose filter names the email in this field.
     *
     * @param string $segment the segment's name
     * @param string $field   the filter field, such as lead_email_received
     * @param string $email   the email's name
     *
     * @return void
     */
    #[Given('a segment :segment whose :field filter names :email')]
    public function createFilterSegment(string $segment, string $field, string $email): void
    {
        $filter = [
            'glue'       => 'and',
            'field'      => $field,
            'object'     => 'behaviors',
            'type'       => $field,
            'operator'   => 'in',
            'properties' => ['filter' => [(string) $this->records->emailId($email)]],
        ];
        $this->records->addSegment($segment, $this->records->fixtures()->createSegment($segment, [$filter]));
    }

    /**
     * Saves a segment with a filter that has no field.
     *
     * @param string $segment the segment's name
     *
     * @return void
     */
    #[Given('a segment :segment with a filter that has no field')]
    public function createSegmentWithoutFilterField(string $segment): void
    {
        $filter = [
            'glue'       => 'and',
            'object'     => 'behaviors',
            'type'       => 'lead_email_received',
            'operator'   => 'in',
            'properties' => ['filter' => ['1']],
        ];
        $this->records->addSegment($segment, $this->records->fixtures()->createSegment($segment, [$filter]));
    }

    /**
     * Saves the email stat of a contact who was sent the email this many days ago.
     *
     * @param string $contact the contact's name in the scenario
     * @param string $email   the email's name
     * @param string $days    how many days ago the email was sent
     *
     * @return void
     */
    #[Given(':contact was sent :email :days days ago')]
    public function createStat(string $contact, string $email, string $days): void
    {
        $fixtures = $this->records->fixtures();
        $stat     = $fixtures->createEmailStat($this->records->contact($contact), $this->records->email($email), $fixtures->daysAgo((int) $days));
        $this->records->addStat($contact, $email, $stat);
    }

    /**
     * Saves the email stat of a contact who was sent the email this many days ago, with its tokens.
     *
     * @param string $contact the contact's name in the scenario
     * @param string $email   the email's name
     * @param string $days    how many days ago the email was sent
     *
     * @return void
     */
    #[Given(':contact was sent :email :days days ago with tokens')]
    public function createStatWithTokens(string $contact, string $email, string $days): void
    {
        $fixtures = $this->records->fixtures();
        $stat     = $fixtures->createEmailStat(
            $this->records->contact($contact),
            $this->records->email($email),
            $fixtures->daysAgo((int) $days),
            ['{contactfield=firstname}' => 'Ada'],
        );
        $this->records->addStat($contact, $email, $stat);
    }

    /**
     * Saves an email stat of the contact that belongs to no email, this many days old.
     *
     * @param string $contact the contact's name in the scenario
     * @param string $days    the stat's age in days
     *
     * @return void
     */
    #[Given(':contact has an email stat of no email :days days old')]
    public function createStatWithoutEmail(string $contact, string $days): void
    {
        $fixtures = $this->records->fixtures();
        $fixtures->createEmailStat($this->records->contact($contact), null, $fixtures->daysAgo((int) $days));
    }

    /**
     * Saves an email stat of the contact that belongs to no email, this many days old, with its tokens.
     *
     * @param string $contact the contact's name in the scenario
     * @param string $days    the stat's age in days
     *
     * @return void
     */
    #[Given(':contact has an email stat of no email :days days old with tokens')]
    public function createStatWithoutEmailWithTokens(string $contact, string $days): void
    {
        $fixtures = $this->records->fixtures();
        $fixtures->createEmailStat($this->records->contact($contact), null, $fixtures->daysAgo((int) $days), ['{contactfield=firstname}' => 'Ada']);
    }

    /**
     * Saves a device row for the contact's stat of the email, opened this many days ago.
     *
     * @param string $contact the contact's name in the scenario
     * @param string $email   the email's name
     * @param string $days    how many days ago the email was opened
     *
     * @return void
     */
    #[Given(':contact opened :email :days days ago')]
    public function createStatDevice(string $contact, string $email, string $days): void
    {
        $fixtures = $this->records->fixtures();
        $fixtures->createEmailStatDevice($this->records->stat($contact, $email), $fixtures->daysAgo((int) $days));
    }

    /**
     * Saves a page hit of the contact this many days ago.
     *
     * @param string $contact the contact's name in the scenario
     * @param string $days    how many days ago the page was visited
     *
     * @return void
     */
    #[Given(':contact visited a page :days days ago')]
    public function createPageHit(string $contact, string $days): void
    {
        $fixtures = $this->records->fixtures();
        $fixtures->createPageHit($this->records->contact($contact), $fixtures->daysAgo((int) $days));
    }

    /**
     * Saves a page hit of the contact from a link in the email, this many days ago.
     *
     * @param string $contact the contact's name in the scenario
     * @param string $email   the email's name
     * @param string $days    how many days ago the page was visited
     *
     * @return void
     */
    #[Given(':contact visited a page from :email :days days ago')]
    public function createEmailPageHit(string $contact, string $email, string $days): void
    {
        $fixtures = $this->records->fixtures();
        $fixtures->createPageHit($this->records->contact($contact), $fixtures->daysAgo((int) $days), $this->records->email($email));
    }

    /**
     * Checks how many stats the email has.
     *
     * @param string $email the email's name
     * @param string $count the expected number of stats
     *
     * @return void
     */
    #[Then(':email has :count email stat(s)')]
    public function checkStatCount(string $email, string $count): void
    {
        Assert::assertSame((int) $count, $this->records->countOf(
            'SELECT COUNT(*) FROM '.$this->records->table('email_stats').' WHERE email_id = ?',
            [$this->records->emailId($email)],
        ));
    }

    /**
     * Checks how many stats of no email the contact has.
     *
     * @param string $contact the contact's name in the scenario
     * @param string $count   the expected number of stats
     *
     * @return void
     */
    #[Then(':contact has :count email stat(s) of no email')]
    public function checkStatWithoutEmailCount(string $contact, string $count): void
    {
        Assert::assertSame((int) $count, $this->records->countOf(
            'SELECT COUNT(*) FROM '.$this->records->table('email_stats').' WHERE lead_id = ? AND email_id IS NULL',
            [$this->records->contactId($contact)],
        ));
    }

    /**
     * Checks how many stats of no email of the contact still hold tokens.
     *
     * @param string $contact the contact's name in the scenario
     * @param string $count   the expected number of stats with tokens
     *
     * @return void
     */
    #[Then(':contact has :count email stat(s) of no email with tokens')]
    public function checkStatWithoutEmailWithTokensCount(string $contact, string $count): void
    {
        Assert::assertSame((int) $count, $this->records->countOf(
            'SELECT COUNT(*) FROM '.$this->records->table('email_stats').' WHERE lead_id = ? AND email_id IS NULL AND tokens IS NOT NULL',
            [$this->records->contactId($contact)],
        ));
    }

    /**
     * Checks how many stats of the email still hold tokens.
     *
     * @param string $email the email's name
     * @param string $count the expected number of stats with tokens
     *
     * @return void
     */
    #[Then(':email has :count email stat(s) with tokens')]
    public function checkStatWithTokensCount(string $email, string $count): void
    {
        Assert::assertSame((int) $count, $this->records->countOf(
            'SELECT COUNT(*) FROM '.$this->records->table('email_stats').' WHERE email_id = ? AND tokens IS NOT NULL',
            [$this->records->emailId($email)],
        ));
    }

    /**
     * Checks how many device rows the stats the scenario saved for the email have, also after the run deleted the stats.
     *
     * @param string $email the email's name
     * @param string $count the expected number of device rows
     *
     * @return void
     */
    #[Then(':email has :count device row(s)')]
    public function checkStatDeviceCount(string $email, string $count): void
    {
        $statIds = $this->records->statIdsOf($email);
        Assert::assertNotSame([], $statIds, 'No stat of "'.$email.'" was saved in this scenario.');

        Assert::assertSame((int) $count, $this->records->countOf(
            'SELECT COUNT(*) FROM '.$this->records->table('email_stats_devices').' WHERE stat_id IN ('.implode(', ', array_fill(0, \count($statIds), '?')).')',
            $statIds,
        ));
    }

    /**
     * Checks how many page hits the contact has.
     *
     * @param string $contact the contact's name in the scenario
     * @param string $count   the expected number of page hits
     *
     * @return void
     */
    #[Then(':contact has :count page hit(s)')]
    public function checkPageHitCount(string $contact, string $count): void
    {
        Assert::assertSame((int) $count, $this->records->countOf(
            'SELECT COUNT(*) FROM '.$this->records->table('page_hits').' WHERE lead_id = ?',
            [$this->records->contactId($contact)],
        ));
    }

    /**
     * Checks how many page hits from a link in the email the contact has.
     *
     * @param string $contact the contact's name in the scenario
     * @param string $count   the expected number of page hits
     * @param string $email   the email's name
     *
     * @return void
     */
    #[Then(':contact has :count page hit(s) from :email')]
    public function checkEmailPageHitCount(string $contact, string $count, string $email): void
    {
        Assert::assertSame((int) $count, $this->records->countOf(
            'SELECT COUNT(*) FROM '.$this->records->table('page_hits').' WHERE lead_id = ? AND email_id = ?',
            [$this->records->contactId($contact), $this->records->emailId($email)],
        ));
    }

    /**
     * Checks how many page hits older than this many days the contact has.
     *
     * @param string $contact the contact's name in the scenario
     * @param string $count   the expected number of page hits
     * @param string $days    the age in days the page hits are older than
     *
     * @return void
     */
    #[Then(':contact has :count page hit(s) older than :days days')]
    public function checkOldPageHitCount(string $contact, string $count, string $days): void
    {
        Assert::assertSame((int) $count, $this->records->countOf(
            'SELECT COUNT(*) FROM '.$this->records->table('page_hits').' WHERE lead_id = ? AND date_hit < ?',
            [$this->records->contactId($contact), $this->records->fixtures()->daysAgo((int) $days)->format('Y-m-d H:i:s')],
        ));
    }

    /**
     * Checks how many segments the email is sent to.
     *
     * @param string $email the email's name
     * @param string $count the expected number of segment links
     *
     * @return void
     */
    #[Then(':email is sent to :count segment(s)')]
    public function checkSegmentLinkCount(string $email, string $count): void
    {
        Assert::assertSame((int) $count, $this->records->countOf(
            'SELECT COUNT(*) FROM '.$this->records->table(EventLogCleanup::EMAIL_LIST_XREF).' WHERE email_id = ?',
            [$this->records->emailId($email)],
        ));
    }

    /**
     * Returns the segments with these names, saving the ones the scenario has not saved yet.
     *
     * @param string $names the names of the segments, separated by commas
     *
     * @return list<\Mautic\LeadBundle\Entity\LeadList> the segments
     */
    private function segmentsOf(string $names): array
    {
        $segments = [];

        foreach (array_map('trim', explode(',', $names)) as $name) {
            if (!$this->records->hasSegment($name)) {
                $this->records->addSegment($name, $this->records->fixtures()->createSegment($name));
            }

            $segments[] = $this->records->segment($name);
        }

        return $segments;
    }
}
