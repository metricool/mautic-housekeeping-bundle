Feature: Segment links of cleaned emails
  In order to publish a cleaned email again without sending it twice to the same contacts
  As an administrator
  I want --unlink-segments to remove the segments of each email whose stats the run deletes, and of its variants and translations, and keep a copy of the links

  Background:
    Given Housekeeping is enabled
    And a contact "unlink@example.com"

  Scenario: The segments of a closed email go with its stats and are kept in the archive
    Given an unpublished segment email "Old newsletter" sent to "Customers, Trials"
    And "unlink@example.com" was sent "Old newsletter" 400 days ago
    When I run "mautic:housekeeping --email-stats --unlink-segments --batch-size=10"
    Then "Old newsletter" has 0 email stats
    And "Old newsletter" is sent to 0 segments
    And the archive of "email_list_xref" holds 2 rows
    And the output says "2 segment links of 1 emails were removed first and kept in"

  Scenario: The segments of a closed variant go with the stats of its closed parent
    Given an unpublished segment email "Old newsletter" sent to "Customers"
    And an unpublished variant "Old newsletter B" of "Old newsletter" sent to "Trials"
    And "unlink@example.com" was sent "Old newsletter" 400 days ago
    When I run "mautic:housekeeping --email-stats --unlink-segments --batch-size=10"
    Then "Old newsletter" is sent to 0 segments
    And "Old newsletter B" is sent to 0 segments
    And the archive of "email_list_xref" holds 2 rows
    And the output says "2 segment links of 2 emails were removed first"

  Scenario: A closed email whose stats are all recent keeps its segments
    Given an unpublished segment email "Old newsletter" sent to "Customers"
    And "unlink@example.com" was sent "Old newsletter" 10 days ago
    When I run "mautic:housekeeping --email-stats --unlink-segments --batch-size=10"
    Then "Old newsletter" has 1 email stat
    And "Old newsletter" is sent to 1 segment

  Scenario: A closed variant keeps its stats and segments while its parent is still published
    Given a published segment email "Spring launch" sent to "Customers"
    And an unpublished variant "Spring launch B" of "Spring launch" sent to "Customers"
    And "unlink@example.com" was sent "Spring launch B" 400 days ago
    When I run "mautic:housekeeping --email-stats --unlink-segments --batch-size=10"
    Then "Spring launch B" has 1 email stat
    And "Spring launch B" is sent to 1 segment
    And the output says "1 closed emails keep their email_stats, because a variant or translation of each is still open or excluded."

  Scenario: A closed variant keeps its stats and segments while its parent is excluded
    Given an unpublished segment email "Old newsletter" sent to "Customers"
    And an unpublished variant "Old newsletter B" of "Old newsletter" sent to "Customers"
    And "unlink@example.com" was sent "Old newsletter B" 400 days ago
    When I run "mautic:housekeeping --email-stats --unlink-segments --batch-size=10 --exclude-emails={email:Old newsletter}"
    Then "Old newsletter B" has 1 email stat
    And "Old newsletter B" is sent to 1 segment
    And the output says "closed emails keep their email_stats"

  Scenario: Without the option the stats go and the segments stay
    Given an unpublished segment email "Old newsletter" sent to "Customers"
    And "unlink@example.com" was sent "Old newsletter" 400 days ago
    When I run "mautic:housekeeping --email-stats --batch-size=10"
    Then "Old newsletter" has 0 email stats
    And "Old newsletter" is sent to 1 segment

  Scenario: A dry run counts the links and changes nothing
    Given an unpublished segment email "Old newsletter" sent to "Customers"
    And "unlink@example.com" was sent "Old newsletter" 400 days ago
    When I run "mautic:housekeeping --email-stats --unlink-segments --batch-size=10 --dry-run"
    Then "Old newsletter" has 1 email stat
    And "Old newsletter" is sent to 1 segment
    And "email_list_xref" has no archive
    And the output says "1 segment links of 1 emails would be removed."

  Scenario: The option needs the email stats cleanup
    When I run "mautic:housekeeping --lead --unlink-segments --batch-size=10"
    Then the output says "--unlink-segments needs --email-stats."
    And the command ends with exit code 1
