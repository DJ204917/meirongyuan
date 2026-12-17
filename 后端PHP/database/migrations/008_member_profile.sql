-- 仅保存顾客自定义的资料。默认 ID 从本人已绑定的加密手机号读取。
CREATE TABLE IF NOT EXISTS member_profile (
    member_id BIGINT UNSIGNED NOT NULL,
    display_id VARCHAR(20) NULL,
    avatar MEDIUMBLOB NULL COMMENT '压缩后的 JPEG 头像',
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (member_id),
    UNIQUE KEY uk_profile_display_id (display_id),
    CONSTRAINT fk_profile_member FOREIGN KEY (member_id) REFERENCES member (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='顾客个人展示资料';
