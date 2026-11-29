Feature: The age of the rows the cleanup deletes
  In order to keep recent history
  As an administrator
  I want the cleanup to delete only rows older than --days-old

  Scenario: Rows older than 365 days go by default
    Given Housekeeping is enabled
    And a contact "default@example.com"
    And "default@example.com" has a contact event log 364 days old
    And "default@example.com" has a contact event log 366 days old
    When I run "mautic:housekeeping --lead"
    Then "default@example.com" has 1 contact event log
    And "default@example.com" has 0 contact event logs older than 365 days

  Scenario: --days-old sets the age
    Given Housekeeping is enabled
    And a contact "age@example.com"
    And "age@example.com" has a contact event log 25 days old
    And "age@example.com" has a contact event log 35 days old
    When I run "mautic:housekeeping --lead --days-old=30"
    Then "age@example.com" has 1 contact event log
    And "age@example.com" has 0 contact event logs older than 30 days
    And the output says "1 lead_event_log"

  Scenario: An age of 0 days deletes every row older than now
    Given Housekeeping is enabled
    And a contact "zero@example.com"
    And "zero@example.com" has a contact event log 10 days old
    When I run "mautic:housekeeping --lead --days-old=0"
    Then the command ends with exit code 0
    And "zero@example.com" has 0 contact event logs

  Scenario: Nothing is deleted when no row is old enough
    Given Housekeeping is enabled
    And a contact "recent@example.com"
    And "recent@example.com" has a contact event log 10 days old
    When I run "mautic:housekeeping --lead"
    Then "recent@example.com" has 1 contact event log
    And the output says "0 lead_event_log"

  Scenario Outline: --days-old takes a whole number of days
    Given Housekeeping is enabled
    And a contact "wrong-age@example.com"
    And "wrong-age@example.com" has a contact event log 10 days old
    When I run "mautic:housekeeping --lead <option>"
    Then the command ends with exit code 1
    And the output says "--days-old must be a whole number of days."
    And "wrong-age@example.com" has 1 contact event log

    Examples:
      | option         |
      | --days-old     |
      | --days-old=    |
      | --days-old=abc |
      | --days-old=-5  |
