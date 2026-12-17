-- 面诊预约：会员按最近报告 +3 个月预约复查，单条有效，可取消，新报告自动完成。
CREATE TABLE IF NOT EXISTS scan_appointment (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    member_id BIGINT UNSIGNED NOT NULL,
    store_id INT UNSIGNED NOT NULL,
    due_date DATE NOT NULL,
    status TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT '1 已预约 2 已取消 3 已完成',
    request_id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_appointment_request (member_id, request_id),
    KEY idx_appointment_member_status (member_id, status),
    CONSTRAINT fk_appointment_member FOREIGN KEY (member_id) REFERENCES member (id),
    CONSTRAINT fk_appointment_store FOREIGN KEY (store_id) REFERENCES sys_store (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;