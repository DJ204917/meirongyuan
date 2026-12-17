-- 开发联调目录来自小程序交互原型。重复导入保留库中已有的值和上架状态。
INSERT INTO project (project_code, category_id, top, name, cover_img, intro, step_count, duration_total, need_scan, price_from, sort)
SELECT source.code, c.id, c.top, source.name, source.image, source.intro, source.steps, source.minutes, source.need_scan, source.price_from, c.sort
FROM category c JOIN (
    SELECT 'face-care' AS code, '面部问题肌调理' AS name, '/assets/photos/face-care.jpg' AS image, '围绕当下的皮肤状态搭配清洁、精华、仪器和舒缓护理。' AS intro, 7 AS steps, 62 AS minutes, 1 AS need_scan, 233.00 AS price_from
    UNION ALL SELECT 'body-basic' AS code, '身体基础护理' AS name, '/assets/photos/body.jpg' AS image, '选择清洁、手法按摩与润肤产品，搭配本次的身体护理。' AS intro, 3 AS steps, 35 AS minutes, 0 AS need_scan, 104.00 AS price_from
    UNION ALL SELECT 'body-care' AS code, '身体特色调理' AS name, '/assets/photos/splash.jpg' AS image, '在基础手法上加入仪器护理，按本次需求选择搭配。' AS intro, 4 AS steps, 50 AS minutes, 0 AS need_scan, 202.00 AS price_from
) source ON source.code = c.category_code
ON DUPLICATE KEY UPDATE project_code = project.project_code;

INSERT INTO project_step (project_id, step_no, name, description, show_duration, sort)
SELECT p.id, source.no, source.name, source.description, source.show_duration, source.no
FROM project p JOIN (
    SELECT 'face-basic' AS code, 1 AS no, '清洁（洗脸）' AS name, '先卸除脸部浮尘和油脂，为后续护理做好准备。' AS description, 1 AS show_duration
    UNION ALL SELECT 'face-basic', 2, '按摩', '用轻柔手法放松面部。', 1
    UNION ALL SELECT 'face-basic', 3, '深层清洁', '依据肤质选择本次使用的清洁产品。', 1
    UNION ALL SELECT 'face-basic', 4, '精华导入', '选择本次使用的保湿或舒缓精华。', 1
    UNION ALL SELECT 'face-basic', 5, '仪器', '选择本次护理搭配的仪器项目。', 1
    UNION ALL SELECT 'face-basic', 6, '抗衰', '可按护理偏好选择面部或眼周产品。', 1
    UNION ALL SELECT 'face-basic', 7, '面膜', '用面膜完成最后一步护理。', 1
    UNION ALL SELECT 'face-care', 1, '清洁（洗脸）', '先卸除脸部浮尘和油脂，为后续护理做好准备。', 1
    UNION ALL SELECT 'face-care', 2, '按摩', '用轻柔手法放松面部。', 1
    UNION ALL SELECT 'face-care', 3, '深层清洁', '依据肤质选择本次使用的清洁产品。', 1
    UNION ALL SELECT 'face-care', 4, '精华导入', '选择本次使用的保湿或舒缓精华。', 1
    UNION ALL SELECT 'face-care', 5, '仪器', '选择本次护理搭配的仪器项目。', 1
    UNION ALL SELECT 'face-care', 6, '抗衰', '可按护理偏好选择面部或眼周产品。', 1
    UNION ALL SELECT 'face-care', 7, '面膜', '用面膜完成最后一步护理。', 1
    UNION ALL SELECT 'body-basic', 1, '身体清洁', '选择适合本次护理的清洁产品。', 1
    UNION ALL SELECT 'body-basic', 2, '手法按摩', '选择本次按摩搭配的产品。', 1
    UNION ALL SELECT 'body-basic', 3, '润肤', '用身体乳完成收尾护理。', 1
    UNION ALL SELECT 'body-care', 1, '身体清洁', '选择适合本次护理的清洁产品。', 1
    UNION ALL SELECT 'body-care', 2, '手法按摩', '选择本次按摩搭配的产品。', 1
    UNION ALL SELECT 'body-care', 3, '仪器', '按本次护理部位选择仪器项目。', 1
    UNION ALL SELECT 'body-care', 4, '润肤', '用身体乳完成收尾护理。', 1
) source ON source.code = p.project_code
ON DUPLICATE KEY UPDATE step_no = project_step.step_no;

INSERT INTO product (product_code, name, image, unit_price, duration_min, efficacy) VALUES
    ('face-clean-gentle', '氨基酸温和洁面', '/assets/photos/clean-gentle.jpg', 3.00, 2, 'hydration'),
    ('face-clean-oily', '净透控油洁面', '/assets/photos/clean-oily.jpg', 3.00, 2, 'acne,cleanse'),
    ('face-clean-herbal', '草本舒缓洁面', '/assets/photos/clean-herbal.jpg', 5.00, 2, 'redness'),
    ('face-massage-botanical', '植萃舒缓按摩膏', NULL, 6.00, 8, 'redness'),
    ('face-massage-hydrating', '补水按摩乳', NULL, 9.00, 10, 'hydration'),
    ('face-massage-nourishing', '柔润按摩霜', NULL, 12.00, 12, 'hydration'),
    ('face-massage-light', '轻盈按摩凝露', NULL, 8.00, 8, 'hydration'),
    ('face-deep-clean-mild', '温和导出液', NULL, 12.00, 6, 'cleanse,pore'),
    ('face-deep-clean-clay', '矿物净肤泥膜', NULL, 18.00, 8, 'acne,cleanse,pore'),
    ('face-deep-clean-soft', '柔润清洁凝露', NULL, 16.00, 8, 'hydration'),
    ('face-serum-hyaluronic', '小分子玻尿酸', NULL, 38.00, 8, 'hydration'),
    ('face-serum-ceramide', '神经酰胺精华', NULL, 48.00, 10, 'firming,hydration'),
    ('face-serum-soothing', '舒缓保湿精华', NULL, 42.00, 8, 'redness,hydration'),
    ('face-device-bubble', '小气泡深层清洁仪', '/assets/photos/device-bubble.jpg', 88.00, 15, 'cleanse,pore'),
    ('face-device-firm', '射频紧致仪', '/assets/photos/device-firm.jpg', 168.00, 20, 'firming'),
    ('face-firm-peptide', '多肽紧致精华', NULL, 58.00, 8, 'firming'),
    ('face-firm-eye', '眼周润护精华', NULL, 68.00, 8, 'firming,hydration'),
    ('face-firm-firming', '柔润紧致面霜', NULL, 78.00, 10, 'firming,hydration'),
    ('face-mask-soothing', '舒缓修护面膜', NULL, 28.00, 15, 'redness,firming'),
    ('face-mask-moisture', '水润保湿面膜', NULL, 38.00, 15, 'hydration'),
    ('face-mask-silk', '丝润滋养面膜', NULL, 48.00, 15, 'hydration'),
    ('body-clean-gel', '温和净肤凝露', NULL, 18.00, 5, 'cleanse'),
    ('body-clean-cream', '柔润净肤乳', NULL, 24.00, 5, 'hydration,cleanse'),
    ('body-massage-oil', '植萃按摩油', NULL, 68.00, 25, NULL),
    ('body-massage-cream', '舒缓按摩膏', NULL, 78.00, 30, 'redness'),
    ('body-moisture-light', '清润身体乳', NULL, 18.00, 5, 'hydration'),
    ('body-moisture-rich', '柔润身体霜', NULL, 28.00, 5, 'hydration'),
    ('body-device-shoulder', '肩颈仪器护理', NULL, 98.00, 15, NULL),
    ('body-device-back', '背部仪器护理', NULL, 128.00, 20, NULL)
ON DUPLICATE KEY UPDATE efficacy = VALUES(efficacy);

INSERT INTO step_product (step_id, project_id, product_id, is_default, sort)
SELECT s.id, p.id, d.id, IF(default_option.step_id IS NULL, source.is_default, 0), source.sort
FROM (
    SELECT 'face-basic' AS project_code, 1 AS no, 'face-clean-gentle' AS product_code, 1 AS is_default, 10 AS sort
    UNION ALL SELECT 'face-basic', 1, 'face-clean-oily', 0, 20
    UNION ALL SELECT 'face-basic', 1, 'face-clean-herbal', 0, 30
    UNION ALL SELECT 'face-basic', 2, 'face-massage-botanical', 1, 10
    UNION ALL SELECT 'face-basic', 2, 'face-massage-hydrating', 0, 20
    UNION ALL SELECT 'face-basic', 2, 'face-massage-nourishing', 0, 30
    UNION ALL SELECT 'face-basic', 2, 'face-massage-light', 0, 40
    UNION ALL SELECT 'face-basic', 3, 'face-deep-clean-mild', 1, 10
    UNION ALL SELECT 'face-basic', 3, 'face-deep-clean-clay', 0, 20
    UNION ALL SELECT 'face-basic', 3, 'face-deep-clean-soft', 0, 30
    UNION ALL SELECT 'face-basic', 4, 'face-serum-hyaluronic', 1, 10
    UNION ALL SELECT 'face-basic', 4, 'face-serum-ceramide', 0, 20
    UNION ALL SELECT 'face-basic', 4, 'face-serum-soothing', 0, 30
    UNION ALL SELECT 'face-basic', 5, 'face-device-bubble', 1, 10
    UNION ALL SELECT 'face-basic', 5, 'face-device-firm', 0, 20
    UNION ALL SELECT 'face-basic', 6, 'face-firm-peptide', 1, 10
    UNION ALL SELECT 'face-basic', 6, 'face-firm-eye', 0, 20
    UNION ALL SELECT 'face-basic', 6, 'face-firm-firming', 0, 30
    UNION ALL SELECT 'face-basic', 7, 'face-mask-soothing', 1, 10
    UNION ALL SELECT 'face-basic', 7, 'face-mask-moisture', 0, 20
    UNION ALL SELECT 'face-basic', 7, 'face-mask-silk', 0, 30
    UNION ALL SELECT 'face-care', 1, 'face-clean-gentle', 1, 10
    UNION ALL SELECT 'face-care', 1, 'face-clean-oily', 0, 20
    UNION ALL SELECT 'face-care', 1, 'face-clean-herbal', 0, 30
    UNION ALL SELECT 'face-care', 2, 'face-massage-botanical', 1, 10
    UNION ALL SELECT 'face-care', 2, 'face-massage-hydrating', 0, 20
    UNION ALL SELECT 'face-care', 2, 'face-massage-nourishing', 0, 30
    UNION ALL SELECT 'face-care', 2, 'face-massage-light', 0, 40
    UNION ALL SELECT 'face-care', 3, 'face-deep-clean-mild', 1, 10
    UNION ALL SELECT 'face-care', 3, 'face-deep-clean-clay', 0, 20
    UNION ALL SELECT 'face-care', 3, 'face-deep-clean-soft', 0, 30
    UNION ALL SELECT 'face-care', 4, 'face-serum-hyaluronic', 1, 10
    UNION ALL SELECT 'face-care', 4, 'face-serum-ceramide', 0, 20
    UNION ALL SELECT 'face-care', 4, 'face-serum-soothing', 0, 30
    UNION ALL SELECT 'face-care', 5, 'face-device-bubble', 1, 10
    UNION ALL SELECT 'face-care', 5, 'face-device-firm', 0, 20
    UNION ALL SELECT 'face-care', 6, 'face-firm-peptide', 1, 10
    UNION ALL SELECT 'face-care', 6, 'face-firm-eye', 0, 20
    UNION ALL SELECT 'face-care', 6, 'face-firm-firming', 0, 30
    UNION ALL SELECT 'face-care', 7, 'face-mask-soothing', 1, 10
    UNION ALL SELECT 'face-care', 7, 'face-mask-moisture', 0, 20
    UNION ALL SELECT 'face-care', 7, 'face-mask-silk', 0, 30
    UNION ALL SELECT 'body-basic', 1, 'body-clean-gel', 1, 10
    UNION ALL SELECT 'body-basic', 1, 'body-clean-cream', 0, 20
    UNION ALL SELECT 'body-basic', 2, 'body-massage-oil', 1, 10
    UNION ALL SELECT 'body-basic', 2, 'body-massage-cream', 0, 20
    UNION ALL SELECT 'body-basic', 3, 'body-moisture-light', 1, 10
    UNION ALL SELECT 'body-basic', 3, 'body-moisture-rich', 0, 20
    UNION ALL SELECT 'body-care', 1, 'body-clean-gel', 1, 10
    UNION ALL SELECT 'body-care', 1, 'body-clean-cream', 0, 20
    UNION ALL SELECT 'body-care', 2, 'body-massage-oil', 1, 10
    UNION ALL SELECT 'body-care', 2, 'body-massage-cream', 0, 20
    UNION ALL SELECT 'body-care', 3, 'body-device-shoulder', 1, 10
    UNION ALL SELECT 'body-care', 3, 'body-device-back', 0, 20
    UNION ALL SELECT 'body-care', 4, 'body-moisture-light', 1, 10
    UNION ALL SELECT 'body-care', 4, 'body-moisture-rich', 0, 20
) source JOIN project p ON p.project_code = source.project_code
JOIN project_step s ON s.project_id = p.id AND s.step_no = source.no
JOIN product d ON d.product_code = source.product_code
LEFT JOIN (SELECT DISTINCT step_id FROM step_product WHERE status = 1 AND is_default = 1) default_option
    ON default_option.step_id = s.id
ON DUPLICATE KEY UPDATE sort = step_product.sort;
