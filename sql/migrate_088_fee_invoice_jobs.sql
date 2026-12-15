-- Existing drafts stay manual. Messages are disabled until explicitly selected.
CREATE TABLE IF NOT EXISTS fee_delivery_settings (
    id TINYINT PRIMARY KEY,
    owner_id INT UNSIGNED NULL,
    test_phone VARCHAR(16) NOT NULL DEFAULT '',
    test_email VARCHAR(254) NOT NULL DEFAULT '',
    revision INT UNSIGNED NOT NULL DEFAULT 0,
    heartbeat DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO fee_delivery_settings (id) VALUES (1);

CREATE TABLE IF NOT EXISTS fee_invoice_jobs (
    draft_id INT UNSIGNED PRIMARY KEY,
    approved_by INT UNSIGNED NOT NULL,
    approved_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    state VARCHAR(20) NOT NULL,
    reason VARCHAR(160) NULL,
    revision INT UNSIGNED NOT NULL,
    invoice_id INT UNSIGNED NULL UNIQUE,
    whatsapp VARCHAR(16) NOT NULL DEFAULT 'off',
    email VARCHAR(16) NOT NULL DEFAULT 'off',
    changed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX fee_job_state(state,draft_id),
    FOREIGN KEY (draft_id) REFERENCES fee_invoice_drafts(id),
    FOREIGN KEY (approved_by) REFERENCES users(id),
    FOREIGN KEY (invoice_id) REFERENCES fee_invoices(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
