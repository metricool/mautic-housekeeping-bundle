<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Functional;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Email;
use MauticPlugin\HousekeepingBundle\Entity\CleanedEmail;
use MauticPlugin\HousekeepingBundle\EventListener\EmailReopenSubscriber;
use MauticPlugin\HousekeepingBundle\Form\Extension\ScheduleSendReopenFormExtension;
use MauticPlugin\HousekeepingBundle\Service\DatabaseValue;
use MauticPlugin\HousekeepingBundle\Service\EmailReopenGuard;
use MauticPlugin\HousekeepingBundle\Tests\Fixtures\FixtureHelper;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

final class EmailReopenGuardTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    private FixtureHelper $fixtureHelper;

    /**
     * Prepares the fixture helper for each test.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtureHelper = new FixtureHelper($this->em);
    }

    /**
     * Rejects, through the API, publishing a segment email the cleanup recorded, and leaves it unpublished.
     *
     * @return void
     */
    public function testApiRejectsPublishingARecordedEmail(): void
    {
        $this->fixtureHelper->enablePlugin();
        $email = $this->closedSegmentEmail('Recorded', 1, 1);
        $this->recordCleanedEmail($email);

        $this->patchEmail($email, ['isPublished' => '1']);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->assertStringContainsString($this->guardMessage(), $this->responseText());
        $this->assertFalse($this->reloaded($email)->getIsPublished());
    }

    /**
     * Rejects, through the API, publishing a segment email with fewer email_stats rows than its sent count.
     *
     * @return void
     */
    public function testApiRejectsPublishingAnEmailWithFewerRowsThanItsSentCount(): void
    {
        $this->fixtureHelper->enablePlugin();
        $email = $this->closedSegmentEmail('Fewer rows', 2, 1);

        $this->patchEmail($email, ['isPublished' => '1']);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->assertStringContainsString($this->guardMessage(), $this->responseText());
        $this->assertFalse($this->reloaded($email)->getIsPublished());
    }

    /**
     * Publishes, through the API, a segment email that kept every row it sent.
     *
     * @return void
     */
    public function testApiPublishesAnEmailThatKeptItsRows(): void
    {
        $this->fixtureHelper->enablePlugin();
        $email = $this->closedSegmentEmail('Kept rows', 1, 1);

        $this->patchEmail($email, ['isPublished' => '1']);

        $this->assertResponseIsSuccessful();
        $this->assertTrue($this->reloaded($email)->getIsPublished());
    }

    /**
     * Rejects, through the API, moving the end of an open segment email that lost rows to a later date, and keeps the end.
     *
     * @return void
     */
    public function testApiRejectsALaterEndForAnOpenEmailThatLostRows(): void
    {
        $this->fixtureHelper->enablePlugin();
        $end   = new \DateTime('+2 days');
        $email = $this->closedSegmentEmail('Later end', 2, 1, true, $end);

        $this->patchEmail($email, ['publishDown' => (new \DateTime('+20 days'))->format('Y-m-d H:i')]);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->assertStringContainsString($this->guardMessage(), $this->responseText());
        $this->assertSame($end->format('Y-m-d H:i'), $this->storedPublishDownOf($email));
    }

    /**
     * Publishes, through the API, a template email the cleanup recorded, because campaigns, not segments, send it.
     *
     * @return void
     */
    public function testApiPublishesARecordedTemplateEmail(): void
    {
        $this->fixtureHelper->enablePlugin();
        $email = $this->fixtureHelper->createEmail('Recorded template', false);
        $this->recordCleanedEmail($email);

        $this->patchEmail($email, ['isPublished' => '1']);

        $this->assertResponseIsSuccessful();
        $this->assertTrue($this->reloaded($email)->getIsPublished());
    }

    /**
     * Publishes, through the API, a recorded segment email while the plugin is unpublished.
     *
     * @return void
     */
    public function testApiPublishesARecordedEmailWhileThePluginIsUnpublished(): void
    {
        $email = $this->closedSegmentEmail('Plugin off', 1, 1);
        $this->recordCleanedEmail($email);

        $this->patchEmail($email, ['isPublished' => '1']);

        $this->assertResponseIsSuccessful();
        $this->assertTrue($this->reloaded($email)->getIsPublished());
    }

    /**
     * Rejects publishing an A/B variant whose parent the cleanup recorded, because Mautic skips the contacts any email of the family reached.
     *
     * @return void
     */
    public function testApiRejectsPublishingAVariantOfARecordedEmail(): void
    {
        $this->fixtureHelper->enablePlugin();
        $parent  = $this->closedSegmentEmail('Recorded parent', 1, 1);
        $variant = $this->fixtureHelper->createSegmentEmail('Variant', false, [$this->fixtureHelper->createSegment('variant-segment')], $parent);
        $variant->setVariantSettings(['weight' => 50]);
        $this->em->persist($variant);
        $this->em->flush();
        $this->recordCleanedEmail($parent);

        $this->patchEmail($variant, ['isPublished' => '1']);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->assertFalse($this->reloaded($variant)->getIsPublished());
    }

    /**
     * Rejects publishing a recorded segment email through API v2, which flushes without Mautic's email events, and leaves it unpublished.
     *
     * @return void
     */
    public function testApiV2RejectsPublishingARecordedEmail(): void
    {
        if (null === self::getContainer()->get('router')->getRouteCollection()->get('_api_/emails/{id}{._format}_patch')) {
            $this->markTestSkipped('This Mautic version has no API v2 for emails.');
        }

        $this->fixtureHelper->enablePlugin();
        $email = $this->closedSegmentEmail('Api v2', 1, 1);
        $this->recordCleanedEmail($email);
        $this->em->clear();

        $this->client->request(Request::METHOD_PATCH, '/api/v2/emails/'.$email->getId(), [], [], ['CONTENT_TYPE' => 'application/merge-patch+json', 'HTTP_ACCEPT' => 'application/ld+json'], (string) json_encode(['isPublished' => true]));

        $this->assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode());
        $this->assertFalse($this->reloaded($email)->getIsPublished());
    }

    /**
     * Rejects a flush that publishes a recorded segment email without Mautic's email model, and writes nothing.
     *
     * @return void
     */
    public function testFlushRejectsPublishingARecordedEmail(): void
    {
        $this->fixtureHelper->enablePlugin();
        $email = $this->closedSegmentEmail('Flush', 1, 1);
        $this->recordCleanedEmail($email);
        $email->setIsPublished(true);
        $this->em->persist($email);

        try {
            $this->em->flush();
            $this->fail('The flush went through.');
        } catch (\Exception $exception) {
            $this->assertSame($this->guardMessage(), $exception->getMessage());
        }

        $this->assertFalse($this->reloaded($email)->getIsPublished());
    }

    /**
     * Rejects saving a new published translation of a recorded segment email through Mautic's email model, and saves nothing.
     * A new variant needs no such check: Mautic copies its parent's publish fields to it before the save.
     *
     * @return void
     */
    public function testModelRejectsANewPublishedTranslationOfARecordedEmail(): void
    {
        $this->fixtureHelper->enablePlugin();
        $parent = $this->closedSegmentEmail('Translation parent', 1, 1);
        $this->recordCleanedEmail($parent);
        $translation = new Email();
        $translation->setName('New translation');
        $translation->setSubject('New translation');
        $translation->setEmailType('list');
        $translation->setLanguage('es');
        $translation->setIsPublished(true);
        $translation->setTranslationParent($parent);

        try {
            self::getContainer()->get('mautic.model.factory')->getModel('email')->saveEntity($translation);
            $this->fail('The save went through.');
        } catch (\Exception $exception) {
            $this->assertSame($this->guardMessage(), $exception->getMessage());
        }

        $this->assertSame(0, DatabaseValue::toInt($this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM '.MAUTIC_TABLE_PREFIX.'emails WHERE name = ?', ['New translation'])));
    }

    /**
     * Shows the message in the email form and does not save the email, when the form publishes a recorded segment email.
     *
     * @return void
     */
    public function testEditFormRejectsPublishingARecordedEmail(): void
    {
        $this->fixtureHelper->enablePlugin();
        $email = $this->closedSegmentEmail('Form', 1, 1);
        $this->recordCleanedEmail($email);
        $this->em->clear();

        $form = $this->windowOf('/s/emails/edit/'.$email->getId())->selectButton('Save')->form();
        $form->setValues(['emailform[isPublished]' => '1']);
        $this->submitAsMautic($form);

        $this->assertStringContainsString($this->guardMessage(), $this->responseText());
        $this->assertFalse($this->reloaded($email)->getIsPublished());
    }

    /**
     * Keeps a recorded segment email unpublished when the publish toggle of the list is clicked. Mautic 7 answers 422 with the message as an error notice.
     *
     * @return void
     */
    public function testPublishToggleRejectsPublishingARecordedEmail(): void
    {
        $this->fixtureHelper->enablePlugin();
        $email = $this->closedSegmentEmail('Toggle', 1, 1);
        $this->recordCleanedEmail($email);
        $this->em->clear();

        $this->client->request(Request::METHOD_POST, '/s/ajax', ['action' => 'togglePublishStatus', 'model' => 'email', 'id' => $email->getId()]);

        if (class_exists(EmailReopenSubscriber::REJECTION_CLASS)) {
            $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->assertFalse($this->reloaded($email)->getIsPublished());
    }

    /**
     * Shows the message in the Schedule send window of Mautic 7 and leaves the email unpublished, when it schedules a recorded segment email.
     *
     * @return void
     */
    public function testScheduleSendRejectsSchedulingARecordedEmail(): void
    {
        $this->skipWithoutScheduleSend();
        $this->fixtureHelper->enablePlugin();
        $email = $this->closedSegmentEmail('Schedule', 1, 1);
        $this->recordCleanedEmail($email);
        $this->em->clear();

        $form = $this->windowOf('/s/emails/scheduleSend/'.$email->getId())->selectButton('schedule_send[buttons][save]')->form();
        $form->setValues([
            'schedule_send[publishUp]'       => (new \DateTime('+1 hour'))->format('Y-m-d H:i'),
            'schedule_send[continueSending]' => '0',
        ]);
        $this->submitAsMautic($form);

        $this->assertStringContainsString($this->guardMessage(), $this->responseText());
        $this->assertFalse($this->reloaded($email)->getIsPublished());
    }

    /**
     * Shows the message in the Schedule send window of Mautic 7 when cancelling the schedule would clear the past end of a published email that lost rows, and keeps the end.
     *
     * @return void
     */
    public function testScheduleSendRejectsCancellingThePastEndOfAnEmailThatLostRows(): void
    {
        $this->skipWithoutScheduleSend();
        $this->fixtureHelper->enablePlugin();
        $end   = new \DateTime('-3 days');
        $email = $this->closedSegmentEmail('Cancel', 2, 1, true, $end);
        $email->setPublishUp(new \DateTime('-10 days'));
        $this->em->persist($email);
        $this->em->flush();
        $this->em->clear();

        $this->submitAsMautic($this->windowOf('/s/emails/scheduleSend/'.$email->getId())->selectButton('schedule_send[buttons][apply]')->form());

        $this->assertStringContainsString($this->guardMessage(), $this->responseText());
        $this->assertSame($end->format('Y-m-d H:i'), $this->storedPublishDownOf($email));
    }

    /**
     * Saves a segment email with one segment, a sent count and this many email_stats rows, unpublished unless told otherwise.
     *
     * @param string         $name        the email's name
     * @param int            $sentCount   the email's sent count
     * @param int            $statRows    how many email_stats rows it keeps, one per contact
     * @param bool           $isPublished whether the email is published
     * @param \DateTime|null $publishDown when its sending ends, or null for no end
     *
     * @return Email the saved email
     */
    private function closedSegmentEmail(string $name, int $sentCount, int $statRows, bool $isPublished = false, ?\DateTime $publishDown = null): Email
    {
        $email = $this->fixtureHelper->createSegmentEmail($name, $isPublished, [$this->fixtureHelper->createSegment(strtolower(str_replace(' ', '-', $name)))]);
        $email->setTemplate('blank');
        $email->setCustomHtml('<html><body>'.$name.'</body></html>');
        $email->setSentCount($sentCount);
        $email->setPublishDown($publishDown);
        $this->em->persist($email);
        $this->em->flush();

        for ($row = 1; $row <= $statRows; ++$row) {
            $contact = $this->fixtureHelper->createContact(strtolower(str_replace(' ', '', $name)).$row.'@example.com');
            $this->fixtureHelper->createEmailStat($contact, $email, $this->fixtureHelper->daysAgo(10));
        }

        return $email;
    }

    /**
     * Records an email as one whose email_stats rows the cleanup deleted.
     *
     * @param Email $email the email
     *
     * @return void
     */
    private function recordCleanedEmail(Email $email): void
    {
        $this->em->getConnection()->insert(MAUTIC_TABLE_PREFIX.CleanedEmail::TABLE, ['email_id' => $email->getId(), 'date_added' => '2026-12-01 02:05:00']);
    }

    /**
     * Opens a page of Mautic's interface the way its JavaScript does, which answers with the page's content and no page head,
     * so the test needs no built assets.
     *
     * @param string $uri the page's path
     *
     * @return Crawler the page's content
     */
    private function windowOf(string $uri): Crawler
    {
        $this->client->request(Request::METHOD_GET, $uri, [], [], $this->createAjaxHeaders());
        $answer = json_decode($this->responseText(), true);
        $this->assertIsArray($answer);
        $this->assertIsString($answer['newContent'] ?? null);

        return new Crawler($answer['newContent'], 'http://localhost'.$uri);
    }

    /**
     * Submits a form of Mautic's interface the way its JavaScript does.
     *
     * @param Form $form the form, with the button that sends it
     *
     * @return void
     */
    private function submitAsMautic(Form $form): void
    {
        $this->client->request($form->getMethod(), (string) parse_url($form->getUri(), PHP_URL_PATH), $form->getPhpValues(), [], $this->createAjaxHeaders());
    }

    /**
     * Sends a partial change of an email through the API.
     *
     * @param Email                 $email  the email
     * @param array<string, string> $fields the fields to change
     *
     * @return void
     */
    private function patchEmail(Email $email, array $fields): void
    {
        $this->em->clear();
        $this->client->request(Request::METHOD_PATCH, '/api/emails/'.$email->getId().'/edit', $fields);
    }

    /**
     * Reads an email again from the database.
     *
     * @param Email $email the email
     *
     * @return Email the stored email
     */
    private function reloaded(Email $email): Email
    {
        $this->em->clear();
        $stored = $this->em->find(Email::class, $email->getId());
        $this->assertInstanceOf(Email::class, $stored);

        return $stored;
    }

    /**
     * Reads an email's stored end from its column, because Mautic 7's getter hides the end of a segment email without "continue sending".
     *
     * @param Email $email the email
     *
     * @return string|null the end to the minute, or null for none
     */
    private function storedPublishDownOf(Email $email): ?string
    {
        $publishDown = $this->em->getConnection()->fetchOne('SELECT publish_down FROM '.MAUTIC_TABLE_PREFIX.'emails WHERE id = ?', [$email->getId()]);

        return is_string($publishDown) ? substr($publishDown, 0, 16) : null;
    }

    /**
     * Gets the guard's message in English.
     *
     * @return string the message
     */
    private function guardMessage(): string
    {
        return self::getContainer()->get(TranslatorInterface::class)->trans(EmailReopenGuard::MESSAGE);
    }

    /**
     * Gets the last response's body.
     *
     * @return string the body
     */
    private function responseText(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }

    /**
     * Skips a test on Mautic 5, which has no Schedule send window.
     *
     * @return void
     */
    private function skipWithoutScheduleSend(): void
    {
        if (!class_exists(ScheduleSendReopenFormExtension::SCHEDULE_SEND_TYPE)) {
            $this->markTestSkipped('This Mautic version has no Schedule send window.');
        }
    }
}
