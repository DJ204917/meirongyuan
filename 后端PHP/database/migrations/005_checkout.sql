-- 记录顾客选择的支付方式，实际 pay_type 仍在收款确认时写入。
ALTER TABLE `order`
    ADD COLUMN requested_pay_type TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER pay_type,
    ADD COLUMN checkout_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER request_id,
    ADD INDEX idx_online_expiry (requested_pay_type,status,created_at,id);

-- 同一微信商户订单复用预支付会话。
ALTER TABLE pay_log ADD COLUMN prepay_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER merchant_trade_no;
