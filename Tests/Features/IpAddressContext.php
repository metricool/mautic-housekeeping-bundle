<?php

declare(strict_types=1);

namespace MauticPlugin\HousekeepingBundle\Tests\Features;

use Codeception\Attribute\Given;
use Codeception\Attribute\Then;
use Mautic\CoreBundle\Entity\IpAddress;
use PHPUnit\Framework\Assert;

final class IpAddressContext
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
     * Saves IP addresses with these IDs that no table uses.
     *
     * @param string $ids the IDs, separated by commas
     *
     * @return void
     */
    #[Given('unused IP addresses with the IDs :ids')]
    public function createUnusedAddresses(string $ids): void
    {
        foreach (array_map('intval', explode(',', $ids)) as $id) {
            $this->records->fixtures()->createIpAddressWithId($id, '192.0.2.'.($id % 250 + 1));
        }
    }

    /**
     * Saves an IP address with this ID and links it to the contact.
     *
     * @param string $contact the contact's name in the scenario
     * @param string $id      the address's ID
     *
     * @return void
     */
    #[Given(':contact used the IP address with the ID :id')]
    public function linkAddressToContact(string $contact, string $id): void
    {
        $this->records->fixtures()->createIpAddressWithId((int) $id);
        $address = $this->records->entityManager()->find(IpAddress::class, (int) $id);
        Assert::assertInstanceOf(IpAddress::class, $address);
        $this->records->fixtures()->addIpAddressToContact($this->records->contact($contact), $address);
    }

    /**
     * Checks that the IP address with this ID is still saved.
     *
     * @param string $id the address's ID
     *
     * @return void
     */
    #[Then('the IP address with the ID :id is kept')]
    public function checkAddressKept(string $id): void
    {
        Assert::assertSame(1, $this->addressRowCount($id), 'The IP address '.$id.' was deleted.');
    }

    /**
     * Checks that the IP address with this ID is no longer saved.
     *
     * @param string $id the address's ID
     *
     * @return void
     */
    #[Then('the IP address with the ID :id is deleted')]
    public function checkAddressDeleted(string $id): void
    {
        Assert::assertSame(0, $this->addressRowCount($id), 'The IP address '.$id.' was kept.');
    }

    /**
     * Counts the ip_addresses rows with this ID.
     *
     * @param string $id the address's ID
     *
     * @return int 1 when the address is saved, otherwise 0
     */
    private function addressRowCount(string $id): int
    {
        return $this->records->countOf(
            'SELECT COUNT(*) FROM '.$this->records->table('ip_addresses').' WHERE id = ?',
            [(int) $id],
        );
    }
}
