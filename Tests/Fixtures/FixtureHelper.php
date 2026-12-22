<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Fixtures;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\FailedLeadEventLog;
use Mautic\CampaignBundle\Entity\LeadEventLog as CampaignLeadEventLog;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat as EmailStat;
use Mautic\EmailBundle\Entity\StatDevice;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadEventLog;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\ListLead;
use Mautic\PageBundle\Entity\Hit;
use Mautic\PluginBundle\Entity\Integration;
use Mautic\PluginBundle\Entity\Plugin;
use MauticPlugin\HousekeepingBundle\Integration\HousekeepingIntegration;
use MauticPlugin\HousekeepingBundle\Service\DatabaseValue;

final class FixtureHelper
{
    /**
     * Keeps the entity manager that saves the fixtures.
     *
     * @param EntityManagerInterface $em the entity manager that saves the fixtures
     */
    public function __construct(
        private EntityManagerInterface $em,
    ) {
    }

    /**
     * Saves the Housekeeping plugin with a published integration, so the command runs.
     *
     * @return void
     */
    public function enablePlugin(): void
    {
        $plugin = new Plugin();
        $plugin->setName('Mautic Housekeeping');
        $plugin->setBundle('HousekeepingBundle');
        $this->em->persist($plugin);

        $integration = new Integration();
        $integration->setPlugin($plugin);
        $integration->setIsPublished(true);
        $integration->setName(HousekeepingIntegration::INTEGRATION_NAME);
        $this->em->persist($integration);
        $this->em->flush();
    }

    /**
     * Saves a published campaign with this name.
     *
     * @param string $name the campaign's name
     *
     * @return Campaign the saved campaign
     */
    public function createCampaign(string $name): Campaign
    {
        $campaign = new Campaign();
        $campaign->setName($name);
        $campaign->setIsPublished(true);
        $this->em->persist($campaign);
        $this->em->flush();

        return $campaign;
    }

    /**
     * Saves an event in the campaign, on the yes path of a parent event when one is given.
     *
     * @param Campaign   $campaign  the campaign the event belongs to
     * @param string     $name      the event's name
     * @param string     $type      the event's type
     * @param string     $eventType the event's kind, such as action or decision
     * @param Event|null $parent    the event this one follows, or null for a first event
     *
     * @return Event the saved event
     */
    public function createCampaignEvent(
        Campaign $campaign,
        string $name = 'Test Event',
        string $type = 'lead.leadlist',
        string $eventType = 'action',
        ?Event $parent = null,
    ): Event {
        $event = new Event();
        $event->setCampaign($campaign);
        $event->setName($name);
        $event->setType($type);
        $event->setEventType($eventType);
        $event->setTriggerMode('immediate');
        if (null !== $parent) {
            $event->setParent($parent);
            $event->setDecisionPath('yes');
        }
        $this->em->persist($event);
        $this->em->flush();

        return $event;
    }

    /**
     * Saves a contact with this email address.
     *
     * @param string $email the contact's email address
     *
     * @return Lead the saved contact
     */
    public function createContact(string $email): Lead
    {
        $contact = new Lead();
        $contact->setEmail($email);
        $this->em->persist($contact);
        $this->em->flush();

        return $contact;
    }

    /**
     * Saves a contact with no email, never identified and never active unless dates are given.
     * Mautic saves a change to an entity only when it is persisted again, so the dates are set before the first save.
     *
     * @param \DateTime      $dateAdded      when the contact was added
     * @param \DateTime|null $dateIdentified when the contact was identified, or null for never
     * @param \DateTime|null $lastActive     when the contact was last active, or null for never
     *
     * @return Lead the saved contact
     */
    public function createAnonymousContact(\DateTime $dateAdded, ?\DateTime $dateIdentified = null, ?\DateTime $lastActive = null): Lead
    {
        $contact = new Lead();
        $contact->setDateAdded($dateAdded);
        $contact->setDateIdentified($dateIdentified);
        $contact->setLastActive($lastActive);
        $this->em->persist($contact);
        $this->em->flush();

        return $contact;
    }

    /**
     * Adds a contact to a segment, as a segment rebuild does.
     *
     * @param Lead     $contact the contact to add
     * @param LeadList $segment the segment to add it to
     *
     * @return void
     */
    public function addContactToSegment(Lead $contact, LeadList $segment): void
    {
        $membership = new ListLead();
        $membership->setLead($contact);
        $membership->setList($segment);
        $membership->setDateAdded(new \DateTime());
        $this->em->persist($membership);
        $this->em->flush();
    }

    /**
     * Marks a campaign event of a contact as failed.
     *
     * @param CampaignLeadEventLog $log the campaign event that failed
     *
     * @return void
     */
    public function createFailedCampaignEvent(CampaignLeadEventLog $log): void
    {
        $failed = new FailedLeadEventLog();
        $failed->setLog($log);
        $failed->setReason('Test failure');
        $failed->setDateAdded(new \DateTime());
        $this->em->persist($failed);
        $this->em->flush();
    }

    /**
     * Saves a campaign event log row for the contact, triggered at the given date.
     *
     * @param Lead      $lead          the contact the event ran for
     * @param Campaign  $campaign      the campaign the event belongs to
     * @param Event     $event         the event that ran
     * @param \DateTime $dateTriggered when the event was triggered
     * @param int       $rotation      the campaign rotation the event ran in
     *
     * @return CampaignLeadEventLog the saved log row
     */
    public function createCampaignLeadEventLog(
        Lead $lead,
        Campaign $campaign,
        Event $event,
        \DateTime $dateTriggered,
        int $rotation = 1,
    ): CampaignLeadEventLog {
        $log = new CampaignLeadEventLog();
        $log->setLead($lead);
        $log->setCampaign($campaign);
        $log->setEvent($event);
        $log->setDateTriggered($dateTriggered);
        $log->setRotation($rotation);
        $this->em->persist($log);
        $this->em->flush();

        return $log;
    }

    /**
     * Saves a contact event log row added at the given date, for this bundle and object.
     *
     * @param Lead      $lead      the contact the row belongs to
     * @param \DateTime $dateAdded when the row was added
     * @param string    $bundle    the bundle the row is from
     * @param string    $object    the object the row is about
     *
     * @return LeadEventLog the saved log row
     */
    public function createLeadEventLog(Lead $lead, \DateTime $dateAdded, string $bundle = 'campaign', string $object = 'action'): LeadEventLog
    {
        $eventLog = new LeadEventLog();
        $eventLog->setLead($lead);
        $eventLog->setBundle($bundle);
        $eventLog->setObject($object);
        $eventLog->setAction('triggered');
        $eventLog->setObjectId(1);
        $eventLog->setDateAdded($dateAdded);
        $this->em->persist($eventLog);
        $this->em->flush();

        return $eventLog;
    }

    /**
     * Saves a template email, with an unpublish date when one is given.
     *
     * @param string         $name        the email's name and subject
     * @param bool           $isPublished whether the email is published
     * @param \DateTime|null $publishDown when the email stops being published, or null for never
     *
     * @return Email the saved email
     */
    public function createEmail(string $name, bool $isPublished = true, ?\DateTime $publishDown = null): Email
    {
        $email = new Email();
        $email->setName($name);
        $email->setSubject($name);
        $email->setEmailType('template');
        $email->setIsPublished($isPublished);
        if (null !== $publishDown) {
            $email->setPublishDown($publishDown);
        }
        $this->em->persist($email);
        $this->em->flush();

        return $email;
    }

    /**
     * Saves a segment with these filters.
     *
     * @param string                     $alias   the segment's name and alias
     * @param list<array<string, mixed>> $filters the segment's filters, none by default
     *
     * @return LeadList the saved segment
     */
    public function createSegment(string $alias, array $filters = []): LeadList
    {
        $segment = new LeadList();
        $segment->setName($alias);
        $segment->setPublicName($alias);
        $segment->setAlias($alias);
        $segment->setFilters($filters);
        $this->em->persist($segment);
        $this->em->flush();

        return $segment;
    }

    /**
     * Saves a segment email sent to these segments, as an A/B variant or a translation of another email when one is given.
     *
     * @param string         $name          the email's name and subject
     * @param bool           $isPublished   whether the email is published
     * @param list<LeadList> $segments      the segments the email is sent to
     * @param Email|null     $variantOf     the email this one is an A/B variant of
     * @param Email|null     $translationOf the email this one is a translation of
     *
     * @return Email the saved email
     */
    public function createSegmentEmail(string $name, bool $isPublished, array $segments, ?Email $variantOf = null, ?Email $translationOf = null): Email
    {
        $email = new Email();
        $email->setName($name);
        $email->setSubject($name);
        $email->setEmailType('list');
        $email->setIsPublished($isPublished);

        foreach ($segments as $segment) {
            $email->addList($segment);
        }

        if (null !== $variantOf) {
            $email->setVariantParent($variantOf);
        }

        if (null !== $translationOf) {
            $email->setTranslationParent($translationOf);
        }

        $this->em->persist($email);
        $this->em->flush();

        return $email;
    }

    /**
     * Saves a stat for an email sent to the contact at the given date, with its tokens when given.
     *
     * @param Lead                      $lead     the contact the email was sent to
     * @param Email|null                $email    the email that was sent, or null for none
     * @param \DateTime                 $dateSent when the email was sent
     * @param array<string, mixed>|null $tokens
     *
     * @return EmailStat the saved stat
     */
    public function createEmailStat(
        Lead $lead,
        ?Email $email,
        \DateTime $dateSent,
        ?array $tokens = null,
    ): EmailStat {
        $stat = new EmailStat();
        $stat->setLead($lead);
        if (null !== $email) {
            $stat->setEmail($email);
        }
        $address = $lead->getEmail();

        if (null !== $address && !is_string($address)) {
            throw new \UnexpectedValueException('The contact of a test stat has an email that is not text.');
        }

        $stat->setEmailAddress($address);
        $stat->setDateSent($dateSent);
        $stat->setTrackingHash(bin2hex(random_bytes(16)));
        if (null !== $tokens) {
            $stat->setTokens($tokens);
        }
        $this->em->persist($stat);
        $this->em->flush();

        return $stat;
    }

    /**
     * Saves a device open for the stat at the given date, with a new IP address.
     *
     * @param EmailStat $stat       the stat the open belongs to
     * @param \DateTime $dateOpened when the email was opened
     *
     * @return StatDevice the saved device row
     */
    public function createEmailStatDevice(EmailStat $stat, \DateTime $dateOpened): StatDevice
    {
        $ipAddress = $this->createIpAddress();

        $statDevice = new StatDevice();
        $statDevice->setStat($stat);
        $statDevice->setIpAddress($ipAddress);
        $statDevice->setDateOpened($dateOpened);
        $this->em->persist($statDevice);
        $this->em->flush();

        return $statDevice;
    }

    /**
     * Creates a page hit for the contact at the given date, with a new IP address.
     *
     * @param Lead       $lead    the contact that visited the page
     * @param \DateTime  $dateHit when the page was hit
     * @param Email|null $email   the email the visit came from, or null for none
     *
     * @return Hit the saved hit
     */
    public function createPageHit(Lead $lead, \DateTime $dateHit, ?Email $email = null): Hit
    {
        $ipAddress = $this->createIpAddress();

        $hit = new Hit();
        $hit->setLead($lead);
        $hit->setIpAddress($ipAddress);
        $hit->setDateHit($dateHit);
        $hit->setCode(200);
        $hit->setUrl('https://example.com/test-page');
        $hit->setTrackingId(bin2hex(random_bytes(16)));
        if (null !== $email) {
            $hit->setEmail($email);
        }
        $this->em->persist($hit);
        $this->em->flush();

        return $hit;
    }

    /**
     * Returns the date and time this many days before now.
     *
     * @param int $days how many days back
     *
     * @return \DateTime the date that many days ago
     */
    public function daysAgo(int $days): \DateTime
    {
        return (new \DateTime())->modify("-{$days} days");
    }

    /**
     * Saves an IP address row holding this address.
     *
     * @param string $ip the address to save
     *
     * @return IpAddress the saved address
     */
    public function createIpAddress(string $ip = '127.0.0.1'): IpAddress
    {
        $ipAddress = new IpAddress($ip);
        $this->em->persist($ipAddress);
        $this->em->flush();

        return $ipAddress;
    }

    /**
     * Links an IP address to a contact, which Mautic stores in lead_ips_xref.
     *
     * @param Lead      $contact the contact that used the address
     * @param IpAddress $ip      the address to link
     *
     * @return void
     */
    public function addIpAddressToContact(Lead $contact, IpAddress $ip): void
    {
        $contact->addIpAddress($ip);
        $this->em->persist($contact);
        $this->em->flush();
    }

    /**
     * Saves an IP address row with this ID, so a test can place it anywhere in the ID range.
     *
     * @param int    $id the ID the new row gets
     * @param string $ip the address the new row holds
     *
     * @return void
     */
    public function createIpAddressWithId(int $id, string $ip = '192.0.2.1'): void
    {
        $this->em->getConnection()->insert(MAUTIC_TABLE_PREFIX.'ip_addresses', ['id' => $id, 'ip_address' => $ip, 'ip_details' => 'a:0:{}']);
    }

    /**
     * Creates a table as another application would in the same database, with two rows from 2020 and the free space of a deleted third one.
     * It is a MyISAM table, because the database always knows the exact free space of one, and only an optimization gives that space back.
     *
     * @param string $table the full table name, which gets no Mautic prefix
     *
     * @return void
     */
    public function createOtherApplicationTable(string $table): void
    {
        $connection = $this->em->getConnection();
        $connection->executeStatement('CREATE TABLE '.$table.' (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, date_added DATETIME NOT NULL) ENGINE = MyISAM');
        $connection->executeStatement('INSERT INTO '.$table." (date_added) VALUES ('2020-01-01 00:00:00'), ('2020-01-01 00:00:00'), ('2020-01-01 00:00:00')");
        $connection->executeStatement('DELETE FROM '.$table.' WHERE id = 1');
    }

    /**
     * Returns the space that deleted rows left free inside a table, which an optimization brings down to 0.
     *
     * @param string $table the full table name
     *
     * @return int the free space in bytes
     */
    public function freeSpaceOf(string $table): int
    {
        return DatabaseValue::toInt($this->em->getConnection()->fetchOne('SELECT DATA_FREE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$table]));
    }
}
