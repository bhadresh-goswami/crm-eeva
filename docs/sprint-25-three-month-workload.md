# Sprint 25 • Three-month reporting and workload • 16 December 2026

## Goal

Reduce login and report traffic while keeping history accessible. Preserve outstanding work and financial records. No data deletion, new tables or automated migrations in this increment.

## Delivered increment

- [x] Compute the inclusive Eastern calendar range on the server, clamping the day to the last day of the target month. Use the due date, falling back to the stored end date and then creation date if undated. Legacy fallback dates use the database session date and may differ near midnight.
- [x] Default the shared Tasks workspace and its counters to three months plus open work. All dates and custom dates remain available. Limit remaining bulk task readers to three pages at a time per invocation.
- [x] Combine dashboard task counters into one aggregate. Apply the range to the dashboard status API requested by the UI. Skip manager change polling while hidden.
- [x] Restrict Team Workload to the existing admin and manager roles. Return one row per current assignee in one request with one aggregate query after schema checks. Count overdue work once. Use planned minutes within the selected period and exclude cancellations. Legacy start and end clocks assume at most one overnight crossing. Missing plans contribute no minutes.
- [x] Add the techGuide wordmark to Candidates, Candidate Report and Candidate Performance.

## Acceptance and deployment

Deploy the PHP services, controllers and router together with the rebuilt UI and public SVG. Test on staging with both schema versions. Keep the existing timing migration plan for verified clocks. Revert the UI and API together if rollout fails.

1. Run PHP tests in api/tests, then node --test tests/*.mjs and npm run build in ui.
2. Check month-end, Eastern midnight, old open tasks, historical selection and count agreement.
3. Open Team Workload as manager. Expect one workload request and no task-list fan-out. Check a duplicated active assignment, an overnight plan and an overdue task. Apply a historical range without open work, export CSV and simulate an API failure. Expect one inline error and no empty-success table.
4. Verify candidate screens on mobile and desktop. Confirm any separate candidate portal repository before changing its branding.

## Remaining work in priority order

- [ ] Extend the range selector to expert and coordinator-specific data sources, timing reports, candidate analytics, and invoices. Always include unpaid and partially paid balances. Check access scopes for each role and export.
- [ ] Replace manager dashboard multi-status downloads with dedicated aggregates. Implement per-session request deduplication, cancellation, concurrency limits and background polling controls.
- [ ] Measure query plans and index cost on staging, then load-test 10, 25 and 50 users. Target workload p95 under one second and dashboard p95 under two seconds.
- [ ] Add daily summaries, correction-driven refresh jobs, reconciliation and permission-scoped caching. Always recheck transactional balances.
- [ ] Queue large exports, add notification delivery monitoring and an admin health page. Consider physical archival only after measuring growth.

## Manager report compatibility checks

Deploy the Sprint 25 PHP controller and services to the API host used by the UI. Rebuilding the React bundle alone leaves the old SQL in place. Confirm the original schedule timezone before relying on legacy availability. Set the PHP environment variable CRM_LEGACY_SCHEDULE_ZONE to its IANA name. The fallback uses Asia/Kolkata, matching the migration default. A single zone cannot resolve mixed historical sources. Migrated databases use scheduled_start_utc.

On a staging copy, run these checks both before and after migration.

- Load Tech Vs Tasks for November 16 through December 16, 2026. Verify counts remain available and unverified durations show as unavailable.
- Load Feedback For Client with a completed training task and submitted feedback. Verify the row is present even without a verified start.
- With the default legacy zone, a December 17, 2026 00:30 schedule belongs in the December 16 2 PM Eastern slot. Its UTC equivalent is December 16 19:00. Check 48 slots that day, 46 on March 8 and 50 on November 1.
- Simulate a failed request on each page. Expect a single inline error, no SQL text, and successful recovery with Retry or Refresh.

## Expert API rollout for the December 17 schema

Deploy the complete Sprint 25 PHP code to the API host, preserving server-specific secrets and database configuration. Build the UI with VITE_API_BASE_URL pointing at the same API. Check that PHP workers are serving the new code before switching the frontend. No schema change is required for expert task lists and dashboard analytics. No cleanup script is part of this rollout.

1. Sign in as an expert. Check the active task list, a filtered task list, and dashboard analytics for successful JSON responses. A missing clock_verified column means historical clock differences are unverified. Recalculation and manual timing corrections require the separate reviewed migration.
2. For migrated schedules reminders use scheduled_end_utc. On older databases reminders require an explicitly confirmed CRM_LEGACY_SCHEDULE_ZONE. Expert availability estimates alone are insufficient confirmation. Leave the variable unset for mixed or unknown sources. In that case the in-app status requests verification and no timed desktop reminder is sent. The legacy table has no per-row zone. New schedule entries use Eastern wall times, so reconcile older non-Eastern schedules before mixing them with new entries.
3. Check an overnight task, a late start and a completed task. The scheduled deadline and elapsed work are distinct. Check the running task bar, the manager report, and the feedback flow. Never infer actual time worked from the stored duration alone.
4. Verify historical schedules and actual timestamps independently before running the separate timing migration. Avoid bulk duration corrections on legacy records.
