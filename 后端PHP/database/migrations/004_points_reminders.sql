-- 积分余额允许为负，以记录退款后已消费的积分。
CREATE TABLE IF NOT EXISTS point_account (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    member_id BIGINT UNSIGNED NOT NULL,
    balance INT NOT NULL DEFAULT 0,
    version INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_point_member (member_id),
    CONSTRAINT fk_point_member FOREIGN KEY (member_id) REFERENCES member (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='会员积分账户';

CREATE TABLE IF NOT EXISTS point_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    account_id BIGINT UNSIGNED NOT NULL,
    store_id INT UNSIGNED NULL,
    change_type TINYINT UNSIGNED NOT NULL COMMENT '1 获得，2 抵扣，3 兑换，4 退款回滚，5 调整',
    points_delta INT NOT NULL,
    balance_after INT NOT NULL,
    ref_type VARCHAR(16) COLLATE utf8mb4_bin NULL,
    ref_id BIGINT UNSIGNED NULL,
    operator_id INT UNSIGNED NULL,
    remark VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_point_log_ref (account_id, change_type, ref_type, ref_id),
    KEY idx_point_log_account (account_id, id),
    KEY idx_point_log_store (store_id, created_at),
    CONSTRAINT fk_point_log_account FOREIGN KEY (account_id) REFERENCES point_account (id),
    CONSTRAINT fk_point_log_store FOREIGN KEY (store_id) REFERENCES sys_store (id),
    CONSTRAINT fk_point_log_operator FOREIGN KEY (operator_id) REFERENCES sys_user (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='积分变更与余额快照';

CREATE TABLE IF NOT EXISTS point_goods (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    store_id INT UNSIGNED NOT NULL,
    name VARCHAR(64) NOT NULL,
    image VARCHAR(255) NULL,
    points_need INT UNSIGNED NOT NULL,
    stock INT UNSIGNED NOT NULL DEFAULT 0,
    version INT UNSIGNED NOT NULL DEFAULT 0,
    sort INT NOT NULL DEFAULT 0,
    status TINYINT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_goods_store (store_id, status, sort),
    CONSTRAINT fk_goods_store FOREIGN KEY (store_id) REFERENCES sys_store (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='门店积分兑换商品';

CREATE TABLE IF NOT EXISTS point_exchange (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    exchange_no VARCHAR(32) COLLATE utf8mb4_bin NOT NULL,
    request_id VARCHAR(64) COLLATE utf8mb4_bin NOT NULL,
    store_id INT UNSIGNED NOT NULL,
    member_id BIGINT UNSIGNED NOT NULL,
    goods_id INT UNSIGNED NOT NULL,
    goods_name VARCHAR(64) NOT NULL,
    points_used INT UNSIGNED NOT NULL,
    redeem_code VARCHAR(24) COLLATE utf8mb4_bin NOT NULL,
    status TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 待领取，1 已领取，2 已取消',
    redeemed_at DATETIME NULL,
    operator_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_exchange_no (exchange_no),
    UNIQUE KEY uk_exchange_request (member_id, request_id),
    UNIQUE KEY uk_redeem_code (redeem_code),
    KEY idx_exchange_member (member_id, created_at),
    KEY idx_exchange_store (store_id, status, created_at),
    CONSTRAINT fk_exchange_store FOREIGN KEY (store_id) REFERENCES sys_store (id),
    CONSTRAINT fk_exchange_member FOREIGN KEY (member_id) REFERENCES member (id),
    CONSTRAINT fk_exchange_goods FOREIGN KEY (goods_id) REFERENCES point_goods (id),
    CONSTRAINT fk_exchange_operator FOREIGN KEY (operator_id) REFERENCES sys_user (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='积分兑换与领取凭证';

CREATE TABLE IF NOT EXISTS reminder (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    store_id INT UNSIGNED NOT NULL,
    member_id BIGINT UNSIGNED NOT NULL,
    type TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1 护理周期，2 生日，3 次卡余额低',
    ref_date DATE NOT NULL,
    content VARCHAR(255) NOT NULL,
    owner_id INT UNSIGNED NULL,
    status TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 待处理，1 已联系，2 已忽略',
    done_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_type_member_date (type, member_id, ref_date),
    KEY idx_reminder_store (store_id, status, ref_date),
    KEY idx_reminder_owner (owner_id, status, ref_date),
    CONSTRAINT fk_reminder_store FOREIGN KEY (store_id) REFERENCES sys_store (id),
    CONSTRAINT fk_reminder_member FOREIGN KEY (member_id) REFERENCES member (id),
    CONSTRAINT fk_reminder_owner FOREIGN KEY (owner_id) REFERENCES sys_user (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='待跟进事项';
