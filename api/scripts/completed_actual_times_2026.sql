-- MariaDB / phpMyAdmin. Run the whole file unchanged first for counts.
-- Scope is the April to December 17 export. Narrow dates for mixed clock sources.
-- Verify a backup and pause writes before applying. Set both flags to 1 only
-- for periods where recorded TIMESTAMP values in a UTC session are confirmed.
-- No schedule, duration, assignment, outcome or original clock is changed.
SET @apply_changes=0;
SET @actual_is_utc=0;
SET @from_day='2026-04-01', @until_day='2026-12-18', @last_id=4065;
SET @old_zone=@@session.time_zone;
SET SESSION time_zone='+00:00';
SET @spring='2026-03-08 07:00:00', @fall='2026-11-01 06:00:00';
SET @changed=0;
DROP TEMPORARY TABLE IF EXISTS crm_actual_check26;
CREATE TEMPORARY TABLE crm_actual_check26 (
 id INT PRIMARY KEY, finding VARCHAR(32), start_utc DATETIME, end_utc DATETIME
) ENGINE=InnoDB;
DELIMITER $$
BEGIN NOT ATOMIC
 DECLARE EXIT HANDLER FOR SQLEXCEPTION
 BEGIN
   ROLLBACK;
   SET SESSION time_zone=@old_zone;
   RESIGNAL;
 END;
 START TRANSACTION;
 IF @apply_changes=1 AND (@actual_is_utc<>1 OR
   (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()
   AND table_name IN ('tasks','task_timing_history') AND engine='InnoDB')<>2) THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Confirm UTC and InnoDB timing schema first';
 END IF;
 INSERT INTO crm_actual_check26
 SELECT t.id, CASE
   WHEN t.task_start_time IS NULL THEN 'Missing start'
   WHEN t.task_end_time IS NULL THEN 'Missing end'
   WHEN t.task_end_time<t.task_start_time THEN 'Reversed'
   WHEN t.clock_verified=1 THEN 'Already verified'
   WHEN t.actual_start_et IS NOT NULL OR t.actual_end_et IS NOT NULL THEN 'Review existing snapshot'
   WHEN t.duration IS NULL OR t.duration<>TIMESTAMPDIFF(MINUTE,t.task_start_time,t.task_end_time) THEN 'Minutes disagree'
   WHEN TIMESTAMPDIFF(SECOND,t.task_start_time,t.task_end_time) NOT BETWEEN 60 AND 86399 THEN 'Under 1 min or at least 24 h'
   WHEN YEAR(t.task_start_time)<>2026 OR YEAR(t.task_end_time)<>2026 OR t.task_start_time<t.created_at THEN 'Review dates'
   ELSE 'Eligible after UTC confirmation' END,t.task_start_time,t.task_end_time
 FROM tasks t JOIN task_status_master s ON s.id=t.status_id
 WHERE LOWER(TRIM(s.name))='completed' AND t.id<=@last_id
 AND t.created_at>=@from_day AND t.created_at<@until_day;
 IF @apply_changes=1 AND @actual_is_utc=1 THEN
   INSERT INTO task_timing_history(task_id,event_type,recorded_utc,metadata)
   SELECT id,'Original',UTC_TIMESTAMP(),JSON_OBJECT('batch','completed_actual_times_2026',
     'clock_verified',0,'task_start_time',start_utc,'task_end_time',end_utc,
     'actual_start_et',NULL,'actual_end_et',NULL)
   FROM crm_actual_check26 WHERE finding='Eligible after UTC confirmation';
   SET @expected=ROW_COUNT();
   UPDATE tasks t JOIN crm_actual_check26 r ON r.id=t.id
   JOIN task_status_master s ON s.id=t.status_id
   SET t.actual_start_et=IF(r.start_utc>=@spring AND r.start_utc<@fall,
       CONCAT(r.start_utc-INTERVAL 4 HOUR,'-04:00'),CONCAT(r.start_utc-INTERVAL 5 HOUR,'-05:00')),
       t.actual_end_et=IF(r.end_utc>=@spring AND r.end_utc<@fall,
       CONCAT(r.end_utc-INTERVAL 4 HOUR,'-04:00'),CONCAT(r.end_utc-INTERVAL 5 HOUR,'-05:00')),
       t.clock_verified=1
   WHERE r.finding='Eligible after UTC confirmation' AND LOWER(TRIM(s.name))='completed'
     AND t.clock_verified=0 AND t.actual_start_et IS NULL AND t.actual_end_et IS NULL
     AND t.task_start_time=r.start_utc AND t.task_end_time=r.end_utc
     AND t.duration=TIMESTAMPDIFF(MINUTE,r.start_utc,r.end_utc);
   SET @changed=ROW_COUNT();
   IF @changed<>@expected THEN
     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Task data changed during review. Rolled back.';
   END IF;
 END IF;
 COMMIT;
END$$
DELIMITER ;
SET SESSION time_zone=@old_zone;
SELECT finding AS original_check,COUNT(*) AS tasks,
 IF(finding='Eligible after UTC confirmation',@changed,0) AS updated,
 MIN(id) AS first_example_id
FROM crm_actual_check26 GROUP BY finding ORDER BY finding;
