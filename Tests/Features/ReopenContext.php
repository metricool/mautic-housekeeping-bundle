<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Features;

use Codeception\Attribute\Then;
use Codeception\Attribute\When;
use Mautic\EmailBundle\Entity\Email;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\Request;

final class ReopenContext
{
    private ?string $rejection = null;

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
     * Publishes the email again through Mautic's email model, as the publish toggle does, and keeps the message of a rejected save.
     * The save runs inside a request, as in the interface, because Mautic 5's GrapesJs builder reads the current request after every email save.
     *
     * @param string $email the email's name
     *
     * @return void
     */
    #[When('someone publishes :email again')]
    public function publishAgain(string $email): void
    {
        $entityManager = $this->records->entityManager();
        $entityManager->clear();
        $stored = $entityManager->find(Email::class, $this->records->emailId($email));
        Assert::assertInstanceOf(Email::class, $stored);

        $container    = $this->records->kernel()->getContainer();
        $model        = $container->get('mautic.model.factory')->getModel('email');
        $requestStack = $container->get('request_stack');

        $stored->setIsPublished(true);
        $this->rejection = null;
        $requestStack->push(new Request());

        try {
            $model->saveEntity($stored);
        } catch (\Exception $exception) {
            $this->rejection = $exception->getMessage();
        } finally {
            $requestStack->pop();
        }
    }

    /**
     * Checks that the save was rejected with a message that holds this text.
     *
     * @param string $text the expected text
     *
     * @return void
     */
    #[Then('the save is rejected with :text')]
    public function checkRejected(string $text): void
    {
        Assert::assertNotNull($this->rejection, 'The save went through.');
        Assert::assertStringContainsString($text, $this->rejection);
    }

    /**
     * Checks that the save went through.
     *
     * @return void
     */
    #[Then('the save goes through')]
    public function checkSaved(): void
    {
        Assert::assertNull($this->rejection);
    }

    /**
     * Checks that the stored email is published.
     *
     * @param string $email the email's name
     *
     * @return void
     */
    #[Then(':email is published')]
    public function checkPublished(string $email): void
    {
        Assert::assertSame(1, $this->storedPublishedValueOf($email));
    }

    /**
     * Checks that the stored email is unpublished.
     *
     * @param string $email the email's name
     *
     * @return void
     */
    #[Then(':email is unpublished')]
    public function checkUnpublished(string $email): void
    {
        Assert::assertSame(0, $this->storedPublishedValueOf($email));
    }

    /**
     * Reads the stored published flag of an email.
     *
     * @param string $email the email's name
     *
     * @return int 1 when it is published, 0 when not
     */
    private function storedPublishedValueOf(string $email): int
    {
        return $this->records->countOf(
            'SELECT is_published FROM '.$this->records->table('emails').' WHERE id = ?',
            [$this->records->emailId($email)],
        );
    }
}
