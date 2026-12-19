-- School locations for printed IDs, independent of CoFee integration settings.
CREATE TABLE IF NOT EXISTS id_card_branches (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(32) NOT NULL UNIQUE,
    phone VARCHAR(24) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- The established campus is the default for cards without an explicit assignment.
-- Replaying this migration must preserve edits to the branch name and phone.
INSERT INTO id_card_branches (id, name, phone)
SELECT 1, 'Kaloor, Kochi', '+91 95624 40111'
WHERE NOT EXISTS (SELECT 1 FROM id_card_branches WHERE id = 1);

CREATE TABLE IF NOT EXISTS id_card_branch_assignments (
    person_key VARCHAR(24) NOT NULL PRIMARY KEY,
    branch_id INT UNSIGNED NOT NULL,
    CONSTRAINT fk_card_branch FOREIGN KEY (branch_id) REFERENCES id_card_branches(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
