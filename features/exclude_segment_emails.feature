Feature: Emails that segment filters name
  In order to keep segments right after a cleanup
  As an administrator
  I want --exclude-segment-emails to keep the rows of every email a segment filter names

  Background:
    Given Housekeeping is enabled
    And a contact "segments@example.com"
    And an unpublished email "Named"
    And an unpublished email "Not named"
    And "segments@example.com" was sent "Named" 400 days ago
    And "segments@example.com" was sent "Not named" 400 days ago

  Scenario Outline: The stats of an email that a core segment filter names stay
    Given a segment "Named filter" whose "<field>" filter names "Named"
    When I run "mautic:housekeeping --email-stats --exclude-segment-emails"
    Then "Named" has 1 email stat
    And "Not named" has 0 email stats
    And the output says "Segment filters name 1 emails"

    Examples:
      | field               |
      | lead_email_received |
      | lead_email_sent     |

  Scenario: A filter field the option lists also counts
    Given a segment "Plugin filter" whose "plugin_email_field" filter names "Named"
    When I run "mautic:housekeeping --email-stats --exclude-segment-emails=plugin_email_field"
    Then "Named" has 1 email stat
    And "Not named" has 0 email stats

  Scenario: The run stops before it deletes anything when a filter cannot be read
    Given a segment "Broken" with a filter that has no field
    When I run "mautic:housekeeping --email-stats --exclude-segment-emails"
    Then the output says "Nothing was deleted, because the segment filters could not be read"
    And "Named" has 1 email stat
    And "Not named" has 1 email stat

  Scenario: The option needs a cleanup it can protect
    When I run "mautic:housekeeping --lead --exclude-segment-emails"
    Then the output says "--exclude-segment-emails needs --email-stats, --email-stats-tokens or --page-hits."
    And the command ends with exit code 1

  Scenario: Field names hold only letters, digits and underscores
    When I run "mautic:housekeeping --email-stats --exclude-segment-emails=bad-field"
    Then the output says "--exclude-segment-emails takes filter field names made of letters, digits and underscores, separated by commas."
    And the command ends with exit code 1
    And "Not named" has 1 email stat
