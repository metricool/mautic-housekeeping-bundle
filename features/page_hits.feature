Feature: Page hits
  In order to keep page_hits small
  As an administrator
  I want --page-hits to delete old page hits only

  Scenario: Old page hits go and recent ones stay
    Given Housekeeping is enabled
    And a contact "hits@example.com"
    And "hits@example.com" visited a page 400 days ago
    And "hits@example.com" visited a page 10 days ago
    And "hits@example.com" has a contact event log 400 days old
    When I run "mautic:housekeeping --page-hits"
    Then "hits@example.com" has 1 page hit
    And "hits@example.com" has 0 page hits older than 365 days
    And "hits@example.com" has 1 contact event log
    And the output says "1 page_hits rows have been deleted."
