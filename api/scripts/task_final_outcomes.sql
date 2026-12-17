-- Run once in phpMyAdmin. Each decision or follow-up adds an immutable history row.
CREATE TABLE IF NOT EXISTS task_final_outcomes (
 id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
 task_id INT NOT NULL,
 outcome ENUM('success','failed') NOT NULL,
 reason VARCHAR(80) NULL,
 final_comment VARCHAR(2000) NOT NULL,
 actor_id INT NOT NULL,
 actor_role VARCHAR(30) NOT NULL,
 recorded_utc DATETIME NOT NULL,
 INDEX latest_outcome (task_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
