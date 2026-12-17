-- 014 生日优惠券与会员资料字段（业务规则 §17）
CREATE TABLE IF NOT EXISTS member_coupon (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    member_id BIGINT UNSIGNED NOT NULL,
    coupon_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'birthday',
    coupon_year SMALLINT UNSIGNED NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    status TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1 未使用 2 已使用 3 已过期',
    claimed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expire_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    order_id BIGINT UNSIGNED NULL,
    request_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_coupon_member_year (member_id, coupon_type, coupon_year),
    UNIQUE KEY uk_coupon_request (member_id, request_id),
    KEY idx_coupon_member_status (member_id, status),
    CONSTRAINT fk_coupon_member FOREIGN KEY (member_id) REFERENCES member (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

SET @order_coupon_id = IF(EXISTS(SELECT 1 FROM information_schema.columns
    WHERE table_schema=DATABASE() AND table_name='order' AND column_name='coupon_id'),
    'DO 0', 'ALTER TABLE `order` ADD COLUMN coupon_id BIGINT UNSIGNED NULL');
PREPARE order_coupon_id_change FROM @order_coupon_id;
EXECUTE order_coupon_id_change;
DEALLOCATE PREPARE order_coupon_id_change;

SET @order_coupon_amount = IF(EXISTS(SELECT 1 FROM information_schema.columns
    WHERE table_schema=DATABASE() AND table_name='order' AND column_name='coupon_amount'),
    'DO 0', 'ALTER TABLE `order` ADD COLUMN coupon_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00');
PREPARE order_coupon_amount_change FROM @order_coupon_amount;
EXECUTE order_coupon_amount_change;
DEALLOCATE PREPARE order_coupon_amount_change;

UPDATE sys_store SET name = REPLACE(name, '（演示）', '') WHERE name LIKE '%（演示）%';