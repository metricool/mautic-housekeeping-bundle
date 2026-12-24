Feature: Table optimization
  In order to give the space of deleted rows back to the disk
  As an administrator
  I want --optimize-tables to optimize the tables the cleanup changed, and no other table

  Scenario: The optimization alone stops and changes nothing
    Given Housekeeping is enabled
    And a contact "optimize@example.com"
    And "optimize@example.com" has a contact event log 400 days old
    When I run "mautic:housekeeping --optimize-tables"
    Then the command ends with exit code 1
    And the output says "--optimize-tables needs a cleanup option, because it optimizes only the tables that the cleanup changes."
    And "optimize@example.com" has 1 contact event log

  Scenario: The optimization runs after the cleanup, on the table it changed
    Given Housekeeping is enabled
    And a contact "optimize@example.com"
    And "optimize@example.com" has a contact event log 400 days old
    When I run "mautic:housekeeping --lead --optimize-tables"
    Then the command ends with exit code 0
    And the output says "Optimized the table the run changed: "
    And the output says "lead_event_log."
    And "optimize@example.com" has 0 contact event logs

  Scenario Outline: A table of another application in the same database is not optimized
    Given Housekeeping is enabled
    And another application has the table "<table>" in the same database
    And a contact "optimize@example.com"
    And "optimize@example.com" has a contact event log 400 days old
    When I run "mautic:housekeeping --lead --optimize-tables"
    Then the command ends with exit code 0
    And the run optimized only the table "lead_event_log"
    And the table "<table>" of the other application was not optimized
    And the table "<table>" of the other application has 2 rows

    Examples:
      | table                |
      | lead_event_log       |
      | shop_lead_event_log  |

  Scenario: A cleanup that changes nothing optimizes nothing
    Given Housekeeping is enabled
    When I run "mautic:housekeeping --lead --optimize-tables"
    Then the command ends with exit code 0
    And the output says "The run changed no table, so none was optimized."

  Scenario: A dry run does not optimize
    Given Housekeeping is enabled
    When I run "mautic:housekeeping --lead --dry-run --optimize-tables"
    Then the command ends with exit code 0
    And the output does not say "optimized"
