<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Functional;

use Mautic\CampaignBundle\Entity\LeadEventLog as CampaignLeadEventLog;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Stat as EmailStat;
use Mautic\EmailBundle\Entity\StatDevice;
use Mautic\LeadBundle\Entity\LeadEventLog;
use Mautic\PageBundle\Entity\Hit;
use MauticPlugin\HousekeepingBundle\Tests\Fixtures\FixtureHelper;
use PHPUnit\Framework\Attributes\DataProvider;

final class EventLogCleanupCommandTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    private FixtureHelper $fixtureHelper;

    /**
     * Creates the fixture helper on the test's entity manager.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtureHelper = new FixtureHelper($this->em);
    }

    /**
     * Prints that Housekeeping is not enabled when the plugin is turned off.
     *
     * @return void
     */
    public function testCommandReturnsMessageWhenPluginDisabled(): void
    {
        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old' => 30,
        ]);

        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('Mautic Housekeeping is currently not enabled', $output);
    }

    /**
     * Cleans every table except email stat tokens when no table option is given, keeping the contact's last campaign event log.
     *
     * @return void
     */
    public function testDefaultBehaviorCleansAllTablesExceptTokens(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact  = $this->fixtureHelper->createContact('default@test.com');
        $campaign = $this->fixtureHelper->createCampaign('Test Campaign');

        $conditionEvent = $this->fixtureHelper->createCampaignEvent(
            $campaign,
            'Has valid email address',
            'email.validate.address',
            'condition'
        );
        $actionEvent = $this->fixtureHelper->createCampaignEvent(
            $campaign,
            'Send email',
            'email.send',
            'action',
            $conditionEvent
        );

        $oldDate = $this->fixtureHelper->daysAgo(400);

        $this->fixtureHelper->createCampaignLeadEventLog($contact, $campaign, $conditionEvent, $oldDate);
        $this->fixtureHelper->createCampaignLeadEventLog($contact, $campaign, $actionEvent, $oldDate);
        $this->fixtureHelper->createLeadEventLog($contact, $oldDate);
        $this->fixtureHelper->createPageHit($contact, $oldDate);

        $email = $this->fixtureHelper->createEmail('Old Email', false);
        $stat  = $this->fixtureHelper->createEmailStat($contact, $email, $oldDate, ['token1' => 'value1']);
        $this->fixtureHelper->createEmailStatDevice($stat, $oldDate);

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping');

        $this->em->clear();

        $this->assertCount(1, $this->em->getRepository(CampaignLeadEventLog::class)->findBy(['lead' => $contact->getId()]));
        $this->assertCount(0, $this->em->getRepository(LeadEventLog::class)->findBy(['lead' => $contact->getId()]));
        $this->assertCount(0, $this->em->getRepository(Hit::class)->findBy(['lead' => $contact->getId()]));

        $emailStats = $this->em->getRepository(EmailStat::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(0, $emailStats);

        $this->assertCount(0, $this->em->getRepository(StatDevice::class)->findBy(['stat' => $stat->getId()]));

        $output = $commandTester->getDisplay();
        $this->assertStringNotContainsString('email_stats_tokens', $output);
    }

    /**
     * Deletes contact event logs older than 365 days by default and keeps newer ones.
     *
     * @return void
     */
    public function testDaysOldDefaultIs365(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('days-old@test.com');

        $recentDate = $this->fixtureHelper->daysAgo(364);
        $this->fixtureHelper->createLeadEventLog($contact, $recentDate);

        $oldDate = $this->fixtureHelper->daysAgo(366);
        $this->fixtureHelper->createLeadEventLog($contact, $oldDate);

        $this->testSymfonyCommand('mautic:housekeeping', ['-l' => true]);

        $this->em->clear();

        $logs = $this->em->getRepository(LeadEventLog::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(1, $logs);
    }

    /**
     * Deletes contact event logs older than the age given in --days-old and keeps newer ones.
     *
     * @return void
     */
    public function testDaysOldParameterAffectsThreshold(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('threshold@test.com');

        $recentDate = $this->fixtureHelper->daysAgo(25);
        $this->fixtureHelper->createLeadEventLog($contact, $recentDate);

        $oldDate = $this->fixtureHelper->daysAgo(35);
        $this->fixtureHelper->createLeadEventLog($contact, $oldDate);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old' => 30,
            '-l'         => true,
        ]);

        $this->em->clear();

        $logs = $this->em->getRepository(LeadEventLog::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(1, $logs);
    }

    /**
     * Keeps every old contact event log on a dry run.
     *
     * @return void
     */
    public function testDryRunDoesNotDeleteRecords(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('dryrun@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $this->fixtureHelper->createLeadEventLog($contact, $oldDate);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old' => 30,
            '-l'         => true,
            '--dry-run'  => true,
        ]);

        $this->em->clear();

        $logs = $this->em->getRepository(LeadEventLog::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(1, $logs);
    }

    /**
     * Reports on a dry run how many contact event logs would have been deleted.
     *
     * @return void
     */
    public function testDryRunShowsCorrectCount(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('dryrun-count@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $this->fixtureHelper->createLeadEventLog($contact, $oldDate);
        $this->fixtureHelper->createLeadEventLog($contact, $oldDate);
        $this->fixtureHelper->createLeadEventLog($contact, $oldDate);

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old' => 30,
            '-l'         => true,
            '--dry-run'  => true,
        ]);

        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('3 lead_event_log', $output);
        $this->assertStringContainsString('would have been deleted', $output);
        $this->assertStringContainsString('This is a dry run', $output);
    }

    /**
     * Cleans only campaign event logs when --campaign-lead is given, keeping the last one and every contact event log.
     *
     * @return void
     */
    public function testCampaignLeadFlagOnlyAffectsCampaignLeadEventLog(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact  = $this->fixtureHelper->createContact('campaign-only@test.com');
        $campaign = $this->fixtureHelper->createCampaign('Campaign Flag Test');
        $event    = $this->fixtureHelper->createCampaignEvent($campaign);
        $oldDate  = $this->fixtureHelper->daysAgo(400);

        $this->fixtureHelper->createCampaignLeadEventLog($contact, $campaign, $event, $oldDate, 1);
        $this->fixtureHelper->createCampaignLeadEventLog($contact, $campaign, $event, $oldDate, 2);
        $this->fixtureHelper->createLeadEventLog($contact, $oldDate);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'      => 30,
            '--campaign-lead' => true,
        ]);

        $this->em->clear();

        $this->assertCount(1, $this->em->getRepository(CampaignLeadEventLog::class)->findBy(['lead' => $contact->getId()]));

        $this->assertCount(1, $this->em->getRepository(LeadEventLog::class)->findBy(['lead' => $contact->getId()]));
    }

    /**
     * Cleans only contact event logs when --lead is given and keeps campaign event logs.
     *
     * @return void
     */
    public function testLeadFlagOnlyAffectsLeadEventLog(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact  = $this->fixtureHelper->createContact('lead-only@test.com');
        $campaign = $this->fixtureHelper->createCampaign('Lead Flag Test');
        $event    = $this->fixtureHelper->createCampaignEvent($campaign);
        $oldDate  = $this->fixtureHelper->daysAgo(400);

        $this->fixtureHelper->createCampaignLeadEventLog($contact, $campaign, $event, $oldDate);
        $this->fixtureHelper->createLeadEventLog($contact, $oldDate);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old' => 30,
            '--lead'     => true,
        ]);

        $this->em->clear();

        $this->assertCount(0, $this->em->getRepository(LeadEventLog::class)->findBy(['lead' => $contact->getId()]));

        $this->assertCount(1, $this->em->getRepository(CampaignLeadEventLog::class)->findBy(['lead' => $contact->getId()]));
    }

    /**
     * Deletes old email stats and their device rows when --email-stats is given, and keeps contact event logs.
     *
     * @return void
     */
    public function testEmailStatsFlagCleansEmailStatsAndDevices(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('email-stats@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $email = $this->fixtureHelper->createEmail('Unpublished Email', false);
        $stat  = $this->fixtureHelper->createEmailStat($contact, $email, $oldDate);
        $this->fixtureHelper->createEmailStatDevice($stat, $oldDate);

        $this->fixtureHelper->createLeadEventLog($contact, $oldDate);

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'    => 30,
            '--email-stats' => true,
        ]);

        $this->em->clear();

        $this->assertCount(0, $this->em->getRepository(EmailStat::class)->findBy(['lead' => $contact->getId()]));

        $this->assertCount(0, $this->em->getRepository(StatDevice::class)->findBy(['stat' => $stat->getId()]));
        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('email_stats_devices', $output);

        $this->assertCount(1, $this->em->getRepository(LeadEventLog::class)->findBy(['lead' => $contact->getId()]));
    }

    /**
     * Deletes only old page hits when --page-hits is given and keeps contact event logs.
     *
     * @return void
     */
    public function testPageHitsFlagOnlyAffectsPageHits(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('page-hits@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $this->fixtureHelper->createPageHit($contact, $oldDate);
        $this->fixtureHelper->createLeadEventLog($contact, $oldDate);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'   => 30,
            '--page-hits'  => true,
        ]);

        $this->em->clear();

        $this->assertCount(0, $this->em->getRepository(Hit::class)->findBy(['lead' => $contact->getId()]));

        $this->assertCount(1, $this->em->getRepository(LeadEventLog::class)->findBy(['lead' => $contact->getId()]));
    }

    /**
     * Sets the tokens of old email stats to NULL when --email-stats-tokens is given, keeping the stats themselves.
     *
     * @return void
     */
    public function testEmailStatsTokensFlagOnlySetsTokensToNull(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('tokens@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $email = $this->fixtureHelper->createEmail('Tokens Test Email', true);
        $this->fixtureHelper->createEmailStat($contact, $email, $oldDate, ['token1' => 'value1', 'token2' => 'value2']);

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'           => 30,
            '--email-stats-tokens' => true,
        ]);

        $this->em->clear();

        $stats = $this->em->getRepository(EmailStat::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(1, $stats);
        $this->assertNull($stats[0]->getTokens());

        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('email_stats_tokens', $output);
        $this->assertStringContainsString('set to NULL', $output);
    }

    /**
     * Rejects --email-stats-tokens combined with --campaign-lead and exits with code 1.
     *
     * @return void
     */
    public function testTokensFlagCannotCombineWithCampaignLead(): void
    {
        $this->fixtureHelper->enablePlugin();

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--email-stats-tokens' => true,
            '--campaign-lead'      => true,
        ]);

        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('combination of', $output);
        $this->assertStringContainsString('flag', $output);
        $this->assertStringContainsString('not supported', $output);
        $this->assertSame(1, $commandTester->getStatusCode());
    }

    /**
     * Rejects --email-stats-tokens combined with --lead and exits with code 1.
     *
     * @return void
     */
    public function testTokensFlagCannotCombineWithLead(): void
    {
        $this->fixtureHelper->enablePlugin();

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--email-stats-tokens' => true,
            '--lead'               => true,
        ]);

        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('combination of', $output);
        $this->assertStringContainsString('flag', $output);
        $this->assertStringContainsString('not supported', $output);
        $this->assertSame(1, $commandTester->getStatusCode());
    }

    /**
     * Rejects --email-stats-tokens combined with --email-stats and exits with code 1.
     *
     * @return void
     */
    public function testTokensFlagCannotCombineWithEmailStats(): void
    {
        $this->fixtureHelper->enablePlugin();

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--email-stats-tokens' => true,
            '--email-stats'        => true,
        ]);

        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('combination of', $output);
        $this->assertStringContainsString('flag', $output);
        $this->assertStringContainsString('not supported', $output);
        $this->assertSame(1, $commandTester->getStatusCode());
    }

    /**
     * Accepts --email-stats-tokens with --dry-run, reporting the tokens that would be set to NULL and leaving them in place.
     *
     * @return void
     */
    public function testTokensFlagCanCombineWithDryRun(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('tokens-dryrun@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);
        $email   = $this->fixtureHelper->createEmail('Tokens Dry Run Email', true);
        $this->fixtureHelper->createEmailStat($contact, $email, $oldDate, ['token1' => 'value1']);

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'           => 30,
            '--email-stats-tokens' => true,
            '--dry-run'            => true,
        ]);

        $this->em->clear();

        $stats = $this->em->getRepository(EmailStat::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(1, $stats);
        $this->assertNotNull($stats[0]->getTokens());

        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('will be set to NULL', $output);
        $this->assertStringContainsString('This is a dry run', $output);
        $this->assertSame(0, $commandTester->getStatusCode());
    }

    /**
     * Cleans campaign and contact event logs together when both options are given, and leaves page hits alone.
     *
     * @return void
     */
    public function testMultipleTableFlagsCanCombine(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact  = $this->fixtureHelper->createContact('multi-flags@test.com');
        $campaign = $this->fixtureHelper->createCampaign('Multi Flag Test');
        $event    = $this->fixtureHelper->createCampaignEvent($campaign);
        $oldDate  = $this->fixtureHelper->daysAgo(400);

        $this->fixtureHelper->createCampaignLeadEventLog($contact, $campaign, $event, $oldDate, 1);
        $this->fixtureHelper->createCampaignLeadEventLog($contact, $campaign, $event, $oldDate, 2);
        $this->fixtureHelper->createLeadEventLog($contact, $oldDate);
        $this->fixtureHelper->createPageHit($contact, $oldDate);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'      => 30,
            '--campaign-lead' => true,
            '--lead'          => true,
        ]);

        $this->em->clear();

        $this->assertCount(1, $this->em->getRepository(CampaignLeadEventLog::class)->findBy(['lead' => $contact->getId()]));
        $this->assertCount(0, $this->em->getRepository(LeadEventLog::class)->findBy(['lead' => $contact->getId()]));

        $this->assertCount(1, $this->em->getRepository(Hit::class)->findBy(['lead' => $contact->getId()]));
    }

    /**
     * Cleans the campaign event logs of the campaign given in --cmp-id only.
     *
     * @return void
     */
    public function testCampaignIdFilterOnlyAffectsSpecificCampaign(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact   = $this->fixtureHelper->createContact('cmp-filter@test.com');
        $campaign1 = $this->fixtureHelper->createCampaign('Campaign 1');
        $campaign2 = $this->fixtureHelper->createCampaign('Campaign 2');
        $event1    = $this->fixtureHelper->createCampaignEvent($campaign1);
        $event2    = $this->fixtureHelper->createCampaignEvent($campaign2);
        $oldDate   = $this->fixtureHelper->daysAgo(400);

        $this->fixtureHelper->createCampaignLeadEventLog($contact, $campaign1, $event1, $oldDate, 1);
        $this->fixtureHelper->createCampaignLeadEventLog($contact, $campaign1, $event1, $oldDate, 2);
        $this->fixtureHelper->createCampaignLeadEventLog($contact, $campaign2, $event2, $oldDate);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old' => 30,
            '--cmp-id'   => $campaign1->getId(),
        ]);

        $this->em->clear();

        $this->assertCount(1, $this->em->getRepository(CampaignLeadEventLog::class)->findBy(['campaign' => $campaign1->getId()]));

        $this->assertCount(1, $this->em->getRepository(CampaignLeadEventLog::class)->findBy(['campaign' => $campaign2->getId()]));
    }

    /**
     * Treats --cmp-id as --campaign-lead, cleaning campaign event logs and keeping contact event logs.
     *
     * @return void
     */
    public function testCampaignIdImpliesCampaignLeadFlag(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact  = $this->fixtureHelper->createContact('cmp-implies@test.com');
        $campaign = $this->fixtureHelper->createCampaign('Implied Campaign');
        $event    = $this->fixtureHelper->createCampaignEvent($campaign);
        $oldDate  = $this->fixtureHelper->daysAgo(400);

        $this->fixtureHelper->createCampaignLeadEventLog($contact, $campaign, $event, $oldDate, 1);
        $this->fixtureHelper->createCampaignLeadEventLog($contact, $campaign, $event, $oldDate, 2);
        $this->fixtureHelper->createLeadEventLog($contact, $oldDate);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old' => 30,
            '--cmp-id'   => $campaign->getId(),
        ]);

        $this->em->clear();

        $this->assertCount(1, $this->em->getRepository(CampaignLeadEventLog::class)->findBy(['lead' => $contact->getId()]));

        $this->assertCount(1, $this->em->getRepository(LeadEventLog::class)->findBy(['lead' => $contact->getId()]));
    }

    /**
     * Keeps only the last campaign event log of a contact who went through the campaign several times.
     *
     * @return void
     */
    public function testPreservesLastEventPerCampaignLeadCombinationWithRotations(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact  = $this->fixtureHelper->createContact('preserve-rotation@test.com');
        $campaign = $this->fixtureHelper->createCampaign('Preserve Campaign Rotation');
        $event    = $this->fixtureHelper->createCampaignEvent($campaign);

        $oldDate1 = $this->fixtureHelper->daysAgo(400);
        $oldDate2 = $this->fixtureHelper->daysAgo(401);
        $oldDate3 = $this->fixtureHelper->daysAgo(402);

        $this->fixtureHelper->createCampaignLeadEventLog($contact, $campaign, $event, $oldDate3, 1);
        $this->fixtureHelper->createCampaignLeadEventLog($contact, $campaign, $event, $oldDate2, 2);
        $log3 = $this->fixtureHelper->createCampaignLeadEventLog($contact, $campaign, $event, $oldDate1, 3);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'      => 30,
            '--campaign-lead' => true,
        ]);

        $this->em->clear();

        $logs = $this->em->getRepository(CampaignLeadEventLog::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(1, $logs);
        $this->assertEquals($log3->getId(), $logs[0]->getId());
    }

    /**
     * Keeps only the last campaign event log of a contact who passed several events of a campaign once.
     *
     * @return void
     */
    public function testPreservesLastEventLogWithMultipleEventsNoRotation(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact  = $this->fixtureHelper->createContact('preserve-multi-events@test.com');
        $campaign = $this->fixtureHelper->createCampaign('Multi Event Campaign');

        $conditionEvent = $this->fixtureHelper->createCampaignEvent(
            $campaign,
            'Has valid email address',
            'email.validate.address',
            'condition'
        );
        $actionEvent = $this->fixtureHelper->createCampaignEvent(
            $campaign,
            'Send email',
            'email.send',
            'action',
            $conditionEvent
        );

        $oldDate = $this->fixtureHelper->daysAgo(400);

        $this->fixtureHelper->createCampaignLeadEventLog($contact, $campaign, $conditionEvent, $oldDate);
        $lastLog = $this->fixtureHelper->createCampaignLeadEventLog($contact, $campaign, $actionEvent, $oldDate);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'      => 30,
            '--campaign-lead' => true,
        ]);

        $this->em->clear();

        $logs = $this->em->getRepository(CampaignLeadEventLog::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(1, $logs);
        $this->assertEquals($lastLog->getId(), $logs[0]->getId());
    }

    /**
     * Keeps the last campaign event log of each contact when several contacts passed several events.
     *
     * @return void
     */
    public function testPreservesLastEventLogForMultipleContactsWithMultipleEvents(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact1 = $this->fixtureHelper->createContact('multi-contact1@test.com');
        $contact2 = $this->fixtureHelper->createContact('multi-contact2@test.com');
        $campaign = $this->fixtureHelper->createCampaign('Multi Contact Campaign');

        $conditionEvent = $this->fixtureHelper->createCampaignEvent(
            $campaign,
            'Has valid email address',
            'email.validate.address',
            'condition'
        );
        $actionEvent = $this->fixtureHelper->createCampaignEvent(
            $campaign,
            'Send email',
            'email.send',
            'action',
            $conditionEvent
        );

        $oldDate = $this->fixtureHelper->daysAgo(400);

        $this->fixtureHelper->createCampaignLeadEventLog($contact1, $campaign, $conditionEvent, $oldDate);
        $lastLogContact1 = $this->fixtureHelper->createCampaignLeadEventLog($contact1, $campaign, $actionEvent, $oldDate);

        $this->fixtureHelper->createCampaignLeadEventLog($contact2, $campaign, $conditionEvent, $oldDate);
        $lastLogContact2 = $this->fixtureHelper->createCampaignLeadEventLog($contact2, $campaign, $actionEvent, $oldDate);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'      => 30,
            '--campaign-lead' => true,
        ]);

        $this->em->clear();

        $logsContact1 = $this->em->getRepository(CampaignLeadEventLog::class)->findBy(['lead' => $contact1->getId()]);
        $this->assertCount(1, $logsContact1);
        $this->assertEquals($lastLogContact1->getId(), $logsContact1[0]->getId());

        $logsContact2 = $this->em->getRepository(CampaignLeadEventLog::class)->findBy(['lead' => $contact2->getId()]);
        $this->assertCount(1, $logsContact2);
        $this->assertEquals($lastLogContact2->getId(), $logsContact2[0]->getId());
    }

    /**
     * Deletes old email stats of unpublished and expired emails and keeps those of published emails.
     *
     * @return void
     */
    public function testOnlyDeletesEmailStatsForUnpublishedEmails(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('email-rules@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $publishedEmail = $this->fixtureHelper->createEmail('Published Email', true);
        $this->fixtureHelper->createEmailStat($contact, $publishedEmail, $oldDate);

        $unpublishedEmail = $this->fixtureHelper->createEmail('Unpublished Email', false);
        $this->fixtureHelper->createEmailStat($contact, $unpublishedEmail, $oldDate);

        $expiredEmail = $this->fixtureHelper->createEmail('Expired Email', true, $this->fixtureHelper->daysAgo(500));
        $this->fixtureHelper->createEmailStat($contact, $expiredEmail, $oldDate);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'    => 30,
            '--email-stats' => true,
        ]);

        $this->em->clear();

        $stats = $this->em->getRepository(EmailStat::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(1, $stats);
        $this->assertEquals($publishedEmail->getId(), self::emailIdOf($stats[0]));
    }

    /**
     * Deletes old email stats that belong to no email and keeps those of a published email.
     *
     * @return void
     */
    public function testDeletesEmailStatsWithNullEmailId(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('orphan@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $this->fixtureHelper->createEmailStat($contact, null, $oldDate);

        $email = $this->fixtureHelper->createEmail('Valid Email', true);
        $this->fixtureHelper->createEmailStat($contact, $email, $oldDate);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'    => 30,
            '--email-stats' => true,
        ]);

        $this->em->clear();

        $stats = $this->em->getRepository(EmailStat::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(1, $stats);
        $this->assertInstanceOf(\Mautic\EmailBundle\Entity\Email::class, $stats[0]->getEmail());
    }

    /**
     * Keeps the email stats of an email given in --exclude-emails and deletes the others.
     *
     * @return void
     */
    public function testExcludeEmailsPreservesSpecificEmailStats(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('exclude-stats@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $excludedEmail = $this->fixtureHelper->createEmail('Excluded Email', false);
        $otherEmail    = $this->fixtureHelper->createEmail('Other Unpublished Email', false);

        $this->fixtureHelper->createEmailStat($contact, $excludedEmail, $oldDate);
        $this->fixtureHelper->createEmailStat($contact, $otherEmail, $oldDate);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'       => 30,
            '--email-stats'    => true,
            '--exclude-emails' => (string) $excludedEmail->getId(),
        ]);

        $this->em->clear();

        $stats = $this->em->getRepository(EmailStat::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(1, $stats);
        $this->assertEquals($excludedEmail->getId(), self::emailIdOf($stats[0]));
    }

    /**
     * Keeps the stat tokens of an email given in --exclude-emails and sets the others to NULL.
     *
     * @return void
     */
    public function testExcludeEmailsPreservesTokensForSpecificEmails(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('exclude-tokens@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $excludedEmail = $this->fixtureHelper->createEmail('Excluded Tokens Email', true);
        $otherEmail    = $this->fixtureHelper->createEmail('Other Tokens Email', true);

        $this->fixtureHelper->createEmailStat($contact, $excludedEmail, $oldDate, ['token1' => 'value1']);
        $this->fixtureHelper->createEmailStat($contact, $otherEmail, $oldDate, ['token2' => 'value2']);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'           => 30,
            '--email-stats-tokens' => true,
            '--exclude-emails'     => (string) $excludedEmail->getId(),
        ]);

        $this->em->clear();

        $allStats = $this->em->getRepository(EmailStat::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(2, $allStats);

        $statsById = [];
        foreach ($allStats as $stat) {
            $statsById[self::emailIdOf($stat)] = $stat;
        }

        $this->assertNotNull($statsById[$excludedEmail->getId()]->getTokens());
        $this->assertNull($statsById[$otherEmail->getId()]->getTokens());
    }

    /**
     * Deletes the old stats of no email when --exclude-emails keeps the stats of a listed email.
     *
     * @return void
     */
    public function testExcludeEmailsStillDeletesStatsOfNoEmail(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('exclude-no-email@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $excludedEmail = $this->fixtureHelper->createEmail('Excluded Email Beside No Email', false);

        $this->fixtureHelper->createEmailStat($contact, $excludedEmail, $oldDate);
        $this->fixtureHelper->createEmailStat($contact, null, $oldDate);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'       => 30,
            '--email-stats'    => true,
            '--exclude-emails' => (string) $excludedEmail->getId(),
        ]);

        $this->em->clear();

        $stats = $this->em->getRepository(EmailStat::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(1, $stats);
        $this->assertEquals($excludedEmail->getId(), self::emailIdOf($stats[0]));
    }

    /**
     * Sets the old tokens of a stat of no email to NULL when --exclude-emails keeps the tokens of a listed email.
     *
     * @return void
     */
    public function testExcludeEmailsStillClearsTokensOfNoEmail(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('exclude-no-email-tokens@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $excludedEmail = $this->fixtureHelper->createEmail('Excluded Tokens Beside No Email', true);

        $excludedStat = $this->fixtureHelper->createEmailStat($contact, $excludedEmail, $oldDate, ['token1' => 'value1']);
        $noEmailStat  = $this->fixtureHelper->createEmailStat($contact, null, $oldDate, ['token2' => 'value2']);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'           => 30,
            '--email-stats-tokens' => true,
            '--exclude-emails'     => (string) $excludedEmail->getId(),
        ]);

        $this->em->clear();

        $keptStat    = $this->em->getRepository(EmailStat::class)->find($excludedStat->getId());
        $clearedStat = $this->em->getRepository(EmailStat::class)->find($noEmailStat->getId());

        $this->assertInstanceOf(EmailStat::class, $keptStat);
        $this->assertInstanceOf(EmailStat::class, $clearedStat);
        $this->assertNotNull($keptStat->getTokens());
        $this->assertNull($clearedStat->getTokens());
    }

    /**
     * Keeps the stats and device rows of an email given in --exclude-emails and deletes the others.
     *
     * @return void
     */
    public function testExcludeEmailsPreservesDevicesForSpecificEmails(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('exclude-devices@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $excludedEmail = $this->fixtureHelper->createEmail('Excluded Devices Email', false);
        $otherEmail    = $this->fixtureHelper->createEmail('Other Devices Email', false);

        $excludedStat = $this->fixtureHelper->createEmailStat($contact, $excludedEmail, $oldDate);
        $otherStat    = $this->fixtureHelper->createEmailStat($contact, $otherEmail, $oldDate);
        $this->fixtureHelper->createEmailStatDevice($excludedStat, $oldDate);
        $this->fixtureHelper->createEmailStatDevice($otherStat, $oldDate);

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'       => 30,
            '--email-stats'    => true,
            '--exclude-emails' => (string) $excludedEmail->getId(),
        ]);

        $this->em->clear();

        $stats = $this->em->getRepository(EmailStat::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(1, $stats);
        $this->assertEquals($excludedEmail->getId(), self::emailIdOf($stats[0]));

        $this->assertCount(1, $this->em->getRepository(StatDevice::class)->findBy(['stat' => $excludedStat->getId()]));
        $this->assertCount(0, $this->em->getRepository(StatDevice::class)->findBy(['stat' => $otherStat->getId()]));

        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('email_stats_devices', $output);
    }

    /**
     * Keeps old page hits of an email given in --exclude-emails and recent hits, and deletes the other old hits.
     *
     * @return void
     */
    public function testExcludeEmailsPreservesPageHitsForSpecificEmails(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('exclude-hits@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $excludedEmail = $this->fixtureHelper->createEmail('Excluded Hits Email', true);
        $otherEmail    = $this->fixtureHelper->createEmail('Other Hits Email', true);

        $excludedHit = $this->fixtureHelper->createPageHit($contact, $oldDate, $excludedEmail);
        $recentHit   = $this->fixtureHelper->createPageHit($contact, $this->fixtureHelper->daysAgo(10), $otherEmail);
        $this->fixtureHelper->createPageHit($contact, $oldDate, $otherEmail);
        $this->fixtureHelper->createPageHit($contact, $oldDate);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'       => 30,
            '--page-hits'      => true,
            '--exclude-emails' => (string) $excludedEmail->getId(),
        ]);

        $this->em->clear();

        $hits = $this->em->getRepository(Hit::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(2, $hits);

        $hitIds = array_map(static fn (Hit $hit): int => (int) $hit->getId(), $hits);
        $this->assertContains((int) $excludedHit->getId(), $hitIds);
        $this->assertContains((int) $recentHit->getId(), $hitIds);
    }

    /**
     * Keeps the page hits of an email given in --exclude-emails when no table option is given.
     *
     * @return void
     */
    public function testExcludeEmailsPreservesPageHitsInDefaultCleanup(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('exclude-hits-default@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $excludedEmail = $this->fixtureHelper->createEmail('Excluded Default Hits Email', true);

        $excludedHit = $this->fixtureHelper->createPageHit($contact, $oldDate, $excludedEmail);
        $this->fixtureHelper->createPageHit($contact, $oldDate);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--exclude-emails' => (string) $excludedEmail->getId(),
        ]);

        $this->em->clear();

        $hits = $this->em->getRepository(Hit::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(1, $hits);
        $this->assertEquals($excludedHit->getId(), $hits[0]->getId());
    }

    /**
     * Counts on a dry run only the page hits outside the emails given in --exclude-emails, and deletes none.
     *
     * @return void
     */
    public function testExcludeEmailsPageHitsDryRunShowsCorrectCounts(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('exclude-hits-dryrun@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $excludedEmail = $this->fixtureHelper->createEmail('Excluded Dry Run Hits Email', true);
        $otherEmail    = $this->fixtureHelper->createEmail('Other Dry Run Hits Email', true);

        $this->fixtureHelper->createPageHit($contact, $oldDate, $excludedEmail);
        $this->fixtureHelper->createPageHit($contact, $oldDate, $otherEmail);
        $this->fixtureHelper->createPageHit($contact, $oldDate);

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'       => 30,
            '--page-hits'      => true,
            '--dry-run'        => true,
            '--exclude-emails' => (string) $excludedEmail->getId(),
        ]);

        $this->em->clear();

        $this->assertCount(3, $this->em->getRepository(Hit::class)->findBy(['lead' => $contact->getId()]));

        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('2 page_hits', $output);
        $this->assertStringContainsString('would have been deleted', $output);
        $this->assertStringContainsString('This is a dry run', $output);
    }

    /**
     * Keeps the email stats of every email in a comma-separated --exclude-emails list.
     *
     * @return void
     */
    public function testExcludeEmailsAcceptsMultipleIds(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('exclude-multi@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $email1 = $this->fixtureHelper->createEmail('Excluded Email 1', false);
        $email2 = $this->fixtureHelper->createEmail('Excluded Email 2', false);
        $email3 = $this->fixtureHelper->createEmail('To Be Deleted Email', false);

        $this->fixtureHelper->createEmailStat($contact, $email1, $oldDate);
        $this->fixtureHelper->createEmailStat($contact, $email2, $oldDate);
        $this->fixtureHelper->createEmailStat($contact, $email3, $oldDate);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'       => 30,
            '--email-stats'    => true,
            '--exclude-emails' => $email1->getId().','.$email2->getId(),
        ]);

        $this->em->clear();

        $stats = $this->em->getRepository(EmailStat::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(2, $stats);

        $emailIds = array_map(static fn (EmailStat $s): ?int => self::emailIdOf($s), $stats);
        $this->assertContains($email1->getId(), $emailIds);
        $this->assertContains($email2->getId(), $emailIds);
        $this->assertNotContains($email3->getId(), $emailIds);
    }

    /**
     * Still deletes old contact event logs when --exclude-emails is given with --lead.
     *
     * @return void
     */
    public function testExcludeEmailsHasNoEffectOnNonEmailOperations(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('exclude-no-effect@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $this->fixtureHelper->createLeadEventLog($contact, $oldDate);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'       => 30,
            '--lead'           => true,
            '--exclude-emails' => '999',
        ]);

        $this->em->clear();

        $this->assertCount(0, $this->em->getRepository(LeadEventLog::class)->findBy(['lead' => $contact->getId()]));
    }

    /**
     * Warns and still succeeds when --exclude-emails holds no valid ID.
     *
     * @return void
     */
    public function testExcludeEmailsWithInvalidInputIsIgnored(): void
    {
        $this->fixtureHelper->enablePlugin();

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'       => 30,
            '--email-stats'    => true,
            '--exclude-emails' => 'abc,xyz',
        ]);

        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('Warning: --exclude-emails contained no valid IDs', $output);
        $this->assertSame(0, $commandTester->getStatusCode());
    }

    /**
     * Uses the valid IDs of an --exclude-emails list that also holds text.
     *
     * @return void
     */
    public function testExcludeEmailsExtractsValidIdsFromMixedInput(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('exclude-mixed@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $validEmail   = $this->fixtureHelper->createEmail('Valid Excluded Email', false);
        $invalidEmail = $this->fixtureHelper->createEmail('Not Excluded Email', false);

        $this->fixtureHelper->createEmailStat($contact, $validEmail, $oldDate);
        $this->fixtureHelper->createEmailStat($contact, $invalidEmail, $oldDate);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'       => 30,
            '--email-stats'    => true,
            '--exclude-emails' => $validEmail->getId().',abc,xyz',
        ]);

        $this->em->clear();

        $stats = $this->em->getRepository(EmailStat::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(1, $stats);
        $this->assertEquals($validEmail->getId(), self::emailIdOf($stats[0]));
    }

    /**
     * Counts on a dry run only the email stats outside the emails given in --exclude-emails, and deletes none.
     *
     * @return void
     */
    public function testExcludeEmailsDryRunShowsCorrectCounts(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('exclude-dryrun@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $excludedEmail = $this->fixtureHelper->createEmail('Excluded Dry Run Email', false);
        $otherEmail    = $this->fixtureHelper->createEmail('Other Dry Run Email', false);

        $this->fixtureHelper->createEmailStat($contact, $excludedEmail, $oldDate);
        $this->fixtureHelper->createEmailStat($contact, $otherEmail, $oldDate);

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'       => 30,
            '--email-stats'    => true,
            '--dry-run'        => true,
            '--exclude-emails' => (string) $excludedEmail->getId(),
        ]);

        $this->em->clear();

        $stats = $this->em->getRepository(EmailStat::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(2, $stats);

        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('1 email_stats', $output);
        $this->assertStringContainsString('would have been deleted', $output);
        $this->assertStringContainsString('This is a dry run', $output);
    }

    /**
     * Deletes every old contact event log across several batches and keeps the recent one.
     *
     * @return void
     */
    public function testBatchSizeDeletesEveryMatchingRow(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('batch-delete@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        for ($i = 0; $i < 5; ++$i) {
            $this->fixtureHelper->createLeadEventLog($contact, $oldDate);
        }

        $recentLog = $this->fixtureHelper->createLeadEventLog($contact, $this->fixtureHelper->daysAgo(10));

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'   => 30,
            '--lead'       => true,
            '--batch-size' => 2,
        ]);

        $this->em->clear();

        $logs = $this->em->getRepository(LeadEventLog::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(1, $logs);
        $this->assertEquals($recentLog->getId(), $logs[0]->getId());

        $this->assertStringContainsString('5 lead_event_log', $commandTester->getDisplay());
        $this->assertSame(0, $commandTester->getStatusCode());
    }

    /**
     * Moves past a kept email stat between batches and deletes every other old stat and its device rows.
     *
     * @return void
     */
    public function testBatchSizeMovesPastRowsItKeeps(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('batch-keep@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        $unpublishedEmail = $this->fixtureHelper->createEmail('Batch Unpublished Email', false);
        $publishedEmail   = $this->fixtureHelper->createEmail('Batch Published Email', true);

        $firstStat = $this->fixtureHelper->createEmailStat($contact, $unpublishedEmail, $oldDate);
        $keptStat  = $this->fixtureHelper->createEmailStat($contact, $publishedEmail, $oldDate);
        $lastStat  = $this->fixtureHelper->createEmailStat($contact, $unpublishedEmail, $oldDate);
        $this->fixtureHelper->createEmailStatDevice($firstStat, $oldDate);
        $this->fixtureHelper->createEmailStatDevice($lastStat, $oldDate);

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'    => 30,
            '--email-stats' => true,
            '--batch-size'  => 1,
        ]);

        $this->em->clear();

        $stats = $this->em->getRepository(EmailStat::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(1, $stats);
        $this->assertEquals($keptStat->getId(), $stats[0]->getId());

        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('2 email_stats_devices', $output);
        $this->assertStringContainsString('2 email_stats', $output);
    }

    /**
     * Sets the tokens of every old email stat to NULL across several batches.
     *
     * @return void
     */
    public function testBatchSizeSetsTokensToNull(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('batch-tokens@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);
        $email   = $this->fixtureHelper->createEmail('Batch Tokens Email', true);

        for ($i = 0; $i < 3; ++$i) {
            $this->fixtureHelper->createEmailStat($contact, $email, $oldDate, ['token' => 'value']);
        }

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'           => 30,
            '--email-stats-tokens' => true,
            '--batch-size'         => 2,
        ]);

        $this->em->clear();

        $stats = $this->em->getRepository(EmailStat::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(3, $stats);

        foreach ($stats as $stat) {
            $this->assertNull($stat->getTokens());
        }

        $this->assertStringContainsString('3 email_stats_tokens', $commandTester->getDisplay());
    }

    /**
     * Keeps the last campaign event log of a contact when cleaning in batches of one.
     *
     * @return void
     */
    public function testBatchSizePreservesLastCampaignEventLog(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact  = $this->fixtureHelper->createContact('batch-campaign@test.com');
        $campaign = $this->fixtureHelper->createCampaign('Batch Campaign');
        $event    = $this->fixtureHelper->createCampaignEvent($campaign);
        $oldDate  = $this->fixtureHelper->daysAgo(400);

        $this->fixtureHelper->createCampaignLeadEventLog($contact, $campaign, $event, $oldDate, 1);
        $this->fixtureHelper->createCampaignLeadEventLog($contact, $campaign, $event, $oldDate, 2);
        $lastLog = $this->fixtureHelper->createCampaignLeadEventLog($contact, $campaign, $event, $oldDate, 3);

        $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'      => 30,
            '--campaign-lead' => true,
            '--batch-size'    => 1,
        ]);

        $this->em->clear();

        $logs = $this->em->getRepository(CampaignLeadEventLog::class)->findBy(['lead' => $contact->getId()]);
        $this->assertCount(1, $logs);
        $this->assertEquals($lastLog->getId(), $logs[0]->getId());
    }

    /**
     * Counts old contact event logs in batches on a dry run without deleting them.
     *
     * @return void
     */
    public function testBatchSizeDoesNotDeleteOnDryRun(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('batch-dryrun@test.com');
        $oldDate = $this->fixtureHelper->daysAgo(400);

        for ($i = 0; $i < 3; ++$i) {
            $this->fixtureHelper->createLeadEventLog($contact, $oldDate);
        }

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'   => 30,
            '--lead'       => true,
            '--dry-run'    => true,
            '--batch-size' => 2,
        ]);

        $this->em->clear();

        $this->assertCount(3, $this->em->getRepository(LeadEventLog::class)->findBy(['lead' => $contact->getId()]));
        $this->assertStringContainsString('3 lead_event_log', $commandTester->getDisplay());
    }

    /**
     * Rejects a --batch-size that is not a positive whole number and deletes nothing.
     *
     * @dataProvider invalidBatchSizeProvider
     *
     * @param string $batchSize the value given to --batch-size
     *
     * @return void
     */
    #[DataProvider('invalidBatchSizeProvider')]
    public function testInvalidBatchSizeStopsWithoutDeleting(string $batchSize): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact = $this->fixtureHelper->createContact('batch-invalid@test.com');
        $this->fixtureHelper->createLeadEventLog($contact, $this->fixtureHelper->daysAgo(400));

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old'   => 30,
            '--lead'       => true,
            '--batch-size' => $batchSize,
        ]);

        $this->em->clear();

        $this->assertCount(1, $this->em->getRepository(LeadEventLog::class)->findBy(['lead' => $contact->getId()]));
        $this->assertStringContainsString('--batch-size must be a whole number', $commandTester->getDisplay());
        $this->assertSame(1, $commandTester->getStatusCode());
    }

    /**
     * Returns --batch-size values that are not a positive whole number.
     *
     * @return iterable<string, array{string}>
     */
    public static function invalidBatchSizeProvider(): iterable
    {
        yield 'text' => ['abc'];
        yield 'zero' => ['0'];
        yield 'negative' => ['-1'];
        yield 'decimal' => ['1.5'];
    }

    /**
     * Reports 0 deleted contact event logs and keeps a recent one when nothing is old enough.
     *
     * @return void
     */
    public function testNoRecordsToDelete(): void
    {
        $this->fixtureHelper->enablePlugin();

        $contact    = $this->fixtureHelper->createContact('recent@test.com');
        $recentDate = $this->fixtureHelper->daysAgo(10);

        $this->fixtureHelper->createLeadEventLog($contact, $recentDate);

        $commandTester = $this->testSymfonyCommand('mautic:housekeeping', [
            '--days-old' => 30,
            '-l'         => true,
        ]);

        $this->em->clear();

        $this->assertCount(1, $this->em->getRepository(LeadEventLog::class)->findBy(['lead' => $contact->getId()]));

        $this->assertSame(0, $commandTester->getStatusCode());
        $output = $commandTester->getDisplay();
        $this->assertStringContainsString('0 lead_event_log', $output);
    }

    /**
     * Reads the ID of the email a stat belongs to, which every stat these tests read has.
     *
     * @param EmailStat $stat the stat
     *
     * @return int|null the email's ID
     */
    private static function emailIdOf(EmailStat $stat): ?int
    {
        $email = $stat->getEmail();
        self::assertNotNull($email);

        return $email->getId();
    }
}
