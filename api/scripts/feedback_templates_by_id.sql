-- MariaDB / phpMyAdmin. Apply before deploying the API.
-- Initial mappings for the CRM catalog. Preserve administrator choices on rerun.
CREATE TABLE IF NOT EXISTS task_type_feedback_templates (
 task_type_id INT PRIMARY KEY, template_key VARCHAR(80) NOT NULL
) ENGINE=InnoDB;
ALTER TABLE task_feedback ADD COLUMN IF NOT EXISTS feedback_template_key VARCHAR(80) NULL;
START TRANSACTION;
INSERT INTO task_type_feedback_templates (task_type_id,template_key)
SELECT tt.id, seed.template_key FROM task_types tt
JOIN (
 SELECT 1 id,'interview support' template_key UNION ALL SELECT 2,'interview support'
 UNION ALL SELECT 3,'jdc' UNION ALL SELECT 4,'ruc' UNION ALL SELECT 5,'ruc'
 UNION ALL SELECT 6,'tac' UNION ALL SELECT 8,'mock'
 UNION ALL SELECT 9,'free counselling' UNION ALL SELECT 10,'training session'
) seed ON seed.id=tt.id
LEFT JOIN task_type_feedback_templates m ON m.task_type_id=tt.id
WHERE m.task_type_id IS NULL;
-- Keep existing submissions readable if the administrator changes a mapping.
UPDATE task_feedback f JOIN tasks t ON t.id=f.task_id
JOIN task_type_feedback_templates m ON m.task_type_id=t.task_type_id
SET f.feedback_template_key=m.template_key WHERE f.feedback_template_key IS NULL AND m.template_key <> '';
COMMIT;
SELECT tt.id,tt.name,m.template_key FROM task_types tt
LEFT JOIN task_type_feedback_templates m ON m.task_type_id=tt.id ORDER BY tt.id;
