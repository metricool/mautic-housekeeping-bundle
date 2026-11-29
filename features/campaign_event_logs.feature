Feature: Campaign event logs
  In order to keep campaign_lead_event_log small without breaking running campaigns
  As an administrator
  I want --campaign-lead to delete old campaign event logs but the last one of each contact in each campaign

  Background:
    Given Housekeeping is enabled
    And a contact "camp@example.com"
    And a campaign "Welcome" with the events "Valid address" and "Send welcome"

  Scenario: The last campaign event log of a contact in a campaign stays
    Given "camp@example.com" passed "Valid address" 400 days ago
    And "camp@example.com" passed "Send welcome" 400 days ago
    And "camp@example.com" has a contact event log 400 days old
    When I run "mautic:housekeeping --campaign-lead"
    Then "camp@example.com" has 1 campaign event log of "Send welcome"
    And "camp@example.com" has 0 campaign event logs of "Valid address"
    And "camp@example.com" has 1 contact event log

  Scenario: Each contact keeps its own last campaign event log in each campaign
    Given a contact "other@example.com"
    And "camp@example.com" passed "Valid address" 400 days ago
    And "camp@example.com" passed "Send welcome" 400 days ago
    And "other@example.com" passed "Valid address" 400 days ago
    And "other@example.com" passed "Send welcome" 400 days ago
    When I run "mautic:housekeeping --campaign-lead"
    Then "camp@example.com" has 1 campaign event log of "Send welcome"
    And "camp@example.com" has 0 campaign event logs of "Valid address"
    And "other@example.com" has 1 campaign event log of "Send welcome"
    And "other@example.com" has 0 campaign event logs of "Valid address"

  Scenario: --cmp-id cleans one campaign only and implies --campaign-lead
    Given a campaign "Renewal" with the events "Still a customer" and "Send renewal"
    And "camp@example.com" passed "Valid address" 400 days ago
    And "camp@example.com" passed "Send welcome" 400 days ago
    And "camp@example.com" passed "Still a customer" 400 days ago
    And "camp@example.com" passed "Send renewal" 400 days ago
    And "camp@example.com" has a contact event log 400 days old
    When I run "mautic:housekeeping --cmp-id={campaign:Welcome}"
    Then "camp@example.com" has 0 campaign event logs of "Valid address"
    And "camp@example.com" has 1 campaign event log of "Send welcome"
    And "camp@example.com" has 1 campaign event log of "Still a customer"
    And "camp@example.com" has 1 campaign event log of "Send renewal"
    And "camp@example.com" has 1 contact event log
