# Sprint 24 task type rename

The migration changes only the names of task types 1, 2, 3, 4, 5, 6, and 8. The exact before and after values are in [the rename mapping](../api/config/task_type_renames.php). IDs, historical task references and existing questionnaire definitions are preserved.

Deploy the compatibility code before changing the labels. The external interview type defaults to ID 1, matching the prior preferred type. Verify this is the intended type in staging before rollout. An operations team can set `EXTERNAL_INTERVIEW_TASK_TYPE_ID` explicitly. A different ID also changes which historical interviews match duplicate detection.

## Staging and deployment

1. Take and verify a recoverable backup. Confirm the selected database, all seven expected names, the column length, and the absence of UPDATE trigger side effects. Use a migration account that can see UPDATE triggers for the table and can read and update `task_types`.
2. Set `TASK_TYPE_MIGRATION_DSN` to a PDO MySQL DSN with an explicit database name. Supply `TASK_TYPE_MIGRATION_USER` and `TASK_TYPE_MIGRATION_PASSWORD` through the deployment environment. Use PHP CLI with `pdo_mysql`.
3. From the repository root run `php api/scripts/rename_sprint_24_task_types.php --check` to verify the seven titles are uniformly old or new. Run `php api/scripts/rename_sprint_24_task_types.php --apply` for the rename. Mixed and unexpected states abort.
4. Compare tasks, feedback, assignment counts and reports against the staging baseline. Verify the end-to-end task flow for all seven IDs and open historical feedback. Check external interview creation, retry and lookup. Verify the longer labels fit where displayed.
5. Review invoice previews or recalculation on staging. Those flows read the current task-type label for new invoice items. Existing stored invoice labels remain unchanged by this migration. Billing code and screens are outside this sprint.

Run `php api/scripts/rename_sprint_24_task_types.php --rollback` to restore the old labels transactionally. Both releases of the labels work with the compatibility code. Verify the restored labels before rolling back to the older application code.

## Sprint 24.1 SQL option and UI labels

Use [the SQL migration](../api/scripts/sprint_24_1_task_type_titles.sql) in phpMyAdmin as an alternative to the PHP migration above. Select the intended CRM database before importing the entire file. Use a database account with routine creation and execution privileges, temporary-table privileges, and access to read and update `task_types` and inspect its triggers. The script creates and removes its own migration routine and uses a temporary mapping table. It does not alter any application table definitions.

1. Back up the target database and verify the seven IDs in staging. Set `@crm_eeva_title_mode` at the top of the SQL file to `'check'` for the first run. Expect `OK`, zero committed changes, and a result set containing the seven expected titles.
2. Deploy the Sprint 24 and 24.1 compatibility code. Import the file with mode `'apply'`. Expect `OK` and seven committed changes, or zero if all seven new names are already present. Treat a result of `ERROR` as a failed migration, even if phpMyAdmin reports that the SQL batch ran.
3. Refresh the task screens. Confirm the new titles in the task selector and detail, feedback entry and review, and the submitted-feedback list. Feedback continues to use the same underlying templates and stored answers.
4. To reverse the data change, change the mode to `'rollback'` and import the entire file again. Expect `OK` and the original titles in the final result set. If import is interrupted, inspect the displayed titles or run the PHP script with `--check` before retrying.

Task and feedback data continue to reference existing IDs. The SQL only changes `task_types.name`. The feedback API exposes the display title separately from the canonical questionnaire name for compatibility with existing callers.

## Short UI labels and daily report delivery

Task selectors, task details, dashboards and reports use compact display labels while the database retains the full titles. Feedback still resolves its questionnaire independently. The expert daily analytics report counts each renamed ID separately and groups the other types under **Other Tasks**.

For expert report email, verify the current database includes [the daily report delivery table](../api/scripts/create_daily_report_deliveries.sql) and configure the deployment mail transport. Experts can read the report without the delivery table. The page shows a setup message in that case. When the table is present, the API reserves one delivery per expert and report date, so repeating the request will not resend a delivered report. Verify mail delivery in staging using approved test recipients before production use.
