CREATE TABLE IF NOT EXISTS task_alert_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    task_id INT NOT NULL,
    assignment_id INT NOT NULL,
    kind ENUM('assigned','starting','overdue') NOT NULL,
    event_key CHAR(64) NOT NULL UNIQUE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NULL,
    read_at DATETIME NULL,
    delivered_at DATETIME NULL,
    delivery_claim_at DATETIME NULL,
    INDEX task_alert_user_read (user_id, read_at, id),
    INDEX task_alert_push (delivered_at, delivery_claim_at, id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS task_alert_push_subscriptions (
    user_id INT NOT NULL PRIMARY KEY,
    endpoint VARCHAR(2048) NOT NULL,
    public_key VARCHAR(120) NOT NULL,
    authentication_secret VARCHAR(32) NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS admin_day_end_deliveries (
    report_date DATE NOT NULL PRIMARY KEY,
    report_json LONGTEXT NOT NULL,
    sent_at DATETIME NULL,
    claim_at DATETIME NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS task_type_feedback_templates (
    task_type_id INT NOT NULL PRIMARY KEY,
    template_key VARCHAR(80) NOT NULL
) ENGINE=InnoDB;
