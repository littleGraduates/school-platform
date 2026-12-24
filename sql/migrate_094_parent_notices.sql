-- Notices the school writes for parents, and which families have seen them.
CREATE TABLE IF NOT EXISTS parent_notices (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    title      VARCHAR(120) NOT NULL,
    body       TEXT NOT NULL,
    grade      VARCHAR(50) NULL,                      -- NULL = the whole school
    created_by_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_parent_notices_created (created_at),
    CONSTRAINT fk_parent_notice_user FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS parent_notice_seen (
    notice_id INT UNSIGNED NOT NULL,
    link_id   INT UNSIGNED NOT NULL,
    seen_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (notice_id, link_id),
    CONSTRAINT fk_notice_seen_notice FOREIGN KEY (notice_id) REFERENCES parent_notices (id) ON DELETE CASCADE,
    CONSTRAINT fk_notice_seen_link FOREIGN KEY (link_id) REFERENCES parent_page_links (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
