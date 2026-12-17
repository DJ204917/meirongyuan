-- 门店、账号、配置与四层选配目录。
CREATE TABLE IF NOT EXISTS sys_store (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    store_code VARCHAR(24) COLLATE utf8mb4_bin NOT NULL,
    name VARCHAR(64) NOT NULL,
    address VARCHAR(255) NULL,
    phone VARCHAR(32) NULL COMMENT '门店公开联系电话',
    business_hours VARCHAR(128) NULL,
    sort INT NOT NULL DEFAULT 0,
    status TINYINT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_store_code (store_code),
    KEY idx_store_status (status, sort, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='门店';

CREATE TABLE IF NOT EXISTS sys_user (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    store_id INT UNSIGNED NULL COMMENT '员工归属门店，总部账号可为空',
    username VARCHAR(64) NOT NULL,
    password_hash VARCHAR(255) NOT NULL COMMENT 'password_hash 生成的哈希',
    name VARCHAR(32) NOT NULL,
    role VARCHAR(16) COLLATE utf8mb4_bin NOT NULL COMMENT 'boss/manager/front/beautician',
    status TINYINT UNSIGNED NOT NULL DEFAULT 1,
    last_login_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_staff_username (username),
    KEY idx_staff_store (store_id, status),
    CONSTRAINT fk_staff_store FOREIGN KEY (store_id) REFERENCES sys_store (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='员工账号';

CREATE TABLE IF NOT EXISTS sys_user_store (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id INT UNSIGNED NOT NULL,
    store_id INT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_user_store (user_id, store_id),
    KEY idx_scope_store (store_id, user_id),
    CONSTRAINT fk_scope_user FOREIGN KEY (user_id) REFERENCES sys_user (id),
    CONSTRAINT fk_scope_store FOREIGN KEY (store_id) REFERENCES sys_store (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='员工门店授权';

CREATE TABLE IF NOT EXISTS sys_operation_log (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    store_id INT UNSIGNED NULL,
    user_id INT UNSIGNED NULL,
    role VARCHAR(16) NULL,
    action VARCHAR(64) NOT NULL,
    target_type VARCHAR(32) NULL,
    target_id VARCHAR(64) NULL,
    request_id VARCHAR(64) COLLATE utf8mb4_bin NULL,
    ip VARCHAR(45) NULL,
    before_json JSON NULL,
    after_json JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_op_store_time (store_id, created_at),
    KEY idx_op_actor_time (user_id, created_at),
    KEY idx_op_time (created_at),
    KEY idx_op_request (request_id),
    CONSTRAINT fk_op_store FOREIGN KEY (store_id) REFERENCES sys_store (id),
    CONSTRAINT fk_op_user FOREIGN KEY (user_id) REFERENCES sys_user (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='操作审计';

CREATE TABLE IF NOT EXISTS sys_config (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    store_id INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 为全局默认',
    config_key VARCHAR(64) COLLATE utf8mb4_bin NOT NULL,
    config_value JSON NOT NULL,
    description VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_store_config (store_id, config_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='全局与门店配置';

CREATE TABLE IF NOT EXISTS category (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    category_code VARCHAR(32) COLLATE utf8mb4_bin NOT NULL,
    parent_id INT UNSIGNED NULL COMMENT '一级为空，二级引用一级',
    top TINYINT UNSIGNED NOT NULL COMMENT '1 面部，2 身体',
    name VARCHAR(64) NOT NULL,
    cover_img VARCHAR(255) NULL,
    description VARCHAR(255) NULL,
    sort INT NOT NULL DEFAULT 0,
    status TINYINT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_category_code (category_code),
    KEY idx_category_parent (parent_id, status, sort),
    CONSTRAINT fk_category_parent FOREIGN KEY (parent_id) REFERENCES category (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='护理分类';

CREATE TABLE IF NOT EXISTS project (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    project_code VARCHAR(32) COLLATE utf8mb4_bin NOT NULL,
    category_id INT UNSIGNED NOT NULL,
    top TINYINT UNSIGNED NOT NULL DEFAULT 1,
    name VARCHAR(64) NOT NULL,
    cover_img VARCHAR(255) NULL,
    intro TEXT NULL,
    step_count INT UNSIGNED NOT NULL DEFAULT 0,
    duration_total INT UNSIGNED NOT NULL DEFAULT 0,
    cycle_days INT UNSIGNED NOT NULL DEFAULT 0,
    need_scan TINYINT UNSIGNED NOT NULL DEFAULT 0,
    price_from DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    sort INT NOT NULL DEFAULT 0,
    status TINYINT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_project_code (project_code),
    KEY idx_project_category (category_id, status, sort),
    CONSTRAINT fk_project_category FOREIGN KEY (category_id) REFERENCES category (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='服务项目';

CREATE TABLE IF NOT EXISTS project_step (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    project_id INT UNSIGNED NOT NULL,
    step_no INT UNSIGNED NOT NULL,
    name VARCHAR(64) NOT NULL,
    description TEXT NULL,
    show_duration TINYINT UNSIGNED NOT NULL DEFAULT 1,
    sort INT NOT NULL DEFAULT 0,
    status TINYINT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_project_step (project_id, step_no),
    UNIQUE KEY uk_step_project_pair (id, project_id),
    CONSTRAINT fk_step_project FOREIGN KEY (project_id) REFERENCES project (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='护理工序';

CREATE TABLE IF NOT EXISTS product (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    product_code VARCHAR(40) COLLATE utf8mb4_bin NOT NULL,
    name VARCHAR(64) NOT NULL,
    image VARCHAR(255) NULL,
    unit_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    duration_min INT UNSIGNED NOT NULL DEFAULT 0,
    skin_types VARCHAR(32) NULL,
    point_exchange TINYINT UNSIGNED NOT NULL DEFAULT 0,
    points_need INT UNSIGNED NOT NULL DEFAULT 0,
    status TINYINT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_product_code (product_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='护理产品';

CREATE TABLE IF NOT EXISTS step_product (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    step_id INT UNSIGNED NOT NULL,
    project_id INT UNSIGNED NOT NULL,
    product_id INT UNSIGNED NOT NULL,
    price_override DECIMAL(10,2) NULL,
    duration_override INT UNSIGNED NULL,
    is_default TINYINT UNSIGNED NOT NULL DEFAULT 0,
    sort INT NOT NULL DEFAULT 0,
    status TINYINT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_step_product (step_id, product_id),
    KEY idx_step_project_pair (step_id, project_id),
    KEY idx_step_options (step_id, status, sort),
    CONSTRAINT fk_option_step FOREIGN KEY (step_id, project_id) REFERENCES project_step (id, project_id),
    CONSTRAINT fk_option_product FOREIGN KEY (product_id) REFERENCES product (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='工序可选产品与覆盖价格';

CREATE TABLE IF NOT EXISTS recommend_rule (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    step_id INT UNSIGNED NOT NULL,
    product_id INT UNSIGNED NOT NULL,
    rule_type TINYINT UNSIGNED NOT NULL COMMENT '1 肤质，2 问题项',
    match_key VARCHAR(32) COLLATE utf8mb4_bin NOT NULL,
    weight INT NOT NULL DEFAULT 0,
    status TINYINT UNSIGNED NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uk_rule_match (step_id, product_id, rule_type, match_key),
    KEY idx_recommend_lookup (step_id, rule_type, match_key, status, weight),
    CONSTRAINT fk_recommend_option FOREIGN KEY (step_id, product_id) REFERENCES step_product (step_id, product_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='按肤质或问题项推荐工序产品';
