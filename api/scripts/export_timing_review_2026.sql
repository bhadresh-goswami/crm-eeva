-- Read-only MariaDB preview. Run alone in phpMyAdmin, export query results as CSV.
-- Legacy schedule proposals assume India time. Assignment candidates assume UTC.
-- Scope matches the default bulk review. No session variables or temporary tables.
SELECT x.id,x.state,x.issue AS original_clock_check,x.duration,x.seconds_worked,
 x.task_start_time AS recorded_start_utc,x.task_end_time AS recorded_end_utc,
 x.schedule_check,
 IF(x.schedule_check='Overlapping schedule',x.start_et,NULL) AS proposed_start_et,
 IF(x.schedule_check='Overlapping schedule',x.end_et,NULL) AS proposed_end_et,
 IF(x.issue IN ('Matching interval','Already verified'),
    (SELECT COUNT(*) FROM task_assignments a WHERE a.task_id=x.id
       AND a.assigned_utc IS NULL AND a.assigned_et IS NULL AND YEAR(a.assigned_at)=2026
       AND a.assigned_at BETWEEN x.created_at AND x.task_start_time),0) AS candidate_assignments,
 x.clock_verified,x.timing_version,x.actual_start_et,x.actual_end_et
FROM (
 SELECT r.*,
 CASE
    WHEN r.timing_version<>0 OR r.scheduled_start_utc IS NOT NULL OR r.scheduled_end_utc IS NOT NULL THEN 'Existing timing fields'
    WHEN r.issue NOT IN ('Matching interval','Already verified') THEN 'Skipped by clock or status'
    WHEN r.s IS NULL OR r.e IS NULL OR YEAR(r.s)<>2026 OR YEAR(r.e)<>2026
      OR TIME_TO_SEC(r.start_time) NOT BETWEEN 0 AND 86399 OR TIME_TO_SEC(r.end_time) NOT BETWEEN 0 AND 86399
      OR r.e<=r.s THEN 'Missing or invalid schedule'
    WHEN r.s<r.created_at OR r.task_start_time>=r.e OR r.task_end_time<=r.s THEN 'Review date or zone'
    ELSE 'Overlapping schedule' END AS schedule_check,
   r.s-INTERVAL IF(r.s>='2026-03-08 07:00:00' AND r.s<'2026-11-01 06:00:00',4,5) HOUR AS start_et,
   r.e-INTERVAL IF(r.e>='2026-03-08 07:00:00' AND r.e<'2026-11-01 06:00:00',4,5) HOUR AS end_et
 FROM (
 SELECT t.id,ts.name AS state,t.duration,t.created_at,t.start_time,t.end_time,t.task_start_time,t.task_end_time,
   t.clock_verified,t.timing_version,t.scheduled_start_utc,t.scheduled_end_utc,t.actual_start_et,t.actual_end_et,
   CASE WHEN t.task_end_time<t.task_start_time THEN 'Reversed'
        WHEN LOWER(ts.name)<>'completed' OR ts.name IS NULL THEN 'Other status'
        WHEN t.task_start_time IS NULL THEN 'Missing start'
        WHEN t.task_end_time IS NULL THEN 'Missing end'
        WHEN t.duration IS NULL OR t.duration<>TIMESTAMPDIFF(MINUTE,t.task_start_time,t.task_end_time) THEN 'Duration mismatch or missing'
        WHEN TIMESTAMPDIFF(SECOND,t.task_start_time,t.task_end_time)<60 THEN 'Under one minute'
        WHEN TIMESTAMPDIFF(SECOND,t.task_start_time,t.task_end_time)>=86400 THEN 'At least 24 hours'
        WHEN YEAR(t.task_start_time)<>2026 OR YEAR(t.task_end_time)<>2026 OR t.task_start_time<t.created_at THEN 'Review dates'
        WHEN t.clock_verified=1 THEN 'Already verified'
        WHEN t.actual_start_et IS NOT NULL OR t.actual_end_et IS NOT NULL THEN 'Partial snapshot'
        ELSE 'Matching interval' END AS issue,
   TIMESTAMPDIFF(SECOND,t.task_start_time,t.task_end_time) AS seconds_worked,
   TIMESTAMP(t.due_date,t.start_time)-INTERVAL 330 MINUTE AS s,
   TIMESTAMP(t.due_date,t.end_time)+INTERVAL (t.end_time<t.start_time) DAY-INTERVAL 330 MINUTE AS e
 FROM (
   SELECT id,status_id,duration,due_date,start_time,end_time,clock_verified,timing_version,
     scheduled_start_utc,scheduled_end_utc,actual_start_et,actual_end_et,
     TIMESTAMPADD(SECOND,UNIX_TIMESTAMP(created_at),'1970-01-01 00:00:00') AS created_at,
     TIMESTAMPADD(SECOND,UNIX_TIMESTAMP(task_start_time),'1970-01-01 00:00:00') AS task_start_time,
     TIMESTAMPADD(SECOND,UNIX_TIMESTAMP(task_end_time),'1970-01-01 00:00:00') AS task_end_time
   FROM tasks WHERE id<=4065
 ) t LEFT JOIN task_status_master ts ON ts.id=t.status_id
 WHERE t.created_at>='2026-04-01' AND t.created_at<'2026-12-18'
 ) r
) x
ORDER BY FIELD(x.issue,'Reversed','Missing start','Missing end','Duration mismatch or missing')=0,
 FIELD(x.issue,'Reversed','Missing start','Missing end','Duration mismatch or missing'),x.id DESC;
