Feature: The run with no table option
  In order to clean the database with one cron line
  As an administrator
  I want the command with no table option to clean the event logs, email stats and page hits, and leave the tokens, IP addresses and contacts alone

  Scenario: Every event table is cleaned, and the last campaign event log of a contact in each campaign stays
    Given Housekeeping is enabled
    And a contact "all@example.com"
    And a campaign "Welcome" with the events "Valid address" and "Send welcome"
    And "all@example.com" passed "Valid address" 400 days ago
    And "all@example.com" passed "Send welcome" 400 days ago
    And "all@example.com" has a contact event log 400 days old
    And "all@example.com" visited a page 400 days ago
    And an unpublished email "Old offer"
    And "all@example.com" was sent "Old offer" 400 days ago with tokens
    And "all@example.com" opened "Old offer" 400 days ago
    When I run "mautic:housekeeping"
    Then the command ends with exit code 0
    And "all@example.com" has 1 campaign event log of "Send welcome"
    And "all@example.com" has 0 campaign event logs of "Valid address"
    And "all@example.com" has 0 contact event logs
    And "all@example.com" has 0 page hits
    And "Old offer" has 0 email stats
    And "Old offer" has 0 device rows
    And the output does not say "email_stats_tokens"

  Scenario: IP addresses and anonymous contacts are not part of the run with no table option
    Given Housekeeping is enabled
    And an anonymous contact "visitor" added 400 days ago
    And unused IP addresses with the IDs "5, 1000010"
    When I run "mautic:housekeeping --batch-size=10"
    Then the command ends with exit code 0
    And the contact "visitor" is kept
    And the IP address with the ID 5 is kept
