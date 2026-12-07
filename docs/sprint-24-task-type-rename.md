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
