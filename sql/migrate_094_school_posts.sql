-- One post is a message, a date, or both. Dates and messages share a row, so
-- the school never writes the same thing twice: school_calendar now also holds
-- kind 'message', which has no date, and `notes` is the text parents read.
DROP PROCEDURE IF EXISTS pr_lg_school_posts;
DELIMITER //
CREATE PROCEDURE pr_lg_school_posts()
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = 'school_calendar' AND column_name = 'updated_at'
    ) THEN
        ALTER TABLE school_calendar
            MODIFY kind ENUM('holiday','event','meeting','message') NOT NULL DEFAULT 'message',
            MODIFY starts_on DATE NULL,
            MODIFY ends_on DATE NULL,
            MODIFY notes TEXT NOT NULL,
            ADD COLUMN updated_at DATETIME NULL,
            ADD KEY idx_school_calendar_created (created_at);
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = 'parent_page_links' AND column_name = 'sent_at'
    ) THEN
        ALTER TABLE parent_page_links ADD COLUMN sent_at DATETIME NULL AFTER revoked_at;
    END IF;
END //
DELIMITER ;
CALL pr_lg_school_posts();
DROP PROCEDURE pr_lg_school_posts;

-- Which families have seen a post.
CREATE TABLE IF NOT EXISTS school_post_seen (
    post_id INT UNSIGNED NOT NULL,
    link_id INT UNSIGNED NOT NULL,
    seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (post_id, link_id),
    CONSTRAINT fk_post_seen_post FOREIGN KEY (post_id) REFERENCES school_calendar (id) ON DELETE CASCADE,
    CONSTRAINT fk_post_seen_link FOREIGN KEY (link_id) REFERENCES parent_page_links (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
