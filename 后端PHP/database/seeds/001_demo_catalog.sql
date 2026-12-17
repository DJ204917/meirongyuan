-- 用业务编码查询主键，重复导入不覆盖已经编辑过的配置。
INSERT INTO sys_store (store_code, name, sort) VALUES
    ('YUECHI', '岳池旗舰店', 10), ('CHENGNAN', '城南店', 20)
ON DUPLICATE KEY UPDATE store_code = VALUES(store_code);

INSERT INTO sys_config (store_id, config_key, config_value, description) VALUES
    (0, 'brand_name', JSON_QUOTE('糖块美学'), '品牌名称'),
    (0, 'home_banner', JSON_OBJECT('title', '七年，只做一件事', 'subtitle', '面部护理与身体护理', 'image', NULL), '正式图片由门店配置'),
    (0, 'show_duration', 'true', '顾客端全局显示时长'),
    (0, 'point_mall_enabled', 'false', '全局积分商城默认开关'),
    (0, 'gift_first', 'true', '储值默认先扣赠送金额')
ON DUPLICATE KEY UPDATE config_key = VALUES(config_key);

INSERT INTO category (category_code, top, name, description, sort) VALUES
    ('face', 1, '面部护理', '基础保养与问题肌调理', 10),
    ('body', 2, '身体护理', '基础手法与仪器护理', 20)
ON DUPLICATE KEY UPDATE category_code = VALUES(category_code);

INSERT INTO category (category_code, parent_id, top, name, sort)
SELECT source.code, c.id, c.top, source.name, source.sort
FROM category c JOIN (
    SELECT 'face' AS parent_code, 'face-basic' AS code, '基础护理' AS name, 10 AS sort
    UNION ALL SELECT 'face', 'face-care', '问题肌调理', 20
    UNION ALL SELECT 'body', 'body-basic', '基础护理', 10
    UNION ALL SELECT 'body', 'body-care', '特色护理', 20
) source ON source.parent_code = c.category_code
ON DUPLICATE KEY UPDATE category_code = VALUES(category_code);

INSERT INTO project (project_code, category_id, top, name, intro, step_count, duration_total, cycle_days, need_scan, price_from, sort)
SELECT 'face-basic', c.id, c.top, '面部基础护理', '清洁到面膜，共七道护理工序。', 7, 62, 10, 1, 233.00, 10
FROM category c WHERE c.category_code = 'face-basic'
ON DUPLICATE KEY UPDATE project_code = VALUES(project_code);

INSERT INTO project_step (project_id, step_no, name, show_duration, sort)
SELECT p.id, source.step_no, source.name, 1, source.step_no
FROM project p CROSS JOIN (
    SELECT 1 AS step_no, '清洁' AS name
    UNION ALL SELECT 2, '按摩'
    UNION ALL SELECT 3, '深层清洁'
    UNION ALL SELECT 4, '精华导入'
    UNION ALL SELECT 5, '仪器'
    UNION ALL SELECT 6, '抗衰'
    UNION ALL SELECT 7, '面膜'
) source WHERE p.project_code = 'face-basic'
ON DUPLICATE KEY UPDATE step_no = VALUES(step_no);

INSERT INTO product (product_code, name, unit_price, duration_min, skin_types) VALUES
    ('face-clean-gentle', '氨基酸温和洁面', 3.00, 2, 'dry,mixed'),
    ('face-clean-oily', '净透控油洁面', 3.00, 2, 'oily,mixed'),
    ('face-clean-herbal', '草本舒缓洁面', 5.00, 2, 'dry'),
    ('face-massage-botanical', '植萃舒缓按摩膏', 6.00, 8, NULL),
    ('face-deep-clean-mild', '温和导出液', 12.00, 6, NULL),
    ('face-serum-hyaluronic', '小分子玻尿酸', 38.00, 8, 'dry,mixed'),
    ('face-device-bubble', '小气泡深层清洁仪', 88.00, 15, NULL),
    ('face-firm-peptide', '多肽紧致精华', 58.00, 8, NULL),
    ('face-mask-soothing', '舒缓修护面膜', 28.00, 15, 'dry,mixed')
ON DUPLICATE KEY UPDATE product_code = VALUES(product_code);

INSERT INTO step_product (step_id, project_id, product_id, is_default, sort)
SELECT s.id, s.project_id, product.id, source.is_default, source.sort
FROM (
    SELECT 1 AS step_no, 'face-clean-gentle' AS code, 1 AS is_default, 10 AS sort
    UNION ALL SELECT 1, 'face-clean-oily', 0, 20
    UNION ALL SELECT 1, 'face-clean-herbal', 0, 30
    UNION ALL SELECT 2, 'face-massage-botanical', 1, 10
    UNION ALL SELECT 3, 'face-deep-clean-mild', 1, 10
    UNION ALL SELECT 4, 'face-serum-hyaluronic', 1, 10
    UNION ALL SELECT 5, 'face-device-bubble', 1, 10
    UNION ALL SELECT 6, 'face-firm-peptide', 1, 10
    UNION ALL SELECT 7, 'face-mask-soothing', 1, 10
) source
JOIN project p ON p.project_code = 'face-basic'
JOIN project_step s ON s.project_id = p.id AND s.step_no = source.step_no
JOIN product ON product.product_code = source.code
ON DUPLICATE KEY UPDATE sort = step_product.sort;

INSERT INTO script_template (tpl_type, match_key, title, content) VALUES
    (1, 'default', '肤质参考', '建议保持温和清洁，并结合当日肤感选择护理。'),
    (2, 'default', '皮肤状态参考', '可留意干燥或油脂变化。如有疑问可与护理师沟通。'),
    (3, 'default', '护理建议', '选择温和的清洁与保湿产品。'),
    (4, 'default', '作息建议', '保持规律作息，并按个人情况调整护理。')
ON DUPLICATE KEY UPDATE tpl_type = VALUES(tpl_type);
