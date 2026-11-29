Feature: Email stats
  In order to keep email_stats small
  As an administrator
  I want --email-stats to delete the old stats of closed emails and of no email, and every old device row

  Background:
    Given Housekeeping is enabled
    And a contact "stats@example.com"

  Scenario: The old stats of an unpublished email go with their device rows
    Given an unpublished email "Old offer"
    And "stats@example.com" was sent "Old offer" 400 days ago
    And "stats@example.com" opened "Old offer" 400 days ago
    And "stats@example.com" has a contact event log 400 days old
    When I run "mautic:housekeeping --email-stats"
    Then "Old offer" has 0 email stats
    And "Old offer" has 0 device rows
    And "stats@example.com" has 1 contact event log
    And the output says "1 email_stats_devices and 1 email_stats rows have been deleted."

  Scenario: The old stats of an email that ended more than --days-old days ago go too
    Given an email "Summer sale" that ended 400 days ago
    And "stats@example.com" was sent "Summer sale" 400 days ago
    When I run "mautic:housekeeping --email-stats"
    Then "Summer sale" has 0 email stats

  Scenario: An email that ended less than --days-old days ago keeps its old stats
    Given an email "Winter sale" that ended 30 days ago
    And "stats@example.com" was sent "Winter sale" 400 days ago
    When I run "mautic:housekeeping --email-stats"
    Then "Winter sale" has 1 email stat

  Scenario: The old stats of a published email stay
    Given a published email "Newsletter"
    And "stats@example.com" was sent "Newsletter" 400 days ago
    When I run "mautic:housekeeping --email-stats"
    Then "Newsletter" has 1 email stat

  Scenario: The old device rows of a published email go while its stats stay
    Given a published email "Newsletter"
    And "stats@example.com" was sent "Newsletter" 400 days ago
    And "stats@example.com" opened "Newsletter" 400 days ago
    When I run "mautic:housekeeping --email-stats"
    Then "Newsletter" has 1 email stat
    And "Newsletter" has 0 device rows

  Scenario: Old stats that belong to no email go
    Given "stats@example.com" has an email stat of no email 400 days old
    When I run "mautic:housekeeping --email-stats"
    Then "stats@example.com" has 0 email stats of no email

  Scenario: Recent stats of an unpublished email stay
    Given an unpublished email "Old offer"
    And "stats@example.com" was sent "Old offer" 10 days ago
    When I run "mautic:housekeeping --email-stats"
    Then "Old offer" has 1 email stat
