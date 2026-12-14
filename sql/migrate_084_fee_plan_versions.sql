-- After 083. The cPanel release imports once. Manual installs can import via Fee settings.
-- No writes to existing child arrangements or financial records.
CREATE TABLE IF NOT EXISTS fee_plan_versions (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    plan_id INT UNSIGNED NOT NULL,
    state ENUM('draft','published','archived') NOT NULL,
    effective DATE NOT NULL,
    programme VARCHAR(70) NOT NULL,
    definition MEDIUMTEXT NOT NULL,
    actor_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    source_key VARCHAR(60) UNIQUE,
    INDEX plan_history(plan_id,id),
    FOREIGN KEY(plan_id) REFERENCES fee_plans(id),
    FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fee_plan_defaults (
    programme VARCHAR(70) NOT NULL,
    effective DATE NOT NULL,
    version_id INT UNSIGNED PRIMARY KEY,
    INDEX programme_history(programme,effective),
    FOREIGN KEY(version_id) REFERENCES fee_plan_versions(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fee_plan_assignments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id INT UNSIGNED NOT NULL,
    version_id INT UNSIGNED NOT NULL,
    effective DATE NOT NULL,
    snapshot MEDIUMTEXT NOT NULL,
    actor_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(student_id,effective),
    FOREIGN KEY(student_id) REFERENCES fee_accounts(student_id),
    FOREIGN KEY(version_id) REFERENCES fee_plan_versions(id),
    FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fee_invoice_adjustments (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    invoice_id INT UNSIGNED NOT NULL,
    event_id INT UNSIGNED NOT NULL,
    delta DECIMAL(12,2) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(invoice_id,event_id),
    FOREIGN KEY(invoice_id) REFERENCES fee_invoices(id),
    FOREIGN KEY(event_id) REFERENCES fee_account_events(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
