-- Face scans retain consent and model results, while the original image is temporary.
SET @face_consent_version_exists = (
    SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'face_scan' AND column_name = 'consent_version'
);
SET @face_consent_version_sql = IF(@face_consent_version_exists = 0,
    'ALTER TABLE face_scan ADD COLUMN consent_version VARCHAR(32) NULL AFTER image_deleted_at', 'DO 0');
PREPARE face_consent_version_stmt FROM @face_consent_version_sql;
EXECUTE face_consent_version_stmt;
DEALLOCATE PREPARE face_consent_version_stmt;

SET @face_consented_at_exists = (
    SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'face_scan' AND column_name = 'consented_at'
);
SET @face_consented_at_sql = IF(@face_consented_at_exists = 0,
    'ALTER TABLE face_scan ADD COLUMN consented_at DATETIME NULL AFTER consent_version', 'DO 0');
PREPARE face_consented_at_stmt FROM @face_consented_at_sql;
EXECUTE face_consented_at_stmt;
DEALLOCATE PREPARE face_consented_at_stmt;

SET @pay_simulated_exists = (
    SELECT COUNT(*) FROM information_schema.columns
    WHERE table_schema = DATABASE() AND table_name = 'pay_log' AND column_name = 'is_simulated'
);
SET @pay_simulated_sql = IF(@pay_simulated_exists = 0,
    'ALTER TABLE pay_log ADD COLUMN is_simulated TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER status', 'DO 0');
PREPARE pay_simulated_stmt FROM @pay_simulated_sql;
EXECUTE pay_simulated_stmt;
DEALLOCATE PREPARE pay_simulated_stmt;
