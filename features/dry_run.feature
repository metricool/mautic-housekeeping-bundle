Feature: The dry run
  In order to see what a run would delete before it deletes anything
  As an administrator
  I want --dry-run to count the rows and leave them in place

  Scenario: A dry run counts the old rows and keeps them
    Given Housekeeping is enabled
    And a contact "dry@example.com"
    And "dry@example.com" has a contact event log 400 days old
    And "dry@example.com" has a contact event log 400 days old
    When I run "mautic:housekeeping --lead --dry-run"
    Then "dry@example.com" has 2 contact event logs
    And the output says "2 lead_event_log"
    And the output says "would have been deleted"
    And the output says "This is a dry run"

  Scenario: --batch-size has no effect on a dry run
    Given Housekeeping is enabled
    And a contact "dry-batch@example.com"
    And "dry-batch@example.com" has a contact event log 400 days old
    And "dry-batch@example.com" has a contact event log 400 days old
    And "dry-batch@example.com" has a contact event log 400 days old
    When I run "mautic:housekeeping --lead --dry-run --batch-size=1"
    Then "dry-batch@example.com" has 3 contact event logs
    And the output says "3 lead_event_log"
