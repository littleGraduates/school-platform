-- Reporting annotations only. A family link never confers account access.
CREATE TABLE IF NOT EXISTS fee_family_events (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    branch_key CHAR(64) NOT NULL,
    prior_id INT UNSIGNED NOT NULL,
    actor_id INT UNSIGNED NOT NULL,
    kind VARCHAR(20) NOT NULL,
    payload TEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(branch_key,prior_id),
    FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
