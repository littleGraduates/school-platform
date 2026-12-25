-- One work queue for facilities reports and suggestions. Only the current
-- assignee, reporter and admins can read a report or its attachments.
CREATE TABLE IF NOT EXISTS maintenance_reports (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    branch_id INT UNSIGNED NOT NULL,
    reporter_id INT UNSIGNED NULL,
    assignee_id INT UNSIGNED NULL,
    category VARCHAR(24) NOT NULL,
    area VARCHAR(120) NOT NULL,
    summary VARCHAR(140) NOT NULL,
    description TEXT NOT NULL,
    priority ENUM('routine','soon','urgent') NOT NULL DEFAULT 'routine',
    status ENUM('new','working','waiting','review','closed') NOT NULL DEFAULT 'new',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    due_on DATE NOT NULL,
    closed_at DATETIME NULL,
    photo VARCHAR(64) NULL,
    voice VARCHAR(64) NULL,
    legacy_id INT UNSIGNED NULL UNIQUE,
    request_key CHAR(32) NULL UNIQUE,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    INDEX md_status (status, due_on, created_at),
    INDEX md_branch (branch_id, status),
    INDEX md_person (assignee_id, status),
    INDEX md_reporter (reporter_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS maintenance_events (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    report_id INT UNSIGNED NOT NULL,
    actor_id INT UNSIGNED NOT NULL,
    action_label VARCHAR(512) NOT NULL,
    note TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX md_history (report_id, id),
    FOREIGN KEY (report_id) REFERENCES maintenance_reports(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Snapshot only old maintenance records. A rerun never resets a later assignment
-- or reopens a completed request. Keep photos and originals under logbook ACLs.
INSERT INTO maintenance_reports
(branch_id, reporter_id, category, area, summary, description, status, created_at, updated_at, due_on, closed_at, legacy_id)
SELECT 1, logged_by, 'other', LEFT(COALESCE(NULLIF(TRIM(place),''),'School'),120),
       LEFT(COALESCE(NULLIF(TRIM(title),''),NULLIF(TRIM(issue),''),NULLIF(TRIM(details),''),'Maintenance request'),140),
       LEFT(CONCAT_WS(CHAR(10),issue,details),4000),
       CASE progress WHEN 'Resolved' THEN 'closed' WHEN 'In progress' THEN 'working' ELSE 'new' END,
       occurred_at, updated_at, DATE_ADD(DATE(occurred_at), INTERVAL 7 DAY),
       IF(progress='Resolved',GREATEST(updated_at,occurred_at),NULL), id
FROM (
    SELECT l.*,
        IF(JSON_VALID(meta_json), JSON_UNQUOTE(JSON_EXTRACT(meta_json,'$.area')), NULL) AS place,
        IF(JSON_VALID(meta_json), JSON_UNQUOTE(JSON_EXTRACT(meta_json,'$.issue')), NULL) AS issue,
        IF(JSON_VALID(meta_json), JSON_UNQUOTE(JSON_EXTRACT(meta_json,'$.status')), NULL) AS progress
    FROM logbook_entries l WHERE log_type='maintenance'
) old_logs
WHERE NOT EXISTS (SELECT 1 FROM maintenance_reports r WHERE r.legacy_id=old_logs.id);
