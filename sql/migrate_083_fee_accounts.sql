-- Opt-in child fee accounts. Existing invoices, payments and rates are untouched.
CREATE TABLE IF NOT EXISTS fee_plans (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(90) NOT NULL,
    rates TEXT NOT NULL,
    created_by INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fee_accounts (
    student_id INT UNSIGNED PRIMARY KEY,
    arrangement TEXT NOT NULL,
    active TINYINT NOT NULL DEFAULT 0,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    CONSTRAINT fk_fa_child FOREIGN KEY(student_id) REFERENCES students(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fee_account_items (
    student_id INT UNSIGNED NOT NULL,
    item_key VARCHAR(60) NOT NULL,
    invoice_id INT UNSIGNED NOT NULL UNIQUE,
    PRIMARY KEY(student_id, item_key),
    CONSTRAINT fk_fai_account FOREIGN KEY(student_id) REFERENCES fee_accounts(student_id),
    CONSTRAINT fk_fai_invoice FOREIGN KEY(invoice_id) REFERENCES fee_invoices(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fee_account_events (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id INT UNSIGNED NOT NULL,
    actor_id INT UNSIGNED NOT NULL,
    event_type VARCHAR(24) NOT NULL,
    description TEXT NOT NULL,
    snapshot MEDIUMTEXT NULL,
    receipt_key CHAR(64) NULL UNIQUE,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX fa_history(student_id, id),
    CONSTRAINT fk_fae_account FOREIGN KEY(student_id) REFERENCES fee_accounts(student_id),
    CONSTRAINT fk_fae_actor FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fee_account_entries (
    payment_id INT UNSIGNED PRIMARY KEY,
    event_id INT UNSIGNED NOT NULL,
    CONSTRAINT fk_fap_payment FOREIGN KEY(payment_id) REFERENCES fee_payments(id) ON DELETE RESTRICT,
    CONSTRAINT fk_fap_event FOREIGN KEY(event_id) REFERENCES fee_account_events(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fee_care_closures (
    closed_on DATE PRIMARY KEY,
    reason VARCHAR(100) NOT NULL,
    actor_id INT UNSIGNED NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
