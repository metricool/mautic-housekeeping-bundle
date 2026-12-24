# Mautic Housekeeping

Mautic Housekeeping deletes old rows from Mautic's largest tables, so the database stays small. It started from Leuchtfeuer's Housekeeping bundle (see Credits) and adds `--exclude-emails` on `--page-hits`, `--batch-size`, `--max-rows`, `--archive`, `--lead-object`, `--ip-addresses`, `--ip-slice`, `--unlink-segments`, `--exclude-segment-emails`, `--anonymous-contacts` and the `housekeeping_skip_email_stats_tokens` setting.

## Overview / Purpose / Features
This plugin provides a Mautic Housekeeping Command for database cleanup purposes.

## Requirements / Version Support
- Mautic 5.2, 7.2 or 7.3
- PHP 8.1 to 8.3 on Mautic 5.2, PHP 8.2 to 8.4 on Mautic 7.2, PHP 8.3 on Mautic 7.3

## Installation
### Composer
This plugin can be installed through composer, as `metricool/mautic-housekeeping-bundle`. It goes into `plugins/HousekeepingBundle`.
### Manual Installation
Alternatively, it can be installed manually, following the usual steps:
- Download `mautic-housekeeping-bundle-<version>.zip` from the release on GitHub
- Unzip it into the Mautic `plugins` directory, which gives `plugins/HousekeepingBundle`
- In the Mautic backend, go to the `Plugins` page as an administrator
- Click on the `Install/Upgrade Plugins` button to install the Plugin.
  OR
- If you have shell access, execute `php bin\console cache:clear` and `php bin\console mautic:plugins:reload` to install the plugins.
### Turn it on
After either way of installing, open "Mautic Housekeeping" on the `Plugins` page, set `Is Enabled?` to `Yes` and save. Until then the command stops with "not enabled" and `housekeeping_skip_email_stats_tokens` does nothing.

The plugin's row in `plugin_integration_settings` is named `Housekeeping`, as the `Plugins` page names it. An update from 1.0.0 keeps one row with that name, published if any old row was, and deletes the others, such as a row named `housekeeping`.
### Moving from Housekeeping by Leuchtfeuer
The old plugin's switch does not carry over. After the move:
- Remove `plugins/LeuchtfeuerHousekeepingBundle`, install this plugin and turn it on again.
- Change every crontab line from `leuchtfeuer:housekeeping` to `mautic:housekeeping`.


## Command
Command to delete lead_event_log table entries, campaign_lead_event_log table entries, email_stats table entries where the referenced email entry is currently not published and email_stats_devices table entries.

Important: Do not send such an email again, because the contacts would get it again. While this plugin is enabled, Mautic rejects publishing it again.

```
bin/console mautic:housekeeping --page-hits
```
Name at least one cleanup option from the list below. A run with none stops with an error and deletes nothing. Entries older than 365 days are deleted unless `--days-old` says otherwise.

### Parameter
```
-d  | --days-old                | Specifies the minimum age of the entries to be deleted, as a whole number of days. Default: 365 days
-r  | --dry-run                 | Execute as dry run. No entries will be deleted
    | --batch-size              | Process this many rows at a time, each batch committed on its own, instead of one large transaction. Off by default.
    | --max-rows                | Stop the run once it has deleted or changed this many rows in all. Needs --batch-size. Rows removed through a foreign key cascade are not counted, and neither are the segment links that --unlink-segments removes. Off by default.
    | --archive                 | Copy every row the run deletes or changes, and the rows a foreign key cascade removes with them, to a housekeeping_archive_<table> table in the same transaction. Needs --batch-size. Off by default.
-o  | --optimize-tables         | After the cleanup, runs OPTIMIZE TABLE on the tables it changed, those its foreign key cascades changed included, so their free space goes back to the disk. A table without the Mautic table prefix is left out. Needs a cleanup option. Has no effect on a dry run.
-i  | --cmp-id                  | Delete only data for a specific campaign ID from campaign_lead_event_log
-c  | --campaign-lead           | Only entries from the campaign_lead_event_log table will be deleted
-m  | --email-stats             | Only entries from the email_stats table where the referenced email entry is currently not published and from the email_stats_devices table will be deleted.
-t  | --email-stats-tokens      | Only set tokens fields in Email Stats Records to NULL instead of deleting the whole record
-l  | --lead                    | Only entries from the lead_event_log table will be deleted.
    | --lead-object             | Only these objects from lead_event_log will be deleted, the rest are kept. Accepts comma-separated list (e.g., segment,import). Implies --lead.
-p  | --page-hits               | Only entries from the page_hits table will be deleted.
    | --exclude-emails          | Exclude specific email IDs from event log cleanup. Accepts comma-separated list of email IDs (e.g., 1,44,61). Works with --email-stats, --email-stats-tokens and --page-hits. The rows of no email are still cleaned.
    | --exclude-segment-emails  | Also exclude every email that a segment filter names, read from all segments when the run starts. Add more filter fields whose values are email IDs, comma-separated (e.g., --exclude-segment-emails=plugin_email_clicked). Works with --email-stats, --email-stats-tokens and --page-hits. Off by default.
    | --unlink-segments         | With --email-stats, remove the segments of each email whose rows are deleted, so it cannot be sent again to the same contacts. Needs --batch-size. Off by default.
    | --anonymous-contacts      | Delete the contacts that were never identified and never active, added more than --days-old days ago. Needs --batch-size.
    | --ip-addresses            | Delete the rows of ip_addresses that no other table uses. Needs --batch-size.
    | --ip-slice                | With --ip-addresses, check only slice N of M of the IDs, for example 5/31. Off by default.
```

### Config parameters
Set in `config/local.php`.
```
housekeeping_skip_email_stats_tokens | Set to true to stop saving tokens in email_stats (Mautic 5.1+). Sending is not affected, but "view in browser" shows them unfilled and its links do not work. Stats already stored lose their tokens when saved again, for example when the email is opened. Default: false
```

### Notice
- Every last entry from the campaign_lead_event_log per campaign will be kept. This is due to contacts restarting campaigns if there is no last step preserved in the log.

### Deleting huge ammounts of data
- Use `--batch-size` (for example `--batch-size=5000`), so that each batch is committed on its own. If a run stops, what it already committed stays deleted, and running it again carries on. `--campaign-lead` works out which rows to keep for every batch, so use a larger batch size there.
- Add `--max-rows` a little above what `--dry-run` counts, so a wrong `--days-old` cannot delete far more than you expect. The run then stops at the limit and says so in its output. The rest waits for the next run.
- Add `--archive` to keep what the run removes, so it can be put back. The archive tables have the same columns as their source table, with no keys except an index on a column that points at `ip_addresses`, and a generated column such as `email_stats.generated_sent_date` becomes a plain one. If the write and the copy of a batch ever differ, the batch is rolled back and the run stops. The command never empties the archive tables, so see [What the archive keeps](#what-the-archive-keeps). After a Mautic upgrade changes a table's columns, the next run with `--archive` stops with an error until its archive table is renamed or dropped. A table whose delete would set another table's column to NULL is rejected, and so is one whose cascade does not come through a single key on its id, and one that a table in another database points at.
- It might happen that the plugin fails to delete if the data is too large to handle. In that case: Create the following bash script and iterate through the deletion day by day:
```
#!/bin/sh
DOCROOT="path/to/mautic"
TIME="/usr/bin/time"
OUT="$DOCROOT/../log/housekeeping-loop.date +%Y%m%d_%H%M%S"
START=put_start_day_here #(for example 200)
END=put_end_day_here  #(for example 100)
OP="put_your_operator_here" #(for example "-m" for emails / "-p" for page_hits | needs to be in "")

seq $START -1 $END |while read i ; do
echo "********** $i **********" >> $OUT
$TIME -ao $OUT sudo -u www-data php $DOCROOT/bin/console mautic:housekeeping $OP -d $i 2>&1 >>$OUT
sleep 2
done
```

### What the archive keeps
With `--archive`, the `housekeeping_archive_<table>` tables hold full copies of the rows a run deleted or changed. So personal data can stay there after the original rows are gone: contacts, email addresses, IP addresses and page visits. `--unlink-segments` keeps the segment links it removes there too, even without `--archive`. Deleting a contact in Mautic, `mautic:maintenance:cleanup` and `mautic:anonymize:ip` do not reach these tables.

The archive tables have almost no indexes, so most statements in this section read a whole table. Run them while no cleanup runs.

This lists the archive tables, each with its contact ID column if it has one. If your Mautic tables have a prefix, add it before `housekeeping_archive_` and before every other table name in this section:
```
SELECT t.table_name, c.column_name FROM information_schema.tables t LEFT JOIN information_schema.columns c ON c.table_schema = t.table_schema AND c.table_name = t.table_name AND c.column_name IN ('lead_id', 'contact_id') WHERE t.table_schema = DATABASE() AND t.table_name LIKE 'housekeeping_archive_%';
```

To erase a contact, follow these steps in order. Leave out an archive table that the list does not show, and include those you renamed:
1. Run the first statement below. It finds the `email_stats` rows and their copies by contact ID or email address. Run it again with any other ID or address it shows for the contact, and with the `merged_id` values that `contact_merge_records` has for its `contact_id`, which are contacts merged into it. Use all of them in the next steps. Deleting a contact in Mautic clears its ID in `email_stats`. If no row shows the ID of a contact that is already gone, take `object_id` from the `audit_log` rows with `lead` as `object` and the address in `details`. Without the ID, you can find only the copies of its `email_stats` rows, by address.
2. Run the second statement and keep the IP addresses it shows. Run it again with `housekeeping_archive_` before the four table names inside the brackets that do not have it, because the copies can hold other addresses. If the list shows a table of another plugin with an IP address column, read that column too.
3. Delete the copies that have no contact ID, while you can still find them: those of `email_stats_devices` and `email_stat_replies` by `stat_id`, with the row IDs from step 1, and those of `campaign_lead_event_failed_log` by `log_id`, with the row IDs the contact has in `campaign_lead_event_log` and in its archive table. If the list shows a table of another plugin without a contact ID column, delete its copies the same way, by its column that points at the contact's rows.
4. Delete its rows from every table the list shows with a contact ID column, and its own row from `housekeeping_archive_leads`, by `id`.
5. Delete by `email_address` from `housekeeping_archive_email_stats` and `housekeeping_archive_email_stats_tokens`, because a row copied after the contact was deleted has no contact ID. Delete the IP addresses from step 2 from `housekeeping_archive_ip_addresses`. A run copies an address there only when no table uses it, so no other contact needs that copy.
6. Delete the contact in Mautic. Mautic keeps its `email_stats` and `page_hits` rows and only clears their contact ID, so a later run can still copy them. To keep its page visits out of the archive, delete its `page_hits` rows by `lead_id` before you delete the contact.
7. Later runs can copy its data again. After each run that archives `email_stats` or its tokens, repeat steps 1, 3 and 5, until step 1 finds no row. After each run with `--ip-addresses --archive`, delete the IP addresses from step 2 from `housekeeping_archive_ip_addresses` again. If `ip_addresses` has none of them after that, you can stop.
```
SELECT id, lead_id, email_address FROM email_stats WHERE lead_id = 123 OR email_address = 'name@example.com' UNION SELECT id, lead_id, email_address FROM housekeeping_archive_email_stats WHERE lead_id = 123 OR email_address = 'name@example.com' UNION SELECT id, lead_id, email_address FROM housekeeping_archive_email_stats_tokens WHERE lead_id = 123 OR email_address = 'name@example.com';
SELECT i.ip_address FROM ip_addresses i JOIN (SELECT ip_id FROM lead_ips_xref WHERE lead_id = 123 UNION SELECT ip_id FROM page_hits WHERE lead_id = 123 UNION SELECT ip_id FROM email_stats WHERE lead_id = 123 OR email_address = 'name@example.com' UNION SELECT ip_id FROM housekeeping_archive_email_stats_tokens WHERE lead_id = 123 OR email_address = 'name@example.com' UNION SELECT ip_id FROM email_stats_devices WHERE stat_id IN (<row IDs from step 1>)) contact_ips ON contact_ips.ip_id = i.id;
DELETE FROM housekeeping_archive_email_stats_devices WHERE stat_id IN (<row IDs from step 1>);
DELETE FROM housekeeping_archive_page_hits WHERE lead_id = 123;
DELETE FROM housekeeping_archive_leads WHERE id = 123;
DELETE FROM housekeeping_archive_email_stats WHERE lead_id = 123 OR email_address = 'name@example.com';
DELETE FROM housekeeping_archive_email_stats_tokens WHERE lead_id = 123 OR email_address = 'name@example.com';
DELETE FROM housekeeping_archive_ip_addresses WHERE ip_address IN (<IP addresses from step 2>);
```

To expire old copies:
- No column says when a row was copied, and some tables have no date at all. So rename each archive table, for example every month, and drop the renamed one when its time is up. The next run that archives to the table makes a new one.
- Or delete by the date of the row itself, such as `date_hit` in `page_hits`, `date_sent` in `email_stats` or `date_added` in `lead_event_log`. A row can be years old when it is copied, so this can delete a copy the day after it was made. Repeat the statement until it deletes no row.
```
RENAME TABLE housekeeping_archive_page_hits TO housekeeping_archive_page_hits_2026_12;
DROP TABLE housekeeping_archive_page_hits_2025_12;
DELETE FROM housekeeping_archive_page_hits WHERE date_hit < NOW() - INTERVAL 730 DAY LIMIT 10000;
```

To restore rows:
- Check that they are still wanted, and leave out any contact who asked to be erased. The same cleanup deletes them again on its next run, because they are still old.
- Put parents back before children: contacts before their rows, and `email_stats` before `email_stats_devices`.
- A row can point at a contact, email, page or IP address that was deleted since. The copy then fails on its foreign key. Put NULL in that column if it allows it, or leave the row out. Do not turn off `foreign_key_checks`, because the row would then point at nothing.
- List the columns and leave out the generated ones, such as `generated_sent_date` in `email_stats`. See [contacts](#anonymous-contacts-that-were-never-active) and [IP addresses](#unused-ip-addresses) for how to put these back.
- Copy the rows back and delete them from the archive in one transaction. The archive has no unique key, so a later run could add the same rows again, and the next restore would then fail on a duplicate ID.
- `housekeeping_archive_email_stats_tokens` holds copies of `email_stats` rows that lost only their tokens. Put back only the `tokens` column, with an `UPDATE`.
- After you put `email_stats` rows back, Mautic still [rejects publishing the email](#publishing-such-an-email-again-is-rejected), because `housekeeping_cleaned_emails` still lists it. When all rows of the email and of its variants and translations are back, delete their rows from that table. If you left rows out, the email stays rejected, because it has fewer rows than its sent count. Do not clone it to get around this, because a clone goes to everyone in its segments.

### Segment emails and `--email-stats`
A segment email goes to the contacts in its segments who have no `email_stats` row for it. `--email-stats` deletes these rows for closed emails: emails that are unpublished, or whose end date passed more than `--days-old` days ago. If such an email sends again, it goes again to the same contacts. While this plugin is enabled, Mautic rejects publishing it again (see below). Every run with `--email-stats`, also a dry run, prints a warning about this.

`--unlink-segments` stops a second send. Each batch removes the segments of the emails whose rows it deletes, in the same transaction, before it deletes the rows. An email with no segments sends to nobody. To send it again, someone has to add segments to it in the email form.
- Variants and translations count as one email, because Mautic does not send an email to contacts who already got one of its variants or translations. When the rows of one of them go, all of them lose their segments. The rows of a closed email are kept while one of its variants or translations is still open, or is in `--exclude-emails`.
- Each batch checks and locks these related emails before it writes, so an email published during the run keeps its segments.
- Only emails that lose rows in the run lose their segments. An email unpublished to pause a send counts as closed too, so it loses its segments if it has rows older than `--days-old`.
- The removed links are copied first to `housekeeping_archive_email_list_xref`, with or without `--archive`. To put them back, copy the rows from there into `email_list_xref`.
- The removed links do not count towards `--max-rows`. Each email loses its links only when the run deletes rows of it, so the limit bounds them too.
- It needs `--batch-size`. A dry run counts the links it would remove.

#### Publishing such an email again is rejected
While the plugin is published, Mautic rejects any change that lets a segment email send again after its rows went: publishing it, moving its end date later, or clearing its end date. The email form, the API, the publish toggle and Mautic 7's Schedule send window all show why, and say to clone the email and choose its segments instead. A clone has no rows, so it sends to everyone in its segments.
- An email lost rows when `--email-stats` deleted some, or when it has fewer `email_stats` rows than its sent count, which covers rows deleted before this check existed. Mautic lowers the sent count when a send fails and its row goes.
- Each run records the emails whose rows it deletes in `housekeeping_cleaned_emails`, in the same transaction as the delete.
- Variants and translations count as one email here too: an email is rejected when any of them lost rows, or when the parent a save gives it lost rows.
- Writes that skip the email form and Mautic's email events, such as API v2, are checked when Doctrine writes them. API v2 answers 422 with Mautic's generic error text, because Mautic shows the real message only for a few API errors.
- A save that overlaps a cleanup batch on the same email waits for that batch, then fails, so it cannot publish rows the batch deleted.
- On Mautic 5, the publish toggle answers with an error page instead of a message. The email stays unpublished.
```
bin/console mautic:housekeeping --email-stats --unlink-segments --days-old=365 --batch-size=5000
```

### Emails named in segment filters
A segment can filter on one email, with "Read a specific email" or "Was sent a specific email". Its members come from the `email_stats` rows of that email, so deleting those rows changes who is in the segment. `--exclude-segment-emails` keeps them.
- When the run starts, before it deletes anything, it reads the filters of every segment, published or not. Every email they name is excluded, as if it were in `--exclude-emails`. It adds to `--exclude-emails` and works with the same options: `--email-stats`, `--email-stats-tokens` and `--page-hits`.
- It reads the `lead_email_received` and `lead_email_sent` filters, with any operator. A plugin can add a filter whose values are email IDs too, for example one on clicks in `page_hits`. Add its field name to the option, comma-separated: `--exclude-segment-emails=plugin_email_clicked`.
- If the filters of a segment cannot be read, or one of these filters holds a value that is not an email ID, the run stops with an error before it deletes anything.
- Filters such as "Read any email (date)", "Read any email X number of times" or "Clicked any link from any email" read the same rows without naming an email. So do these filters with the "empty" or "not empty" operator, because Mautic then ignores their value. No email ID can keep these segments as they are, so the output lists them in a warning.
- A filter with no field name stops the run before it deletes anything too. Filters that a custom operator filter holds are read like any other filter.
- The filters are read once per run. A filter added during a run counts from the next run.
- With `--unlink-segments`, the variants and translations of a named email keep their `email_stats` rows and their segments too.
```
bin/console mautic:housekeeping --email-stats --page-hits --exclude-segment-emails --days-old=365 --batch-size=5000
```

### Anonymous contacts that were never active
Mautic's own `mautic:maintenance:cleanup` deletes anonymous contacts by their last activity. A contact whose `last_active` is empty never matches, so it stays for good. With `--gdpr` the command does reach these contacts, but it deletes identified contacts too.

`--anonymous-contacts` deletes the contacts that:
- were never identified (`date_identified` is empty) and were never active (`last_active` is empty),
- were added more than `--days-old` days ago (a contact with no `date_added` stays),
- have every unique identifier field empty, `email` included. A value of only spaces counts as a value. The fields are read from `lead_fields` when the run starts, so an identifier field you added counts too,
- have no row in a table whose foreign key to `leads` does not cascade, such as `page_hits`, `email_stats` or `form_submissions`. Such a row means the contact did something. These tables are read from the database when the run starts.

How a run works:
- The rows that a foreign key cascade removes with a contact go too: its segment memberships, its `lead_event_log` rows, its IP links, its campaign memberships and the like.
- It needs `--batch-size`. `--max-rows` counts the contacts, not the rows their cascade removes.
- Each batch runs at READ COMMITTED, so it locks only the contacts it deletes. If binary logging is on, `binlog_format` must be `ROW` or `MIXED`.
- Each batch checks again, under lock, that no row in those other tables points at its contacts. If one does, the batch is rolled back and the run stops.
- With `--archive`, each batch copies its contacts to `housekeeping_archive_leads` and the rows their cascade removes to `housekeeping_archive_<table>`, in the same transaction. Before it copies, it checks that no table points at those rows, because the delete would change such a row without a copy, for example a `campaign_lead_event_failed_log` row. If one does, the batch is rolled back and the run stops. The output says how many rows the cascade removed from each table.
- `--dry-run` counts the contacts and the rows their cascade would remove from each table. It also counts the rows one level further down that point at those rows. A run with `--archive` stops on them, and a run without it removes or changes them, or stops where their key blocks the delete.
- A foreign key from a table in another database, to `leads` or to any table its cascade reaches, stops the run before it deletes anything.
- A foreign key from `leads` to itself stops the run before it deletes anything, because MySQL cannot delete from a table that the same statement reads.
- A foreign key from `leads` to a table its cascade reaches stops the run before it deletes anything, because the delete could then remove or change other contacts through it.
- Rows in tables with no foreign key, such as `integration_entity`, keep the contact's ID, as with Mautic's own cleanup.

To put contacts back, copy them first, then their rows. `housekeeping_archive_leads` has `generated_email_domain` as a plain column, so leave it out of the column list:
```
INSERT INTO leads (<all columns except generated_email_domain>) SELECT <same columns> FROM housekeeping_archive_leads WHERE ...;
INSERT INTO lead_lists_leads SELECT * FROM housekeeping_archive_lead_lists_leads WHERE lead_id IN (...);
```
Do the same for each other `housekeeping_archive_` table the run filled, for example `lead_event_log` and `lead_ips_xref`. `campaign_leads` has generated columns too, `generated_date_added_hour`, `_day`, `_week`, `_month` and `_year`, so leave them out of its column list in the same way.

```
bin/console mautic:housekeeping --anonymous-contacts --days-old=180 --batch-size=500 --max-rows=100000 --archive
```

### Unused IP addresses
`--ip-addresses` deletes the rows of `ip_addresses` that no other table uses. `--days-old` has no effect on it, because the table has no date column. It needs `--batch-size`, and MySQL 8.0 or MariaDB 10.6 or newer. If binary logging is on, `binlog_format` must be `ROW` or `MIXED`, because each batch runs at READ COMMITTED.

An address counts as used when one of these tables points at it:
- Any table with a foreign key to `ip_addresses`, whatever the key does on delete. The command reads the keys each time it starts, so tables that Mautic or a plugin add later count too.
- Any `housekeeping_archive_` table with the same column, so archived rows can always be put back. Each needs an index on that column, so it is quick to check. When `--archive` creates such a table, it adds the index, named `housekeeping_ip_id`. For a table without it, a dry run prints the `ALTER TABLE` statement that adds it, and a real run stops with that statement before it deletes any address. Run the statement once. It changes no rows, but on a large archive table it can take minutes. If you rename an archive table, keep your Mautic table prefix and `housekeeping_archive_` at the start of its name.

The command stops with an error before it deletes any address when no foreign key points at `ip_addresses`, when a key comes from another database, when a `housekeeping_archive_` table has no index on its address column, or when any other table has the same column with no foreign key. A new row in such a table does not wait for the delete, so the address it points at could be deleted under it. Add a foreign key from that column to `ip_addresses`, or drop the table, then run the command again. Other cleanups in the same run, such as `--page-hits`, run first, so their deletes are already done when one of these errors stops the run.

How a run works:
- It leaves out the newest 1000000 IDs, because Mautic saves a new address a moment before the row that uses it.
- It reads the IDs in small steps, so no query runs for long.
- Each batch is locked, checked again and deleted in its own short transaction. It skips any address that another transaction holds, and keeps any address that came into use since the IDs were read. The output says how many were kept, and a later run checks them again. `--batch-size=1000` keeps each lock short.
- One narrow case remains: a request that looked up an address before the batch, and saves its row after the delete, gets a foreign key error. Mautic logs it and loses that one row, for example a page hit. A request that was creating a new contact fails. The next visit from that address creates the address again.
- During the batches, the command lowers its own lock waits to 30 seconds, or keeps a lower wait the session already has, and puts them back at the end. A batch that waits longer is rolled back and tried once more, so it never holds its locks for long, and a read of the next IDs that waits longer is tried once more too. If the second try fails too, the run stops with an error and logs how many rows it deleted and up to which ID it checked. Batches already done stay done.
- Each batch runs at READ COMMITTED, so its delete only holds up new rows that point at an address in the batch. Mautic can keep adding other rows to the tables that use an address.
- A row written with `foreign_key_checks=0`, as some imports do, does not wait for the delete. If it points at an address in the batch, it can end up pointing at a deleted address.
- When `--max-rows` stops a run early, the output says the ID it stopped at, so you know which IDs it did not check.
- If a foreign key to `ip_addresses`, or a table with the same column, is added or dropped during the run, the run stops with an error. Batches already done stay done. Run it again.
- With `--archive`, each deleted address is copied to `housekeeping_archive_ip_addresses` in the same transaction. To put one back, copy its row from there into `ip_addresses`. New addresses never reuse those IDs.
- Do not also run Mautic's `mautic:unusedip:delete`. It does not know about the archive tables.
- Deleted rows free space inside the table, but the database file does not shrink. `--optimize-tables` gives the space back by rebuilding the tables the run changed. A rebuild of a large table takes a long time and needs free disk the size of that table.

One slice a night:
Checking every address of a large table can take hours. `--ip-slice=N/M` checks one slice instead. The IDs are cut into blocks of 100000. Slice N takes block N, then every Mth block after it. Run a different N each night, and the whole table is checked every M nights:
```
bin/console mautic:housekeeping --ip-addresses --ip-slice=5/31 --batch-size=1000 --max-rows=200000 --archive
```
In a crontab, write each `%` as `\%`. This value picks the next slice every day, so each slice runs every 31 days:
```
--ip-slice=$(( $(date +\%s) / 86400 \% 31 + 1 ))/31
```
This value moves to the next slice every day, even when `--max-rows` or an error stopped the slice before. The IDs it did not reach wait until that slice comes back, 31 days later, unless you run that slice again by hand. So set `--max-rows` above what one slice deletes, or leave it out while a large backlog is cleared.

A run without `--ip-slice` checks the whole table in one go. If it stops, run it again. It starts from the first ID again.

`--dry-run` counts what a run would delete, in the same small steps and outside any transaction. It changes nothing, not even an index. It reads as much as a real run, so try it on one slice first. While an archive table has no index, it reads that whole table for each address it checks.

## Code checks
The code passes PHPStan at its highest level (`phpstan.neon`) and Mautic's PHP-CS-Fixer rules (`.php-cs-fixer.php`), with one difference: `@return` tags that repeat the native type stay. Every function limits the complexity (`phpcs.xml.dist`, PHP_CodeSniffer). The tests (`phpunit.xml.dist`) are measured with mutation testing (`infection.json5`, Infection). Under Infection each worker, numbered from 1, uses its own test database, the `DB_NAME` database with the worker number added (`mautictest_1`, `mautictest_2` and so on), and its own local config file `config/local_<worker>.php` when Mautic's `config/paths_local.php` is `.github/mutation/paths_local.php`. The behaviour of each option is written as Gherkin features in `features/`, which Codeception runs (`codeception.yml`).

The checks and the tests run from a Mautic install with its development dependencies, with the plugin in `plugins/HousekeepingBundle`. The tests run on Mautic 7.2 and 7.3 with `phpunit.xml.dist` and on Mautic 5.2 with `phpunit-mautic5.xml.dist` (PHPUnit 9). The features run on both with `codeception.yml`. Like Mautic's functional tests, they drop the test database that `DB_NAME` names and create it again. An exported `DB_NAME` wins over Mautic's `.env.test` files. The other checks run on Mautic 7.2. PHP_CodeSniffer and Infection are not part of Mautic's development dependencies.

GitHub Actions (`.github/workflows/ci.yaml`) run the tests and the features on Mautic 5.2.4 with PHP 8.1, 8.2 and 8.3, on Mautic 7.2.0 and 7.3.0 with PHP 8.3 and on the latest 7.2 release with PHP 8.2, 8.3 and 8.4, and the other checks with mutation testing on the latest 7.2 release, for every pull request and every push to `main`. On each of these Mautic and PHP versions they also install Mautic in its production environment without a table prefix, then load the plugin. Mutation testing runs 4 workers and must finish within 15 minutes.

`.github/workflows/release.yaml` builds `mautic-housekeeping-bundle-<version>.zip` from each published release, with the plugin in a `HousekeepingBundle` folder, and attaches it to the release. It stops when the tag does not match the version in `Config/config.php`. On a pull request it only builds the ZIP.

## Credits
Based on [Housekeeping by Leuchtfeuer](https://github.com/Leuchtfeuer/mautic-housekeeping-bundle), modified since 5 November 2026.

Original author: Leuchtfeuer Digital Marketing GmbH, mautic@Leuchtfeuer.com

## License
This plugin is licensed under the GPL v3 License, or any later version, as the original. See [LICENSE](LICENSE).
