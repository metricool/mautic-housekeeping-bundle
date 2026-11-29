Feature: Table optimization
  In order to give the space of deleted rows back to the disk
  As an administrator
  I want --optimize-tables to optimize the tables, alone or after a cleanup

  Scenario: The optimization alone deletes nothing
    Given Housekeeping is enabled
    And a contact "optimize@example.com"
    And "optimize@example.com" has a contact event log 400 days old
    When I run "mautic:housekeeping --optimize-tables"
    Then the command ends with exit code 0
    And the output says "All tables have been optimized."
    And "optimize@example.com" has 1 contact event log

  Scenario: The optimization runs after the cleanup
    Given Housekeeping is enabled
    And a contact "optimize@example.com"
    And "optimize@example.com" has a contact event log 400 days old
    When I run "mautic:housekeeping --lead --optimize-tables"
    Then the command ends with exit code 0
    And the output says "All tables have been optimized."
    And "optimize@example.com" has 0 contact event logs

  Scenario: A dry run does not optimize
    Given Housekeeping is enabled
    When I run "mautic:housekeeping --lead --dry-run --optimize-tables"
    Then the command ends with exit code 0
    And the output does not say "optimized"
