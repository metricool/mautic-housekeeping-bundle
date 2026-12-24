Feature: Housekeeping deletes nothing while the plugin is disabled
  In order to turn the cleanup off without touching cron
  As an administrator
  I want the command to delete nothing while the plugin is disabled

  Scenario: The command does nothing while the plugin is disabled
    Given a contact "off@example.com"
    And "off@example.com" has a contact event log 400 days old
    When I run "mautic:housekeeping --lead"
    Then the output says "Mautic Housekeeping is currently not enabled"
    And "off@example.com" has 1 contact event log

  Scenario: The command cleans once the plugin is enabled
    Given Housekeeping is enabled
    And a contact "on@example.com"
    And "on@example.com" has a contact event log 400 days old
    When I run "mautic:housekeeping --lead"
    Then the command ends with exit code 0
    And "on@example.com" has 0 contact event logs

  Scenario: The table optimization does not run while the plugin is disabled
    Given a contact "off@example.com"
    And "off@example.com" has a contact event log 400 days old
    When I run "mautic:housekeeping --lead --optimize-tables"
    Then the command ends with exit code 0
    And the output says "Mautic Housekeeping is currently not enabled"
    And the output does not say "optimized"
    And the output does not say "optimization"
    And "off@example.com" has 1 contact event log

  Scenario: The segment filters are not read while the plugin is disabled
    When I run "mautic:housekeeping --email-stats --exclude-segment-emails"
    Then the command ends with exit code 0
    And the output says "Mautic Housekeeping is currently not enabled"
    And the output does not say "Segment filters"

  Scenario: A wrong option is still reported while the plugin is disabled
    When I run "mautic:housekeeping --optimize-tables"
    Then the command ends with exit code 1
    And the output says "--optimize-tables needs a cleanup option"
    And the output does not say "not enabled"
