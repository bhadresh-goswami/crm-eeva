# Task duration and desktop reminders — 2026-12-15

Deploy the PHP API and UI together. No schema changes are required for the supplied database.

## Check desktop alerts

1. Open the CRM over HTTPS in a desktop browser. Localhost also works.
2. Sign in and select **Test desktop notification** above the workspace. Allow notifications when prompted. The test does not change any task.
3. Look for **CRM task reminder** on the desktop or in notification history. If it is missing, check the browser's site permission, operating system notifications and Do Not Disturb.
4. In a test workspace, assign an expert a task ending a few minutes from now. Start the task as the expert. Leave the CRM tab open. The expert should see a reminder within the last five minutes, another at the scheduled end and one after five minutes overdue. Checks run every 20 seconds and browsers can delay background tabs.
5. Select **Complete task** to open the End Task form. Confirm the task ID, enter a comment and submit. **Remind in 5 min** snoozes the alert in this tab without changing the schedule. Tasks never complete automatically.
6. For an escalation check, leave a test task running. The assigning coordinator should see an alert at 15 minutes overdue and managers at 30 minutes. Their signed-in tabs check every 30 seconds. Admins can test desktop notifications and inspect reports.

Each recipient needs an open CRM tab for automatic reminders. Closing all tabs stops checks. Desktop permission is optional for in-app alerts.

## Read timing reports

Manager **Tasks Summary** and **Task Reports** show the active assignment, scheduled window, actual timestamps, planned minutes, duration and overtime. Task Reports date filters use the due date. Running duration is measured when the report loads. Refresh to update it.

Overtime measures minutes worked beyond the planned duration. Reminders instead use the scheduled finish in India time. A late start can trigger a reminder before the worker has spent the planned number of minutes. Task lists show the stored duration, which starts as the planned value and is updated when work ends. Reports show a dash when actual duration is unknown.

Run the timing tests with Node 24 using `node --test ui/tests/taskTiming.test.mjs`.
