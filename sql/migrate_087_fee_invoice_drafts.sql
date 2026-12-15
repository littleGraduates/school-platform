-- Future drafts are separate from issued invoices and payment totals.
CREATE TABLE IF NOT EXISTS fee_invoice_drafts (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id INT UNSIGNED NOT NULL,
    item_key VARCHAR(60) NOT NULL,
    bill_on DATE NOT NULL,
    snapshot TEXT NOT NULL,
    created_by INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    cancelled_by INT UNSIGNED NULL,
    cancelled_at DATETIME NULL,
    open_slot TINYINT NULL DEFAULT 1,
    UNIQUE(student_id,item_key,open_slot),
    INDEX draft_calendar(open_slot,bill_on),
    FOREIGN KEY(student_id) REFERENCES students(id),
    FOREIGN KEY(created_by) REFERENCES users(id),
    FOREIGN KEY(cancelled_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
