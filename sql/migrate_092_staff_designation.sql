-- Printed job title. The account role and teaching assignments are independent.
DROP PROCEDURE IF EXISTS pr_lg_staff_designation;
DELIMITER //
CREATE PROCEDURE pr_lg_staff_designation()
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = DATABASE() AND table_name = 'staff_profiles'
          AND column_name = 'designation'
    ) THEN
        ALTER TABLE staff_profiles ADD COLUMN designation VARCHAR(48) NULL;
    END IF;
END //
DELIMITER ;
CALL pr_lg_staff_designation();
DROP PROCEDURE pr_lg_staff_designation;
