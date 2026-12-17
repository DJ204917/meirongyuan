-- MySQL 5.7: allow a restart after individual ALTER TABLE statements have committed.
-- Existing records remain shared (store_id=0).
SET @store_ddl = IF(EXISTS(SELECT 1 FROM information_schema.columns
    WHERE table_schema=DATABASE() AND table_name='category' AND column_name='store_id'),
    'DO 0', 'ALTER TABLE category ADD COLUMN store_id INT UNSIGNED NOT NULL DEFAULT 0, ADD INDEX idx_category_store (store_id)');
PREPARE store_change FROM @store_ddl;
EXECUTE store_change;
DEALLOCATE PREPARE store_change;
SET @store_ddl = IF(EXISTS(SELECT 1 FROM information_schema.columns
    WHERE table_schema=DATABASE() AND table_name='project' AND column_name='store_id'),
    'DO 0', 'ALTER TABLE project ADD COLUMN store_id INT UNSIGNED NOT NULL DEFAULT 0, ADD INDEX idx_project_store (store_id)');
PREPARE store_change FROM @store_ddl;
EXECUTE store_change;
DEALLOCATE PREPARE store_change;
SET @store_ddl = IF(EXISTS(SELECT 1 FROM information_schema.columns
    WHERE table_schema=DATABASE() AND table_name='project_step' AND column_name='store_id'),
    'DO 0', 'ALTER TABLE project_step ADD COLUMN store_id INT UNSIGNED NOT NULL DEFAULT 0, DROP INDEX uk_project_step, ADD UNIQUE KEY uk_project_step (project_id,store_id,step_no)');
PREPARE store_change FROM @store_ddl;
EXECUTE store_change;
DEALLOCATE PREPARE store_change;
SET @store_ddl = IF(EXISTS(SELECT 1 FROM information_schema.columns
    WHERE table_schema=DATABASE() AND table_name='product' AND column_name='store_id'),
    'DO 0', 'ALTER TABLE product ADD COLUMN store_id INT UNSIGNED NOT NULL DEFAULT 0, ADD INDEX idx_product_store (store_id)');
PREPARE store_change FROM @store_ddl;
EXECUTE store_change;
DEALLOCATE PREPARE store_change;
SET @store_ddl = IF(EXISTS(SELECT 1 FROM information_schema.columns
    WHERE table_schema=DATABASE() AND table_name='step_product' AND column_name='store_id'),
    'DO 0', 'ALTER TABLE step_product ADD COLUMN store_id INT UNSIGNED NOT NULL DEFAULT 0, ADD INDEX idx_option_store (store_id), DROP INDEX uk_step_product, ADD UNIQUE KEY uk_step_product (step_id,product_id,store_id)');
PREPARE store_change FROM @store_ddl;
EXECUTE store_change;
DEALLOCATE PREPARE store_change;
SET @store_ddl = IF(EXISTS(SELECT 1 FROM information_schema.columns
    WHERE table_schema=DATABASE() AND table_name='recommend_rule' AND column_name='store_id'),
    'DO 0', 'ALTER TABLE recommend_rule ADD COLUMN store_id INT UNSIGNED NOT NULL DEFAULT 0, DROP INDEX uk_rule_match, ADD UNIQUE KEY uk_rule_match (step_id,product_id,store_id,rule_type,match_key)');
PREPARE store_change FROM @store_ddl;
EXECUTE store_change;
DEALLOCATE PREPARE store_change;
SET @store_ddl = IF(EXISTS(SELECT 1 FROM information_schema.columns
    WHERE table_schema=DATABASE() AND table_name='script_template' AND column_name='store_id'),
    'DO 0', 'ALTER TABLE script_template ADD COLUMN store_id INT UNSIGNED NOT NULL DEFAULT 0, DROP INDEX uk_type_key, ADD UNIQUE KEY uk_type_key (store_id,tpl_type,match_key)');
PREPARE store_change FROM @store_ddl;
EXECUTE store_change;
DEALLOCATE PREPARE store_change;
SET @store_ddl = IF(EXISTS(SELECT 1 FROM information_schema.columns
    WHERE table_schema=DATABASE() AND table_name='reminder' AND column_name='result_note'),
    'DO 0', 'ALTER TABLE reminder ADD COLUMN result_note VARCHAR(255) NULL');
PREPARE store_change FROM @store_ddl;
EXECUTE store_change;
DEALLOCATE PREPARE store_change;
