-- MariaDB 10.6+. Run the entire file in a fresh session with the CRM database selected.
-- Stop writers and verify a restorable backup before applying. Check invoice retention rules.
-- Set the Eastern calendar date of the run. The cutoff day is retained.
SET @as_of = '2026-12-16';
SET @delete_key = 'PREVIEW';

DELIMITER //
BEGIN NOT ATOMIC
  DECLARE cutoff DATE;
  DECLARE changed_rows INT DEFAULT 1;
  DECLARE has_history BOOLEAN;
  DECLARE old_zone VARCHAR(64) DEFAULT @@session.time_zone;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION
  BEGIN
    ROLLBACK;
    SET time_zone = old_zone;
    RESIGNAL;
  END;
  SET cutoff = DATE_SUB(DATE(@as_of), INTERVAL 3 MONTH);
  IF cutoff IS NULL OR DATE(@as_of)>UTC_DATE() OR @@foreign_key_checks=0 THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Check run date and enable foreign key checks';
  END IF;
  IF EXISTS (SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE()
    AND table_name IN ('tasks','invoices','invoice_items','invoice_payments','task_assignments',
      'task_feedback','task_files','task_comments','task_alert_events','ai_generated_questions',
      'client_task_results','task_timing_history') AND engine <> 'InnoDB') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Requires transactional InnoDB tables';
  END IF;
  SET has_history = EXISTS (SELECT 1 FROM information_schema.tables
    WHERE table_schema=DATABASE() AND table_name='task_timing_history');
  -- UTC midnight conservatively retains boundary hours on TIMESTAMP columns.
  SET time_zone = '+00:00';
  DROP TEMPORARY TABLE IF EXISTS purge_t, purge_i, purge_link;
  CREATE TEMPORARY TABLE purge_t (id BIGINT PRIMARY KEY) ENGINE=InnoDB;
  CREATE TEMPORARY TABLE purge_i (id BIGINT PRIMARY KEY) ENGINE=InnoDB;
  CREATE TEMPORARY TABLE purge_link (tid BIGINT, iid BIGINT, INDEX(tid), INDEX(iid)) ENGINE=InnoDB;
  START TRANSACTION;
  INSERT INTO purge_t SELECT id FROM tasks
    WHERE created_at >= '1000-01-01' AND created_at < cutoff
      AND (due_date IS NULL OR due_date < cutoff)
      AND (task_start_time IS NULL OR task_start_time < cutoff)
      AND (task_end_time IS NULL OR task_end_time < cutoff)
      AND (paid_at IS NULL OR paid_at < cutoff);
  INSERT INTO purge_i SELECT id FROM invoices
    WHERE created_at >= '1000-01-01' AND created_at < cutoff
      AND (from_date IS NULL OR from_date < cutoff)
      AND (to_date IS NULL OR to_date < cutoff)
      AND (updated_at IS NULL OR updated_at < cutoff);
  DELETE p FROM purge_i p JOIN invoice_payments x ON x.invoice_id=p.id
    WHERE x.payment_date>=cutoff OR x.created_at>=cutoff OR (x.payment_date IS NULL AND x.created_at IS NULL);
  DELETE p FROM purge_i p JOIN invoice_items x ON x.invoice_id=p.id
    WHERE x.created_at>=cutoff OR x.created_at IS NULL;
  DELETE p FROM purge_t p JOIN invoice_items x ON x.task_id=p.id
    WHERE x.created_at>=cutoff OR x.created_at IS NULL OR x.invoice_id IS NULL;
  DELETE p FROM purge_t p JOIN task_assignments x ON x.task_id=p.id WHERE x.assigned_at>=cutoff;
  DELETE p FROM purge_t p JOIN task_files x ON x.task_id=p.id WHERE x.created_at>=cutoff;
  DELETE p FROM purge_t p JOIN task_comments x ON x.task_id=p.id WHERE x.created_at>=cutoff;
  DELETE p FROM purge_t p JOIN task_feedback x ON x.task_id=p.id WHERE x.created_at>=cutoff OR x.updated_at>=cutoff;
  DELETE p FROM purge_t p JOIN client_task_results x ON x.task_id=p.id WHERE x.submitted_at>=cutoff OR x.updated_at>=cutoff;
  DELETE p FROM purge_t p JOIN task_alert_events x ON x.task_id=p.id WHERE x.created_at>=cutoff OR x.read_at>=cutoff OR x.delivered_at>=cutoff;
  DELETE p FROM purge_t p JOIN ai_generated_questions x ON x.task_id=p.id WHERE x.created_at>=cutoff OR x.updated_at>=cutoff;
  IF has_history THEN
    DELETE p FROM purge_t p JOIN task_timing_history h ON h.task_id=p.id WHERE h.recorded_utc>=cutoff;
  END IF;
  INSERT INTO purge_link SELECT id,invoice_id FROM tasks WHERE invoice_id IS NOT NULL
    UNION SELECT task_id,invoice_id FROM invoice_items WHERE task_id IS NOT NULL AND invoice_id IS NOT NULL;
  -- Propagate protection across shared invoices and referenced resume files.
  WHILE changed_rows > 0 DO
    DELETE p FROM purge_t p JOIN purge_link l ON l.tid=p.id LEFT JOIN purge_i i ON l.iid=i.id WHERE i.id IS NULL;
    SET changed_rows=ROW_COUNT();
    DELETE p FROM purge_i p JOIN purge_link l ON l.iid=p.id LEFT JOIN purge_t t ON l.tid=t.id WHERE t.id IS NULL;
    SET changed_rows=changed_rows+ROW_COUNT();
    DELETE p FROM purge_t p JOIN task_files f ON f.task_id=p.id
      JOIN ai_generated_questions q ON q.resume_file_id=f.id WHERE q.task_id IS NULL OR q.task_id<>p.id;
    SET changed_rows=changed_rows+ROW_COUNT();
  END WHILE;
  SELECT DATABASE() AS db_name, cutoff AS keep_from, @delete_key AS mode,
    (SELECT COUNT(*) FROM purge_t) AS tasks_to_delete,
    (SELECT COUNT(*) FROM purge_i) AS invoices_to_delete,
    (SELECT COUNT(*) FROM invoice_items x JOIN purge_i p ON x.invoice_id=p.id) AS items_to_delete,
    (SELECT COUNT(*) FROM invoice_payments x JOIN purge_i p ON x.invoice_id=p.id) AS payments_to_delete;
  IF BINARY @delete_key = BINARY 'DELETE_OLDER_THAN_3_MONTHS' THEN
    DELETE x FROM invoice_payments x JOIN purge_i p ON x.invoice_id=p.id;
    DELETE x FROM invoice_items x JOIN purge_i p ON x.invoice_id=p.id;
    DELETE x FROM ai_generated_questions x JOIN purge_t p ON x.task_id=p.id;
    DELETE x FROM client_task_results x JOIN purge_t p ON x.task_id=p.id;
    DELETE x FROM task_alert_events x JOIN purge_t p ON x.task_id=p.id;
    DELETE x FROM task_feedback x JOIN purge_t p ON x.task_id=p.id;
    DELETE x FROM task_comments x JOIN purge_t p ON x.task_id=p.id;
    DELETE x FROM task_files x JOIN purge_t p ON x.task_id=p.id;
    IF has_history THEN
      DELETE x FROM task_timing_history x JOIN purge_t p ON x.task_id=p.id;
    END IF;
    DELETE x FROM task_assignments x JOIN purge_t p ON x.task_id=p.id;
    DELETE x FROM tasks x JOIN purge_t p ON x.id=p.id;
    DELETE x FROM invoices x JOIN purge_i p ON x.id=p.id;
    COMMIT;
    SELECT 'Committed' AS result;
  ELSE
    ROLLBACK;
    SELECT 'Preview only. No CRM rows changed.' AS result;
  END IF;
  SET time_zone=old_zone;
  DROP TEMPORARY TABLE purge_t, purge_i, purge_link;
END//
DELIMITER ;
