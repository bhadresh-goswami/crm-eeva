# Sprint 28 rollout

Apply the [Sprint 27 migration](../api/scripts/sprint_27_workspace.sql) first, then apply the [Sprint 28 delivery health migration](../api/scripts/sprint_28_delivery_health.sql). The second migration creates one table for job status. It preserves existing CRM tables and data. Deploy the API, UI, service worker, and both scheduled scripts together. Keep the signed session and delivery settings from [Sprint 27](sprint-27-workspace.md).

Assignment, start, and scheduled-end alerts open the task panel for the assigned expert. The existing task workflow records start, end, and feedback. Draft field values are stored in the browser per account and task until submission. A browser test alert verifies local notification display. Queued background push and report email depend on the live provider, task scheduler, and mail configuration.

The manager availability panel refreshes every 30 seconds. It uses task activity as its data source. Next starts display in Eastern Time. The day-end dashboard saves the task rows with each new report snapshot so drill-downs keep the report's original figures. Earlier snapshots retain their totals. Delivery health shows the last job run, the latest report's email status, and expired browser subscriptions detected by the task alert job.

## Rollout check

1. As a manager, assign a task that requires feedback and confirm the expert sees its assignment alert.
2. As the expert, open the alert and confirm the correct task appears. Start it, end it as completed, and open feedback from that task.
3. Enter part of the feedback, close and reopen the form, then submit the restored draft. The completed task should leave the pending feedback queue.
4. Confirm the manager sees running work and the next scheduled slot in ET. In the admin dashboard, open the report totals and check their task lists and the job status.
5. With live settings and approved test recipients, verify a background alert and the day-end email before rollout.

## Production recovery

If the expert dashboard shows SQL error 1146 for `task_type_feedback_templates`, import `api/scripts/sprint_27_workspace.sql` into the database used by the **API host**. Then import `api/scripts/sprint_28_delivery_health.sql`. In phpMyAdmin, select the API database before importing each file. Both migrations create tables only and are safe to run again.

Set `CRM_TOKEN_SIGNING_KEY` in the PHP environment on the API host, using a secret generated with `openssl rand -hex 32`. Use the same key across API instances, reload PHP if the hosting setup requires it, then sign out and sign back in. Run the configured alert and report jobs from the API deployment. The app and API may stay on their existing domains.

## One-time session signing setup

From the deployed CRM directory on the API host, run `php api/scripts/setup_session_signing.php` as the account running PHP. It creates a private signing key when one is missing and preserves valid existing configuration. Keep the generated local file across deployments. For multiple API instances, configure the same `CRM_TOKEN_SIGNING_KEY` through their server environment instead of generating a separate key per instance.

After setup, sign out and sign back in. Admin Reports still requires the admin role. Signing applies to sessions for every role.
