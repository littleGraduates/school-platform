-- A snapshot of the replaced pointer, never the photo itself. A response
-- must not rewrite a later manual profile edit, even after a deployment retry.
CREATE TABLE IF NOT EXISTS id_card_photo_imports (
    response_id INT UNSIGNED NOT NULL PRIMARY KEY,
    submitted_at DATETIME NOT NULL,
    kind VARCHAR(12) NOT NULL,
    subject_id INT UNSIGNED NOT NULL,
    previous_photo VARCHAR(255) NULL,
    stored_photo VARCHAR(255) NOT NULL,
    staff_document_id INT UNSIGNED NULL,
    actor_id INT UNSIGNED NULL,
    imported_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_id_card_import_subject (kind, subject_id, submitted_at, response_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
