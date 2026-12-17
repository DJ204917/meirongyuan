-- 在线订单在付款成功前预留会员资产；成功后再正式扣减。
ALTER TABLE `order`
    ADD COLUMN card_id BIGINT UNSIGNED NULL AFTER requested_pay_type,
    ADD COLUMN card_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER discount_amount,
    ADD COLUMN wechat_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER card_amount,
    ADD KEY idx_order_card (card_id),
    ADD CONSTRAINT fk_order_card FOREIGN KEY (card_id) REFERENCES member_card (id);

UPDATE `order` SET wechat_amount = pay_amount WHERE requested_pay_type = 1 AND wechat_amount = 0.00;

CREATE TABLE IF NOT EXISTS order_asset_hold (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    member_id BIGINT UNSIGNED NOT NULL,
    store_id INT UNSIGNED NOT NULL,
    card_id BIGINT UNSIGNED NULL,
    points INT UNSIGNED NOT NULL DEFAULT 0,
    principal_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    gift_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    status TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 预留，1 已扣减，2 已释放',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_asset_hold_order (order_id),
    KEY idx_asset_hold_member (member_id,status),
    KEY idx_asset_hold_card (card_id,status),
    CONSTRAINT fk_asset_hold_order FOREIGN KEY (order_id) REFERENCES `order` (id),
    CONSTRAINT fk_asset_hold_member FOREIGN KEY (member_id) REFERENCES member (id),
    CONSTRAINT fk_asset_hold_store FOREIGN KEY (store_id) REFERENCES sys_store (id),
    CONSTRAINT fk_asset_hold_card FOREIGN KEY (card_id) REFERENCES member_card (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='在线订单的积分与储值余额预留';

CREATE TABLE IF NOT EXISTS card_recharge (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    recharge_no VARCHAR(32) COLLATE utf8mb4_bin NOT NULL,
    request_id VARCHAR(64) COLLATE utf8mb4_bin NOT NULL,
    member_id BIGINT UNSIGNED NOT NULL,
    card_id BIGINT UNSIGNED NOT NULL,
    store_id INT UNSIGNED NULL,
    amount DECIMAL(10,2) NOT NULL,
    is_simulated TINYINT UNSIGNED NOT NULL DEFAULT 1,
    status TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '0 处理中，1 成功，2 失败',
    operator_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_card_recharge_no (recharge_no),
    UNIQUE KEY uk_card_recharge_request (member_id,request_id),
    KEY idx_card_recharge_store_time (store_id,created_at),
    CONSTRAINT fk_card_recharge_member FOREIGN KEY (member_id) REFERENCES member (id),
    CONSTRAINT fk_card_recharge_card FOREIGN KEY (card_id) REFERENCES member_card (id),
    CONSTRAINT fk_card_recharge_store FOREIGN KEY (store_id) REFERENCES sys_store (id),
    CONSTRAINT fk_card_recharge_operator FOREIGN KEY (operator_id) REFERENCES sys_user (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='模拟充值流水，与实际收款分开';
