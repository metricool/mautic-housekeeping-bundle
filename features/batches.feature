Feature: Batches, row limits and the archive
  In order to clean a large database without long locks, and to be able to put rows back
  As an administrator
  I want --batch-size to commit each batch on its own, --max-rows to stop the run, and --archive to keep a copy of every deleted row

  Background:
    Given Housekeeping is enabled
    And a contact "batches@example.com"

  Scenario: With --batch-size the cleanup deletes every old row
    Given "batches@example.com" has a contact event log 400 days old
    And "batches@example.com" has a contact event log 400 days old
    And "batches@example.com" has a contact event log 400 days old
    And "batches@example.com" has a contact event log 10 days old
    When I run "mautic:housekeeping --lead --batch-size=1"
    Then "batches@example.com" has 1 contact event log
    And "batches@example.com" has 0 contact event logs older than 365 days
    And the output says "3 lead_event_log"

  Scenario: The batch size is a positive whole number
    Given "batches@example.com" has a contact event log 400 days old
    When I run "mautic:housekeeping --lead --batch-size=0"
    Then the output says "--batch-size must be a whole number"
    And "batches@example.com" has 1 contact event log

  Scenario: The run stops at the row limit
    Given "batches@example.com" visited a page 400 days ago
    And "batches@example.com" visited a page 400 days ago
    And "batches@example.com" visited a page 400 days ago
    When I run "mautic:housekeeping --page-hits --batch-size=1 --max-rows=2"
    Then "batches@example.com" has 1 page hit
    And the output says "Stopped at the limit of 2 rows for this run."

  Scenario: The archive keeps a copy of the old stats and of their old device rows
    Given an unpublished email "Old offer"
    And "batches@example.com" was sent "Old offer" 400 days ago
    And "batches@example.com" opened "Old offer" 400 days ago
    When I run "mautic:housekeeping --email-stats --batch-size=10 --archive"
    Then "Old offer" has 0 email stats
    And the archive of "email_stats" holds 1 row
    And the archive of "email_stats_devices" holds 1 row
    And the output says "Every deleted or changed row was copied to a housekeeping_archive_ table first."

  Scenario: The archive keeps a copy of what the email_stats cascade removes
    Given an unpublished email "Old offer"
    And "batches@example.com" was sent "Old offer" 400 days ago
    And "batches@example.com" opened "Old offer" 10 days ago
    When I run "mautic:housekeeping --email-stats --batch-size=10 --archive"
    Then "Old offer" has 0 email stats
    And "Old offer" has 0 device rows
    And the archive of "email_stats" holds 1 row
    And the archive of "email_stats_devices" holds 1 row

  Scenario: A dry run creates no archive
    Given "batches@example.com" visited a page 400 days ago
    When I run "mautic:housekeeping --page-hits --batch-size=10 --archive --dry-run"
    Then "batches@example.com" has 1 page hit
    And "page_hits" has no archive
    And the output does not say "copied to a housekeeping_archive_"

  Scenario Outline: The options that work batch by batch need --batch-size
    When I run "mautic:housekeeping <options>"
    Then the output says "<option> needs --batch-size."
    And the command ends with exit code 1

    Examples:
      | options                           | option                |
      | --lead --max-rows=10              | --max-rows            |
      | --lead --archive                  | --archive             |
      | --email-stats --unlink-segments   | --unlink-segments     |
      | --ip-addresses                    | --ip-addresses        |
      | --anonymous-contacts              | --anonymous-contacts  |
