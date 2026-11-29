Feature: Unused IP addresses
  In order to keep ip_addresses small
  As an administrator
  I want --ip-addresses to delete the addresses no table uses, and never the newest 1000000 IDs

  Background:
    Given Housekeeping is enabled

  Scenario: An unused address goes and an address a contact uses stays
    Given a contact "ip@example.com"
    And unused IP addresses with the IDs "5, 1000010"
    And "ip@example.com" used the IP address with the ID 6
    When I run "mautic:housekeeping --ip-addresses --batch-size=10"
    Then the IP address with the ID 5 is deleted
    And the IP address with the ID 6 is kept
    And the output says "1 ip_addresses rows have been deleted."

  Scenario: The newest 1000000 IDs stay even when no table uses them
    Given unused IP addresses with the IDs "5, 1000004"
    When I run "mautic:housekeeping --ip-addresses --batch-size=10"
    Then the IP address with the ID 5 is kept
    And the output says "checked every ID up to 4 and left out the newest 1000000 IDs."

  Scenario: Each slice checks only its own blocks of 100000 IDs
    Given unused IP addresses with the IDs "5, 100005, 2000000"
    When I run "mautic:housekeeping --ip-addresses --ip-slice=1/2 --batch-size=10"
    Then the IP address with the ID 5 is deleted
    And the IP address with the ID 100005 is kept
    And the output says "checked slice 1 of 2 of the IDs"

  Scenario: A dry run counts the unused addresses and deletes none
    Given unused IP addresses with the IDs "5, 1000010"
    When I run "mautic:housekeeping --ip-addresses --batch-size=10 --dry-run"
    Then the IP address with the ID 5 is kept
    And the output says "1 ip_addresses rows would have been deleted. This is a dry run."

  Scenario: The archive keeps a copy of every deleted address
    Given unused IP addresses with the IDs "5, 1000010"
    When I run "mautic:housekeeping --ip-addresses --batch-size=10 --archive"
    Then the IP address with the ID 5 is deleted
    And the archive of "ip_addresses" holds 1 row

  Scenario: A dry run creates no archive of the addresses
    Given unused IP addresses with the IDs "5, 1000010"
    When I run "mautic:housekeeping --ip-addresses --batch-size=10 --archive --dry-run"
    Then the IP address with the ID 5 is kept
    And "ip_addresses" has no archive

  Scenario: A slice needs the IP address cleanup
    When I run "mautic:housekeeping --lead --ip-slice=1/2"
    Then the output says "--ip-slice needs --ip-addresses."
    And the command ends with exit code 1
