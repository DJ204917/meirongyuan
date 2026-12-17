-- 019 到店预约、次卡自助购买与次卡类别（业务规则 §31）
CREATE TABLE IF NOT EXISTS visit_appointment (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    member_id BIGINT UNSIGNED NOT NULL,
    store_id INT UNSIGNED NOT NULL,
    visit_date DATE NOT NULL,
    time_slot TINYINT UNSIGNED NOT NULL COMMENT '1 上午 09:00-12:00，2 下午 12:00-18:00，3 晚间 18:00-21:00',
    note VARCHAR(100) NULL,
    status TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1 已预约，2 已取消，3 已完成',
    request_id VARCHAR(64) COLLATE utf8mb4_bin NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_visit_request (member_id, request_id),
    KEY idx_visit_member_status (member_id, status),
    KEY idx_visit_store_date (store_id, visit_date, status),
    CONSTRAINT fk_visit_member FOREIGN KEY (member_id) REFERENCES member (id),
    CONSTRAINT fk_visit_store FOREIGN KEY (store_id) REFERENCES sys_store (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='顾客到店预约';

CREATE TABLE IF NOT EXISTS card_purchase (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    purchase_no VARCHAR(32) COLLATE utf8mb4_bin NOT NULL,
    request_id VARCHAR(64) COLLATE utf8mb4_bin NOT NULL,
    member_id BIGINT UNSIGNED NOT NULL,
    card_id BIGINT UNSIGNED NOT NULL,
    store_id INT UNSIGNED NULL,
    top TINYINT UNSIGNED NOT NULL COMMENT '1 面部，2 身体',
    times INT UNSIGNED NOT NULL,
    amount DECIMAL(10,2) NOT NULL,
    is_simulated TINYINT NOT NULL DEFAULT 1,
    status TINYINT NOT NULL DEFAULT 1 COMMENT '0 处理中，1 成功，2 失败',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_card_purchase_no (purchase_no),
    UNIQUE KEY uk_card_purchase_request (member_id, request_id),
    KEY idx_card_purchase_store (store_id, created_at),
    CONSTRAINT fk_purchase_member FOREIGN KEY (member_id) REFERENCES member (id),
    CONSTRAINT fk_purchase_card FOREIGN KEY (card_id) REFERENCES member_card (id),
    CONSTRAINT fk_purchase_store FOREIGN KEY (store_id) REFERENCES sys_store (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='次卡自助购买流水，与储值充值分开';

ALTER TABLE member_card ADD COLUMN top TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '1 面部，2 身体，0 通用' AFTER project_id;

ALTER TABLE reminder MODIFY type TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1 护理周期，2 生日，3 次卡余额低，4 到店预约';

ALTER TABLE member_message MODIFY type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'due 护理周期 / birthday 生日 / card 次卡余额 / refund 退款 / visit 到店预约';