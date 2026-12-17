-- 020 次卡扣次凭证（业务规则 §33）
ALTER TABLE member_card ADD COLUMN use_code VARCHAR(32) NULL COMMENT '扣次凭证码 KU-，扣次或刷新后替换' AFTER version;

ALTER TABLE member_card ADD COLUMN use_expires_at DATETIME NULL COMMENT '扣次凭证失效时间' AFTER use_code;

ALTER TABLE member_card ADD UNIQUE KEY uk_card_use_code (use_code);