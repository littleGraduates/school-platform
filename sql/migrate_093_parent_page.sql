-- School calendar, one private page per family, and leave told by a parent.
CREATE TABLE IF NOT EXISTS school_calendar (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    kind         ENUM('holiday','event','meeting') NOT NULL DEFAULT 'event',
    title        VARCHAR(120) NOT NULL,
    starts_on    DATE NOT NULL,
    ends_on      DATE NOT NULL,
    starts_at    TIME NULL,
    grade        VARCHAR(50) NULL,                    -- NULL = the whole school
    notes        VARCHAR(500) NOT NULL DEFAULT '',
    for_parents  TINYINT(1) NOT NULL DEFAULT 1,
    created_by_user_id INT UNSIGNED NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_school_calendar_dates (starts_on, ends_on),
    CONSTRAINT fk_school_calendar_user FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The token is the only key to the page. Turning a link off sets revoked_at.
CREATE TABLE IF NOT EXISTS parent_page_links (
    id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    token          CHAR(64) NOT NULL,
    created_by_user_id INT UNSIGNED NULL,
    created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    revoked_at     DATETIME NULL,
    last_opened_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_parent_page_token (token),
    CONSTRAINT fk_parent_page_user FOREIGN KEY (created_by_user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Which children a link shows. Always chosen by an admin, never worked out
-- from fee families or phone numbers alone.
CREATE TABLE IF NOT EXISTS parent_page_children (
    link_id    INT UNSIGNED NOT NULL,
    student_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (link_id, student_id),
    KEY idx_parent_page_student (student_id),
    CONSTRAINT fk_parent_page_child_link FOREIGN KEY (link_id) REFERENCES parent_page_links (id) ON DELETE CASCADE,
    CONSTRAINT fk_parent_page_child_student FOREIGN KEY (student_id) REFERENCES students (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS child_leave_requests (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    student_id   INT UNSIGNED NOT NULL,
    link_id      INT UNSIGNED NULL,
    starts_on    DATE NOT NULL,
    ends_on      DATE NOT NULL,
    reason       VARCHAR(200) NOT NULL DEFAULT '',
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    cancelled_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_child_leave_dates (starts_on, ends_on),
    KEY idx_child_leave_student (student_id, starts_on),
    CONSTRAINT fk_child_leave_student FOREIGN KEY (student_id) REFERENCES students (id) ON DELETE CASCADE,
    CONSTRAINT fk_child_leave_link FOREIGN KEY (link_id) REFERENCES parent_page_links (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
