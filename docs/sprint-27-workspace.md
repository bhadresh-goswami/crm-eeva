# Sprint 27 deployment

## Rollout

1. Back up the CRM database and apply `api/scripts/sprint_27_workspace.sql` to it before serving the Sprint 27 API. The migration creates four tables and can be applied again. It preserves existing tasks, task type IDs, assignments, feedback, invoices, and payments.
2. Set `CRM_TOKEN_SIGNING_KEY` to a randomly generated secret of at least 32 characters. Generate it with `openssl rand -hex 32` and keep it in the server secret store. Configure the same value for every API instance. Existing sessions issued before signing was enabled will need to sign in again.
3. Build and deploy the UI and PHP API together. For background push, run `composer install --no-dev --prefer-dist --optimize-autoloader` in `api` and make the dependencies available to the PHP CLI job. Serve the UI over HTTPS with `/task-alerts-worker.js` at the site root.

## Desktop task alerts

Set `TASK_ALERT_VAPID_PUBLIC_KEY`, `TASK_ALERT_VAPID_PRIVATE_KEY`, and `TASK_ALERT_VAPID_SUBJECT` on the API and job host. Use a valid `mailto:` or HTTPS contact for the subject. To generate one VAPID key pair, run the command below from `api` after Composer install and store the resulting private key as a secret.

```sh
php -r 'require "vendor/autoload.php"; print_r(Minishlink\WebPush\VAPID::createVapidKeys());'
```

Run `api/scripts/deliver_task_alerts.php` every minute with PHP CLI. Experts open **Task alerts** and select **Enable desktop alerts** on the browser where they want to receive alerts. The linked browser receives task assignment, scheduled start reminders in the last five minutes, and a scheduled end reminder if the task is still running. Alerts follow the latest active assignment. Each distinct assignment or schedule has a unique alert record. Ending a task stops its overdue reminder. The in-app inbox can display new alerts with the tab open. Background push requires the scheduled job, browser permission, and an OS and browser configuration that accepts background notifications. Browser permissions and OS Focus or Do Not Disturb can suppress a notification.

## Admin day-end report

Set `ADMIN_DAY_END_EMAILS` to the comma-separated list of approved admin recipients. Configure the existing CRM mail transport. Run `api/scripts/send_admin_day_end_report.php` every 15 minutes. It uses the previous Eastern Time calendar day, saves a snapshot after midnight ET, and records successful delivery once per report date. A failed send retries on the next run while that date is still yesterday ET. The dashboard can also calculate any selected report date without sending email. Review job logs during rollout.

The report counts tasks scheduled to start within the ET calendar day. Pending includes pending, assigned, and in-progress tasks. Completed includes completed tasks and their success or rejected outcomes. Feedback pending uses the same eligibility rule as the feedback workflow. Revenue uses the recorded value of completed tasks in INR. Invoice and payment processing are outside this report.

Example job entries for a host with the CRM checked out at `/srv/crm`. Configure the variables for the cron environment or in the API’s server-managed environment file.

```cron
* * * * * /usr/bin/flock -n /tmp/crm-task-alerts.lock /usr/bin/php /srv/crm/api/scripts/deliver_task_alerts.php
*/15 * * * * /usr/bin/flock -n /tmp/crm-day-end.lock /usr/bin/php /srv/crm/api/scripts/send_admin_day_end_report.php
```

## Admin workspace

Use **Manage users** for accounts and **Manage task types and feedback** for task type names, active status, and questionnaire assignment. An inactive type stays attached to historical tasks. To change a questionnaire for a type that has saved feedback, create a new task type and assign the questionnaire there. The catalog shows the system role and task status names used by the existing permission and workflow logic.
