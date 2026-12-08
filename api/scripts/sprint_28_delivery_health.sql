CREATE TABLE IF NOT EXISTS crm_delivery_health (
    job VARCHAR(32) PRIMARY KEY,
    run_id CHAR(32) NOT NULL,
    started_at DATETIME NOT NULL,
    finished_at DATETIME NULL,
    status VARCHAR(32) NOT NULL,
    expired_count INT UNSIGNED NOT NULL DEFAULT 0,
    last_expired_at DATETIME NULL
) ENGINE=InnoDB;
