Feature: Emails kept out of the cleanup
  In order to keep the history of the emails I still report on
  As an administrator
  I want --exclude-emails to keep the stats, tokens and page hits of the emails I list

  Background:
    Given Housekeeping is enabled
    And a contact "exclude@example.com"
    And an unpublished email "Kept"
    And an unpublished email "Also kept"
    And an unpublished email "Cleaned"

  Scenario: The stats of a listed email stay
    Given "exclude@example.com" was sent "Kept" 400 days ago
    And "exclude@example.com" was sent "Cleaned" 400 days ago
    When I run "mautic:housekeeping --email-stats --exclude-emails={email:Kept}"
    Then "Kept" has 1 email stat
    And "Cleaned" has 0 email stats

  Scenario: Old stats of no email still go when an email is listed
    Given "exclude@example.com" was sent "Kept" 400 days ago
    And "exclude@example.com" has an email stat of no email 400 days old
    When I run "mautic:housekeeping --email-stats --exclude-emails={email:Kept}"
    Then "Kept" has 1 email stat
    And "exclude@example.com" has 0 email stats of no email

  Scenario: Every email of a comma separated list is kept
    Given "exclude@example.com" was sent "Kept" 400 days ago
    And "exclude@example.com" was sent "Also kept" 400 days ago
    And "exclude@example.com" was sent "Cleaned" 400 days ago
    When I run "mautic:housekeeping --email-stats --exclude-emails={email:Kept},{email:Also kept}"
    Then "Kept" has 1 email stat
    And "Also kept" has 1 email stat
    And "Cleaned" has 0 email stats

  Scenario: The tokens of a listed email stay
    Given "exclude@example.com" was sent "Kept" 400 days ago with tokens
    And "exclude@example.com" was sent "Cleaned" 400 days ago with tokens
    When I run "mautic:housekeeping --email-stats-tokens --exclude-emails={email:Kept}"
    Then "Kept" has 1 email stat with tokens
    And "Cleaned" has 0 email stats with tokens

  Scenario: Old tokens of a stat of no email are still set to NULL when an email is listed
    Given "exclude@example.com" was sent "Kept" 400 days ago with tokens
    And "exclude@example.com" has an email stat of no email 400 days old with tokens
    When I run "mautic:housekeeping --email-stats-tokens --exclude-emails={email:Kept}"
    Then "Kept" has 1 email stat with tokens
    And "exclude@example.com" has 0 email stats of no email with tokens

  Scenario: The page hits from a listed email stay
    Given "exclude@example.com" visited a page from "Kept" 400 days ago
    And "exclude@example.com" visited a page from "Cleaned" 400 days ago
    And "exclude@example.com" visited a page 400 days ago
    When I run "mautic:housekeeping --page-hits --exclude-emails={email:Kept}"
    Then "exclude@example.com" has 1 page hit from "Kept"
    And "exclude@example.com" has 0 page hits from "Cleaned"
    And "exclude@example.com" has 1 page hit

  Scenario: A list with no valid ID gives a warning and the run goes on
    Given "exclude@example.com" was sent "Cleaned" 400 days ago
    When I run "mautic:housekeeping --email-stats --exclude-emails=none"
    Then the output says "Warning: --exclude-emails contained no valid IDs"
    And the command ends with exit code 0
    And "Cleaned" has 0 email stats
