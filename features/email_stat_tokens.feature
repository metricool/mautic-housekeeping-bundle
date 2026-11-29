Feature: Email stat tokens
  In order to free the space the tokens of old emails take
  As an administrator
  I want --email-stats-tokens to set the tokens of old stats to NULL and keep the stats

  Background:
    Given Housekeeping is enabled
    And a contact "tokens@example.com"
    And a published email "Newsletter"

  Scenario: The tokens of old stats are set to NULL and the stats stay
    Given "tokens@example.com" was sent "Newsletter" 400 days ago with tokens
    When I run "mautic:housekeeping --email-stats-tokens"
    Then "Newsletter" has 1 email stat
    And "Newsletter" has 0 email stats with tokens
    And the output says "set to NULL"

  Scenario: A dry run leaves the tokens in place
    Given "tokens@example.com" was sent "Newsletter" 400 days ago with tokens
    When I run "mautic:housekeeping --email-stats-tokens --dry-run"
    Then "Newsletter" has 1 email stat with tokens
    And the output says "will be set to NULL"

  Scenario Outline: The tokens cleanup is rejected with --campaign-lead, --lead or --email-stats
    Given "tokens@example.com" was sent "Newsletter" 400 days ago with tokens
    When I run "mautic:housekeeping --email-stats-tokens <option>"
    Then the command ends with exit code 1
    And the output says "combination of"
    And "Newsletter" has 1 email stat with tokens

    Examples:
      | option           |
      | --campaign-lead  |
      | --lead           |
      | --email-stats    |
