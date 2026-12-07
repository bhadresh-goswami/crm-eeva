-- Select the intended database in phpMyAdmin, back it up, and import this
-- entire file. Use 'check' to verify state or 'rollback' to restore old titles.
SET @crm_eeva_title_mode = 'apply';

DELIMITER $$
CREATE PROCEDURE crm_eeva_sprint_24_1_task_type_titles(IN migration_mode VARCHAR(16))
SQL SECURITY INVOKER
BEGIN
    DECLARE old_count INT DEFAULT 0;
    DECLARE new_count INT DEFAULT 0;
    DECLARE changed_count INT DEFAULT 0;
    DECLARE max_name_length INT DEFAULT 0;
    DECLARE failure_message TEXT;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION
    BEGIN
        GET DIAGNOSTICS CONDITION 1 failure_message = MESSAGE_TEXT;
        ROLLBACK;
        DROP TEMPORARY TABLE IF EXISTS crm_eeva_title_map_24_1;
        SELECT 'ERROR' AS result, failure_message AS detail, 0 AS committed_title_changes;
    END;

    IF migration_mode IS NULL OR migration_mode NOT IN ('apply', 'check', 'rollback') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Use apply, check, or rollback.';
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'task_types' AND ENGINE = 'InnoDB'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Select the CRM database with an InnoDB task_types table.';
    END IF;

    SELECT COALESCE(MAX(CHARACTER_MAXIMUM_LENGTH), 0) INTO max_name_length
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'task_types' AND COLUMN_NAME = 'name';

    CREATE TEMPORARY TABLE crm_eeva_title_map_24_1 (
        id INT PRIMARY KEY,
        old_name VARCHAR(100) NOT NULL,
        new_name VARCHAR(100) NOT NULL
    );
    INSERT INTO crm_eeva_title_map_24_1 VALUES
        (1, 'Interview Support - Google Doc', 'Normal Training Support Session'),
        (2, 'Otter Support', 'O Training Support Session'),
        (3, 'JDC', 'Job Description Understanding Session'),
        (4, 'RUC', 'Resume Understanding Session'),
        (5, 'Resume + RUC', 'ATS resume Content and Resume Understanding Session'),
        (6, 'TAC', 'Technical Assessment Understanding Session'),
        (8, 'Mock', 'Mock Interview Session');

    IF EXISTS (
        SELECT 1 FROM crm_eeva_title_map_24_1
        WHERE GREATEST(CHAR_LENGTH(old_name), CHAR_LENGTH(new_name)) > max_name_length
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A title exceeds the capacity of task_types.name.';
    END IF;

    SET TRANSACTION ISOLATION LEVEL SERIALIZABLE;
    START TRANSACTION;
    SELECT COALESCE(SUM(BINARY t.name = BINARY m.old_name), 0),
           COALESCE(SUM(BINARY t.name = BINARY m.new_name), 0)
        INTO old_count, new_count
    FROM task_types t
    JOIN crm_eeva_title_map_24_1 m ON t.id = m.id
    FOR UPDATE;

    IF old_count <> 7 AND new_count <> 7 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Expected seven original titles or seven new titles. Found missing or mixed values.';
    END IF;

    IF (migration_mode = 'apply' AND old_count = 7)
       OR (migration_mode = 'rollback' AND new_count = 7) THEN
        IF EXISTS (
            SELECT 1 FROM information_schema.TRIGGERS
            WHERE EVENT_OBJECT_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = 'task_types'
              AND EVENT_MANIPULATION = 'UPDATE'
        ) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Review UPDATE triggers on task_types before proceeding.';
        END IF;

        IF EXISTS (
            SELECT 1 FROM task_types t
            JOIN crm_eeva_title_map_24_1 m ON t.id <> m.id
            WHERE LOWER(TRIM(t.name)) = LOWER(IF(migration_mode = 'apply', m.new_name, m.old_name))
        ) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A target title is already in use by another ID.';
        END IF;

        UPDATE task_types t
        JOIN crm_eeva_title_map_24_1 m ON t.id = m.id
        SET t.name = IF(migration_mode = 'apply', m.new_name, m.old_name)
        WHERE BINARY t.name = BINARY IF(migration_mode = 'apply', m.old_name, m.new_name);

        SET changed_count = ROW_COUNT();
        IF changed_count <> 7 OR EXISTS (
            SELECT 1 FROM task_types t
            JOIN crm_eeva_title_map_24_1 m ON t.id = m.id
            WHERE BINARY t.name <> BINARY IF(migration_mode = 'apply', m.new_name, m.old_name)
        ) THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Title verification failed. The update was rolled back.';
        END IF;
    END IF;

    COMMIT;
    SELECT 'OK' AS result, migration_mode AS mode, changed_count AS committed_title_changes,
           IF(changed_count = 0, IF(old_count = 7, 'original titles', 'new titles'),
              IF(migration_mode = 'apply', 'new titles', 'original titles')) AS title_state;
    SELECT t.id, t.name, t.status
    FROM task_types t
    JOIN crm_eeva_title_map_24_1 m ON t.id = m.id
    ORDER BY t.id;
    DROP TEMPORARY TABLE crm_eeva_title_map_24_1;
END$$
DELIMITER ;

CALL crm_eeva_sprint_24_1_task_type_titles(@crm_eeva_title_mode);
DROP PROCEDURE crm_eeva_sprint_24_1_task_type_titles;
