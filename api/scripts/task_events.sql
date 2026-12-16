CREATE TRIGGER crm_task_clock BEFORE UPDATE ON tasks FOR EACH ROW
BEGIN
 IF NOT (OLD.status_id <=> NEW.status_id) THEN
   IF (SELECT LOWER(name) FROM task_status_master WHERE id=NEW.status_id) IN ('in progress','active') AND NEW.task_start_time IS NULL THEN
     SET NEW.task_start_time=UTC_TIMESTAMP(), NEW.clock_verified=1;
   END IF;
   IF (SELECT LOWER(name) FROM task_status_master WHERE id=NEW.status_id)='completed' AND NEW.task_end_time IS NULL THEN
     SET NEW.task_end_time=UTC_TIMESTAMP(), NEW.completed_by=@crm_actor, NEW.completion_source='Status change';
   END IF;
 END IF;
 IF NEW.clock_verified AND OLD.clock_verified AND NEW.task_end_time IS NOT NULL AND NEW.task_start_time IS NOT NULL AND NOT (OLD.task_end_time <=> NEW.task_end_time) THEN
   IF NEW.task_end_time < NEW.task_start_time THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Completion precedes start'; END IF;
   SET NEW.duration=TIMESTAMPDIFF(MINUTE,NEW.task_start_time,NEW.task_end_time);
 END IF;
 IF @crm_et_offset IS NOT NULL AND OLD.clock_verified=1 AND NOT (OLD.task_start_time <=> NEW.task_start_time) THEN
   SET NEW.actual_start_et=CONCAT(CONVERT_TZ(NEW.task_start_time,'+00:00',@crm_et_offset),@crm_et_offset);
 END IF;
 IF @crm_et_offset IS NOT NULL AND OLD.clock_verified=1 AND NOT (OLD.task_end_time <=> NEW.task_end_time) THEN
   SET NEW.actual_end_et=CONCAT(CONVERT_TZ(NEW.task_end_time,'+00:00',@crm_et_offset),@crm_et_offset);
 END IF;
END
--
CREATE TRIGGER crm_timing_created AFTER INSERT ON tasks FOR EACH ROW
 INSERT INTO task_timing_history(task_id,actor_id,event_type,recorded_utc,metadata)
 VALUES(NEW.id,@crm_actor,'Created',UTC_TIMESTAMP(),JSON_OBJECT('date',NEW.due_date,'start',NEW.start_time,'end',NEW.end_time,'timezone','America/New_York'))
--
CREATE TRIGGER crm_timing_changed AFTER UPDATE ON tasks FOR EACH ROW
BEGIN
 IF NOT (OLD.status_id <=> NEW.status_id AND OLD.scheduled_start_utc <=> NEW.scheduled_start_utc AND OLD.scheduled_end_utc <=> NEW.scheduled_end_utc AND OLD.task_start_time <=> NEW.task_start_time AND OLD.task_end_time <=> NEW.task_end_time) THEN
 INSERT INTO task_timing_history(task_id,actor_id,event_type,recorded_utc,metadata)
 VALUES(NEW.id,@crm_actor,CASE WHEN NOT (OLD.task_end_time <=> NEW.task_end_time) THEN 'Ended'
 WHEN NOT (OLD.task_start_time <=> NEW.task_start_time) THEN 'Started'
 WHEN OLD.status_id <> NEW.status_id THEN 'Status changed' ELSE 'Rescheduled' END,
 UTC_TIMESTAMP(),JSON_OBJECT('status',NEW.status_id,'date',NEW.due_date,'start',NEW.start_time,'end',NEW.end_time,'timezone','America/New_York','started_utc',NEW.task_start_time,'ended_utc',NEW.task_end_time,'source',NEW.completion_source));
 END IF;
END
--
CREATE TRIGGER crm_assignment_time BEFORE INSERT ON task_assignments FOR EACH ROW SET NEW.assigned_utc=UTC_TIMESTAMP(),
 NEW.assigned_et=CONCAT(CONVERT_TZ(UTC_TIMESTAMP(),'+00:00',@crm_et_offset),@crm_et_offset)
--
CREATE TRIGGER crm_assignment_created AFTER INSERT ON task_assignments FOR EACH ROW
 INSERT INTO task_timing_history(task_id,assignment_id,actor_id,event_type,recorded_utc,metadata)
 VALUES(NEW.task_id,NEW.id,COALESCE(NEW.assigned_by,@crm_actor),'Assigned',UTC_TIMESTAMP(),JSON_OBJECT('user_id',NEW.user_id))
--
CREATE TRIGGER crm_assignment_changed AFTER UPDATE ON task_assignments FOR EACH ROW
BEGIN
 IF OLD.is_active <> NEW.is_active THEN
 INSERT INTO task_timing_history(task_id,assignment_id,actor_id,event_type,recorded_utc,metadata)
 VALUES(NEW.task_id,NEW.id,@crm_actor,IF(NEW.is_active,'Reactivated','Released'),UTC_TIMESTAMP(),JSON_OBJECT('user_id',NEW.user_id));
 END IF;
END
