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

  Scenario: The table optimization changes nothing while the plugin is disabled
    When I run "mautic:housekeeping --lead --optimize-tables"
    Then the command ends with exit code 0
    And the output says "Mautic Housekeeping is currently not enabled"
    And the output says "The run changed no table, so none was optimized."
