Feature: Anonymous contacts
  In order to keep leads small
  As an administrator
  I want --anonymous-contacts to delete the old contacts that were never identified and never active

  Background:
    Given Housekeeping is enabled

  Scenario: An old anonymous contact goes with its segment and event log rows
    Given an anonymous contact "old visitor" added 400 days ago
    And "old visitor" is in the segment "Visitors"
    And "old visitor" has a contact event log 400 days old
    When I run "mautic:housekeeping --anonymous-contacts --batch-size=10"
    Then the contact "old visitor" is deleted
    And "old visitor" is in 0 segments
    And "old visitor" has 0 contact event logs
    And the output says "1 leads rows have been deleted."

  Scenario: Recent, identified, active and visiting contacts and contacts with an email address stay while an old anonymous contact goes
    Given an anonymous contact "old visitor" added 400 days ago
    And an anonymous contact "new visitor" added 10 days ago
    And an anonymous contact "identified" added 400 days ago
    And "identified" was identified
    And an anonymous contact "active" added 400 days ago
    And "active" was active 30 days ago
    And an anonymous contact "visiting" added 400 days ago
    And "visiting" visited a page 400 days ago
    And a never identified contact "known@example.com" added 400 days ago
    When I run "mautic:housekeeping --anonymous-contacts --batch-size=10"
    Then the command ends with exit code 0
    And the contact "old visitor" is deleted
    And the contact "new visitor" is kept
    And the contact "identified" is kept
    And the contact "active" is kept
    And the contact "visiting" is kept
    And the contact "known@example.com" is kept
    And the output says "1 leads rows have been deleted."

  Scenario: The archive keeps the contact and what its cascade removes
    Given an anonymous contact "old visitor" added 400 days ago
    And "old visitor" has a contact event log 400 days old
    When I run "mautic:housekeeping --anonymous-contacts --batch-size=10 --archive"
    Then the contact "old visitor" is deleted
    And the archive of "leads" holds 1 row
    And the archive of "lead_event_log" holds 1 row

  Scenario: A dry run counts the contacts and keeps them
    Given an anonymous contact "old visitor" added 400 days ago
    And "old visitor" is in the segment "Visitors"
    When I run "mautic:housekeeping --anonymous-contacts --batch-size=10 --archive --dry-run"
    Then the contact "old visitor" is kept
    And "old visitor" is in 1 segment
    And "leads" has no archive
    And the output does not say "copied to a housekeeping_archive_"
    And the output says "1 leads rows would have been deleted."
