Feature: Contact event logs
  In order to keep lead_event_log small
  As an administrator
  I want --lead to delete old contact event logs, all of them or only those of the objects I list

  Background:
    Given Housekeeping is enabled
    And a contact "logs@example.com"

  Scenario: --lead deletes old contact event logs and leaves campaign event logs alone
    Given a campaign "Welcome" with the events "Valid address" and "Send welcome"
    And "logs@example.com" passed "Valid address" 400 days ago
    And "logs@example.com" passed "Send welcome" 400 days ago
    And "logs@example.com" has a contact event log 400 days old
    When I run "mautic:housekeeping --lead"
    Then "logs@example.com" has 0 contact event logs
    And "logs@example.com" has 2 campaign event logs

  Scenario: --lead-object deletes only the logs of the listed objects
    Given "logs@example.com" has a contact event log of the object "segment" 400 days old
    And "logs@example.com" has a contact event log of the object "import" 400 days old
    And "logs@example.com" has a contact event log of the object "company" 400 days old
    And "logs@example.com" has a contact event log of the object "segment" 10 days old
    When I run "mautic:housekeeping --lead-object=segment,import"
    Then "logs@example.com" has 2 contact event logs
    And "logs@example.com" has 0 contact event logs of the object "segment" older than 365 days
    And "logs@example.com" has 1 contact event log of the object "segment"
    And "logs@example.com" has 0 contact event logs of the object "import"
    And "logs@example.com" has 1 contact event log of the object "company"
    And the output says "2 lead_event_log"

  Scenario: --lead-object implies --lead and leaves the other tables alone
    Given "logs@example.com" has a contact event log of the object "segment" 400 days old
    And "logs@example.com" visited a page 400 days ago
    When I run "mautic:housekeeping --lead-object=segment"
    Then "logs@example.com" has 0 contact event logs
    And "logs@example.com" has 1 page hit

  Scenario: --lead-object with no object name is rejected
    Given "logs@example.com" has a contact event log of the object "segment" 400 days old
    When I run "mautic:housekeeping --lead-object=,"
    Then the output says "--lead-object needs at least one object name"
    And the command ends with exit code 1
    And "logs@example.com" has 1 contact event log
