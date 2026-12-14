Feature: Sending an email again after the cleanup
  In order not to send a segment email twice to the same contacts
  As a marketer
  I want Mautic to reject publishing again a segment email whose send history Housekeeping deleted

  Background:
    Given Housekeeping is enabled
    And a contact "reopen@example.com"

  Scenario: An email whose old stats the cleanup deleted cannot be published again
    Given an unpublished segment email "Old newsletter" sent to "Newsletter"
    And "reopen@example.com" was sent "Old newsletter" 400 days ago
    When I run "mautic:housekeeping --email-stats"
    And someone publishes "Old newsletter" again
    Then the save is rejected with "Clone the email and choose its segments instead."
    And "Old newsletter" is unpublished

  Scenario: An email that kept its stats can be published again
    Given an unpublished segment email "Recent newsletter" sent to "Recent"
    And "reopen@example.com" was sent "Recent newsletter" 10 days ago
    When I run "mautic:housekeeping --email-stats"
    And someone publishes "Recent newsletter" again
    Then the save goes through
    And "Recent newsletter" is published
