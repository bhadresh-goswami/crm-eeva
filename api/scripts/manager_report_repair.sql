-- MariaDB. Back up before running in phpMyAdmin. Adds storage for new cancellation reasons.
ALTER TABLE tasks ADD COLUMN IF NOT EXISTS cancellation_reason VARCHAR(500) NULL;
-- Review remaining legacy records. No guessed timestamps are written.
SELECT COUNT(*) tasks,
 SUM(scheduled_start_utc IS NULL AND start_time IS NOT NULL) legacy_schedules,
 SUM(clock_verified=0 AND task_start_time IS NOT NULL) unverified_starts,
 SUM(task_start_time IS NOT NULL AND task_end_time<task_start_time) reversed_clocks
FROM tasks;
