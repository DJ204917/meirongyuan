ALTER TABLE card_purchase ADD COLUMN pay_type TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '支付方式 1微信 3储值卡 5储值卡+微信' AFTER amount;
