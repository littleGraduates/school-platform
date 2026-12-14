-- Source snapshots only. No invoice, payment or enrolment changes.
CREATE TABLE IF NOT EXISTS fee_cofee_runs (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    branch_key CHAR(64) NOT NULL,
    fy_start DATE NOT NULL,
    as_of DATE NOT NULL,
    digest CHAR(64) NOT NULL,
    actor_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    summary TEXT NOT NULL,
    snapshot MEDIUMTEXT NOT NULL,
    UNIQUE(branch_key,fy_start,as_of,digest),
    INDEX latest_cofee(branch_key,fy_start,id),
    FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
