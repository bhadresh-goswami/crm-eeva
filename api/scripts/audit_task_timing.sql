-- Read-only audit for the legacy schema. Run before migration in a separate session.
-- The dump exports TIMESTAMP values in UTC. This alone does not verify the writer's timezone.
SET SESSION time_zone = '+00:00';
WITH measured AS (
  SELECT t.id, s.name AS task_status, t.task_start_time, t.task_end_time,
         t.duration AS stored_minutes,
         TIMESTAMPDIFF(SECOND,t.task_start_time,t.task_end_time) AS elapsed_seconds
  FROM tasks t JOIN task_status_master s ON s.id=t.status_id
)
SELECT task_status, COUNT(*) AS tasks,
       SUM(task_start_time IS NULL) AS missing_start,
       SUM(task_end_time IS NULL) AS missing_end,
       SUM(CASE WHEN elapsed_seconds<0 THEN 1 ELSE 0 END) AS reversed_times,
       SUM(CASE WHEN elapsed_seconds>=0 AND NOT (stored_minutes <=> FLOOR(elapsed_seconds/60)) THEN 1 ELSE 0 END) AS mismatches,
       SUM(CASE WHEN elapsed_seconds>=0 AND stored_minutes=FLOOR(elapsed_seconds/60) THEN 1 ELSE 0 END) AS arithmetic_matches
FROM measured GROUP BY task_status ORDER BY task_status;

SELECT t.id AS task_id,t.task_start_time AS original_start,t.task_end_time AS original_end,
       t.duration AS stored_minutes,
       TIMESTAMPDIFF(SECOND,t.task_start_time,t.task_end_time) AS difference_seconds,
       (SELECT MAX(c.created_at) FROM task_comments c WHERE c.task_id=t.id) AS last_comment,
       (SELECT MAX(f.created_at) FROM task_feedback f WHERE f.task_id=t.id) AS last_feedback,
       CASE WHEN t.task_start_time IS NULL OR t.task_end_time IS NULL THEN 'Missing timestamp'
            WHEN t.task_end_time<t.task_start_time THEN 'End precedes start'
            ELSE 'Duration mismatch' END AS problem
FROM tasks t JOIN task_status_master s ON s.id=t.status_id
WHERE LOWER(s.name)='completed' AND (
  t.task_start_time IS NULL OR t.task_end_time IS NULL OR t.task_end_time<t.task_start_time
  OR NOT (t.duration <=> TIMESTAMPDIFF(MINUTE,t.task_start_time,t.task_end_time))
)
ORDER BY t.id;
