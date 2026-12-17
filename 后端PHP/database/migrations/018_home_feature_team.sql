-- 首页推荐位与门店团队种子：仅空缺时写入，不覆盖已有配置。
INSERT INTO sys_config (store_id, config_key, config_value)
SELECT 1, 'home_feature', JSON_ARRAY(
    JSON_OBJECT('product_id', 6, 'image', ''),
    JSON_OBJECT('product_id', 9, 'image', ''),
    JSON_OBJECT('product_id', 42, 'image', ''),
    JSON_OBJECT('product_id', 46, 'image', ''))
ON DUPLICATE KEY UPDATE id = id;
INSERT INTO sys_config (store_id, config_key, config_value)
SELECT 2, 'home_feature', JSON_ARRAY(
    JSON_OBJECT('product_id', 7, 'image', ''),
    JSON_OBJECT('product_id', 38, 'image', ''),
    JSON_OBJECT('product_id', 43, 'image', ''),
    JSON_OBJECT('product_id', 47, 'image', ''))
ON DUPLICATE KEY UPDATE id = id;
INSERT INTO sys_config (store_id, config_key, config_value)
SELECT 1, 'home_team', JSON_ARRAY(
    JSON_OBJECT('user_id', 38, 'intro', '', 'image', ''),
    JSON_OBJECT('user_id', 165, 'intro', '', 'image', ''),
    JSON_OBJECT('user_id', 164, 'intro', '', 'image', ''),
    JSON_OBJECT())
ON DUPLICATE KEY UPDATE id = id;
INSERT INTO sys_config (store_id, config_key, config_value)
SELECT 2, 'home_team', JSON_ARRAY(
    JSON_OBJECT('user_id', 67, 'intro', '', 'image', ''),
    JSON_OBJECT(), JSON_OBJECT(), JSON_OBJECT())
ON DUPLICATE KEY UPDATE id = id;