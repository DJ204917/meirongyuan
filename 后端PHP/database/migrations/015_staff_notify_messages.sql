-- 015 员工提醒触达：待跟进发送时间 + 顾客应用内消息（业务规则 §19、ADR 0004 扩充）
ALTER TABLE reminder ADD COLUMN notified_at DATETIME NULL AFTER done_at;

CREATE TABLE IF NOT EXISTS member_message (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    member_id BIGINT UNSIGNED NOT NULL,
    store_id INT UNSIGNED NOT NULL,
    reminder_id BIGINT UNSIGNED NULL,
    type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT 'due 护理周期 / birthday 生日 / card 次卡余额',
    title VARCHAR(64) NOT NULL,
    body VARCHAR(255) NOT NULL,
    read_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_message_member (member_id, read_at, id),
    CONSTRAINT fk_message_member FOREIGN KEY (member_id) REFERENCES member (id),
    CONSTRAINT fk_message_store FOREIGN KEY (store_id) REFERENCES sys_store (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='顾客应用内消息';