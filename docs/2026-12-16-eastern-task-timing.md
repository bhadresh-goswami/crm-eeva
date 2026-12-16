# Eastern task timing • 16 December 2026

## Deployment

Deploy the API and UI together during a maintenance window. This version needs a database migration before taking traffic. Keep the same timezone policy for cron jobs and web requests.

1. Confirm the CLI uses the intended database in `api/config/database.php`. Use a staging copy first. The supplied schema uses MariaDB, JSON support, InnoDB and triggers. The migration account needs schema, trigger and data modification privileges. Check for triggers with conflicting names before applying. The script replaces the triggers defined in `api/scripts/task_events.sql`.
2. Stop application writes and scheduled jobs. Create a complete database backup including triggers, outside the web root. Verify that it can be restored. The CLI checks that the file exists and has content. The operator must verify the backup and source timezone.
3. Run the dry run below from the checkout. The old UI treated schedules as India time. Confirm the source before applying. If a schedule came from another zone, include it in the reviewed overrides on the **first** run.

```bash
php api/scripts/migrate_task_timing.php --schedule-zone=Asia/Kolkata
```

4. Compare the counts with the original data and review ambiguous wall times. Supply an optional JSON file using task IDs for schedule and actual, and assignment IDs for assignment. The examples below illustrate the syntax and are not evidence of the source zone. For actual timestamps use the source of the values **as read in a UTC database session**. MySQL TIMESTAMP columns already convert between the storage and session zones.

```json
{
  "schedule": {"123": "America/New_York"},
  "actual": {"123": "UTC", "456": "Asia/Kolkata"},
  "assignment": {"789": "UTC"}
}
```

5. Apply with reviewed options. Omit the zones option if no overrides are confirmed. Use `--actual-zone` and `--assignment-zone` only when the source is established for every remaining row in the respective group.

```bash
php api/scripts/migrate_task_timing.php --apply \
  --backup=/secure/crm-before-timing.sql --schedule-zone=Asia/Kolkata \
  --zones=/secure/reviewed-zones.json
```

6. The script creates new fields, preserves original timing data in task_timing_history, converts schedules once, and installs event triggers. DDL commits separately. On any error keep writes paused and investigate before resuming. To roll back restore the verified full backup and previous API and UI together. Protect history and backup files as production data.
7. Repeating the command skips schedules already migrated. A subsequent reviewed zone file can resolve previously unverified actual and assignment values. Never invent start or completion times. Review conflicting timestamps and multiple work sessions individually. A zone mapping for actual applies to both endpoints.
8. Check a new assignment, an overnight start and completion, and feedback completion before reopening. Confirm the report shows the assigned expert, full dates, timezone suffixes and matching durations. An expert needs an open signed-in tab to receive reminders. The admin timing quality filter is in Reports → Task Reports.

## Interpretation

The task form takes America/New_York wall time. EST and EDT follow daylight saving. The form rejects nonexistent and ambiguous start times. Original date and clock fields represent the Eastern schedule after migration. UTC schedule instants resolve end dates and repeated hours. Task timestamps use UTC connections, with offset-bearing Eastern snapshots for new starts, ends and assignments. Keep triggers and the connection initialization in sync.

The report shows elapsed hours, minutes and seconds. Stored minutes are whole minutes rounded down. Extra worked time compares elapsed duration with planned duration. End delay compares completion with the scheduled finish. A late start can cause different results. Running rows use the report generation time and refresh every minute. Unknown-zone rows have a separate unverified clock difference, excluded from measured totals. A matching duration only confirms arithmetic. The actor who completed a task may differ from the last assigned expert.

The timing report selects the active assignment first, then the latest historical assignment. New schedule, assignment and status events are visible in the calculation dialog. The migration cannot reconstruct a prior reschedule or an unrecorded action. Check Export CSV for all filtered rows. It opens in spreadsheet software.

## Checks

Run `php api/tests/TaskTimingTest.php`, the remaining PHP test scripts, `node --test ui/tests/taskTiming.test.mjs` and `npm run build` from ui for the last command. Tests include overnight work, missing timestamps, mismatches and both daylight-saving changes.

## Correct individual records

Before migration, run `api/scripts/audit_task_timing.sql` in a separate database session. It works with the legacy task tables and only reads data. The first result shows counts per status. The second lists completed tasks that have missing endpoints, reversed times or a duration mismatch. A matching interval alone cannot prove the timezone.

After the migration and deployment, sign in as an administrator and open **Reports → Task Reports → View calculation → Correct timing**. Managers and coordinators can review calculations. Only an administrator can preview or save corrections.

1. Select the task and check the recorded values against independent evidence. A last comment or feedback timestamp can help investigate, but it does not establish when work started or finished.
2. Choose actual work, schedule or assignment. For unverified values select the confirmed source timezone separately for each timestamp or enter the corrected Eastern value manually. Leave uncertain groups unchecked. Actual work corrections require both endpoints and a finished task.
3. Record the reason and evidence. Preview the proposed Eastern dates, seconds and whole minutes. A preview writes nothing.
4. Save only after reviewing. Changes are transactional. A concurrent change requires reopening the record. Task history stores the administrator, reason and before/after values. The form preserves assignment identity and completion status.
5. Reopen the calculation to verify the result. Ambiguous or nonexistent Eastern wall times require separate review. Avoid bulk timezone assumptions for mixed historical records.
