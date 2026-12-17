-- 保留原型的首页标签，已有后台配置时不覆盖。
INSERT INTO sys_config (store_id, config_key, config_value, description) VALUES
    (0, 'home_tags', JSON_ARRAY('专业护肤师 6 人', '问题肌护理案例 1200+'), '首页标签（演示）')
ON DUPLICATE KEY UPDATE config_key = VALUES(config_key);
