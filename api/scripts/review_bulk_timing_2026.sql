-- MariaDB / phpMyAdmin. Import the whole file. Requires the existing timing schema.
-- For a paginated preview or CSV run export_timing_review_2026.sql separately.
-- Before applying, pause writers and verify a restorable backup including triggers.
-- Set apply_changes=1 AND enable only independently confirmed sources below.
-- Narrow the creation date range if different periods used different time zones.
-- Actual clocks are TIMESTAMP values as read in a UTC session. Assignment is DATETIME.
-- First run unchanged. Compare the result with the read-only export.
-- Schedule conversion replaces legacy due_date/start_time/end_time with Eastern values.
-- Assignment and schedule require a verified clock or verification in this run.
SET @clocks_written=0, @schedules_written=0, @assignments_written=0;
SET @apply_changes=0;
SET @actual_is_utc=0;
SET @schedule_is_india=0;
SET @assignment_is_utc=0;
SET @from_day='2026-04-01', @until_day='2026-12-18', @last_id=4065;
SET @skip_ids=''; -- optional comma-separated task IDs without spaces
SET @old_zone=@@session.time_zone;
SET SESSION time_zone='+00:00';
-- US Eastern transitions in UTC for 2026 only. No named time zone tables needed.
SET @spring='2026-03-08 07:00:00', @fall='2026-11-01 06:00:00';
DROP TEMPORARY TABLE IF EXISTS crm_review26;
DROP TEMPORARY TABLE IF EXISTS crm_assign26;
CREATE TEMPORARY TABLE crm_review26 (
 id INT PRIMARY KEY, state VARCHAR(80), issue VARCHAR(60), seconds_worked BIGINT,
 verify_clock TINYINT, s DATETIME, e DATETIME, schedule_check VARCHAR(60),
 start_et DATETIME, end_et DATETIME
) ENGINE=InnoDB;
CREATE TEMPORARY TABLE crm_assign26 (
 id INT PRIMARY KEY,task_id INT, stamp DATETIME, INDEX(task_id)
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
 IF @apply_changes=1 AND (@last_id>4065 OR @from_day<'2026-04-01' OR @until_day>'2026-12-18'
    OR @until_day<=@from_day OR (@actual_is_utc<>1 AND @assignment_is_utc<>1 AND @schedule_is_india<>1)) THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Check historical scope and confirm at least one timing source';
 END IF;
 IF @apply_changes=1 AND (SELECT COUNT(*) FROM information_schema.tables
   WHERE table_schema=DATABASE() AND table_name IN ('tasks','task_assignments','task_timing_history')
   AND engine='InnoDB')<>3 THEN
   SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Expected three InnoDB timing tables';
 END IF;

 INSERT INTO crm_review26(id,state,issue,seconds_worked,verify_clock,s,e)
 SELECT t.id,ts.name,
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
        ELSE 'Matching interval' END,
   TIMESTAMPDIFF(SECOND,t.task_start_time,t.task_end_time),0,
   TIMESTAMP(t.due_date,t.start_time)-INTERVAL 330 MINUTE,
   TIMESTAMP(t.due_date,t.end_time)+INTERVAL (t.end_time<t.start_time) DAY-INTERVAL 330 MINUTE
 FROM tasks t LEFT JOIN task_status_master ts ON ts.id=t.status_id
 WHERE t.created_at>=@from_day AND t.created_at<@until_day AND YEAR(t.created_at)=2026
   AND t.id<=@last_id AND NOT FIND_IN_SET(t.id,@skip_ids);

 UPDATE crm_review26 r JOIN tasks t ON t.id=r.id SET
   r.verify_clock=(r.issue='Matching interval'),
   r.schedule_check=CASE
    WHEN t.timing_version<>0 OR t.scheduled_start_utc IS NOT NULL OR t.scheduled_end_utc IS NOT NULL THEN 'Existing timing fields'
    WHEN r.issue NOT IN ('Matching interval','Already verified') THEN 'Skipped by clock or status'
    WHEN r.s IS NULL OR r.e IS NULL OR YEAR(r.s)<>2026 OR YEAR(r.e)<>2026
      OR TIME_TO_SEC(t.start_time) NOT BETWEEN 0 AND 86399 OR TIME_TO_SEC(t.end_time) NOT BETWEEN 0 AND 86399
      OR r.e<=r.s THEN 'Missing or invalid schedule'
    WHEN r.s<t.created_at OR t.task_start_time>=r.e OR t.task_end_time<=r.s THEN 'Review date or zone'
    ELSE 'Overlapping schedule' END,
   r.start_et=r.s-INTERVAL IF(r.s>=@spring AND r.s<@fall,4,5) HOUR,
   r.end_et=r.e-INTERVAL IF(r.e>=@spring AND r.e<@fall,4,5) HOUR;

 INSERT INTO crm_assign26
 SELECT a.id,a.task_id,a.assigned_at FROM task_assignments a
 JOIN crm_review26 r ON r.id=a.task_id JOIN tasks t ON t.id=a.task_id
 WHERE r.issue IN ('Matching interval','Already verified')
 AND a.assigned_utc IS NULL AND a.assigned_et IS NULL AND YEAR(a.assigned_at)=2026
 AND a.assigned_at BETWEEN t.created_at AND t.task_start_time;

 IF @apply_changes=1 THEN
   INSERT INTO task_timing_history(task_id,event_type,recorded_utc,metadata)
   SELECT t.id,'Original',UTC_TIMESTAMP(),JSON_OBJECT('batch','review26','due_date',t.due_date,
     'start_time',t.start_time,'end_time',t.end_time,'timing_version',t.timing_version,
     'task_start_time',t.task_start_time,'task_end_time',t.task_end_time,'duration',t.duration,
     'clock_verified',t.clock_verified,'scheduled_start_utc',t.scheduled_start_utc,
     'scheduled_end_utc',t.scheduled_end_utc,'actual_start_et',t.actual_start_et,'actual_end_et',t.actual_end_et)
   FROM tasks t JOIN crm_review26 r ON r.id=t.id
   WHERE (@actual_is_utc=1 AND r.verify_clock=1)
      OR (@schedule_is_india=1 AND r.schedule_check='Overlapping schedule' AND (t.clock_verified=1 OR @actual_is_utc=1));

   IF @actual_is_utc=1 THEN
     UPDATE tasks t JOIN crm_review26 r ON r.id=t.id SET
       t.actual_start_et=IF(t.task_start_time>=@spring AND t.task_start_time<@fall,
         CONCAT(t.task_start_time-INTERVAL 4 HOUR,'-04:00'),CONCAT(t.task_start_time-INTERVAL 5 HOUR,'-05:00')),
       t.actual_end_et=IF(t.task_end_time>=@spring AND t.task_end_time<@fall,
         CONCAT(t.task_end_time-INTERVAL 4 HOUR,'-04:00'),CONCAT(t.task_end_time-INTERVAL 5 HOUR,'-05:00')),
       t.clock_verified=1
     WHERE r.verify_clock=1 AND t.clock_verified=0;
     SET @clocks_written=ROW_COUNT();
   END IF;
   IF @schedule_is_india=1 THEN
     UPDATE tasks t JOIN crm_review26 r ON r.id=t.id SET
       t.scheduled_start_utc=r.s,t.scheduled_end_utc=r.e,t.timing_version=1,
       t.due_date=DATE(r.start_et),t.start_time=TIME(r.start_et),t.end_time=TIME(r.end_et)
     WHERE r.schedule_check='Overlapping schedule' AND t.clock_verified=1 AND t.timing_version=0
       AND t.scheduled_start_utc IS NULL AND t.scheduled_end_utc IS NULL;
     SET @schedules_written=ROW_COUNT();
   END IF;
   IF @assignment_is_utc=1 THEN
     INSERT INTO task_timing_history(task_id,assignment_id,event_type,recorded_utc,metadata)
     SELECT a.task_id,a.id,'Original',UTC_TIMESTAMP(),JSON_OBJECT('batch','review26','assigned_at',a.stamp)
     FROM crm_assign26 a JOIN tasks t ON t.id=a.task_id WHERE t.clock_verified=1;
     UPDATE task_assignments a JOIN crm_assign26 r ON r.id=a.id JOIN tasks t ON t.id=a.task_id
     SET a.assigned_utc=r.stamp,a.assigned_et=IF(r.stamp>=@spring AND r.stamp<@fall,
       CONCAT(r.stamp-INTERVAL 4 HOUR,'-04:00'),CONCAT(r.stamp-INTERVAL 5 HOUR,'-05:00'))
     WHERE t.clock_verified=1 AND a.assigned_utc IS NULL AND a.assigned_et IS NULL;
     SET @assignments_written=ROW_COUNT();
   END IF;
 END IF;
 COMMIT;
END$$
DELIMITER ;
-- Return a single summary so pagination never needs session-local tables.
SELECT COUNT(*) reviewed, COUNT(IF(issue='Matching interval',1,NULL)) matching_intervals,
 COUNT(IF(schedule_check='Overlapping schedule',1,NULL)) overlapping_schedules,
 COUNT(IF(issue='Reversed',1,NULL)) reversed_clocks,
 (SELECT COUNT(*) FROM crm_assign26) candidate_assignments,
 COUNT(IF(issue='Under one minute',1,NULL)) short_intervals,
 COUNT(IF(issue='At least 24 hours',1,NULL)) long_intervals,
 COUNT(IF(issue='Review dates',1,NULL)) suspect_dates,
 @clocks_written AS clocks_written, @schedules_written AS schedules_written,
 @assignments_written AS assignments_written, @apply_changes AS apply_mode
FROM crm_review26;
SET SESSION time_zone=@old_zone;
