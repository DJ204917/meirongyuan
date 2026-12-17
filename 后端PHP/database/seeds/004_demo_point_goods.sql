-- 两家演示店独立备货。重复导入保留已有开关、库存与商品编辑结果。
INSERT INTO sys_config (store_id, config_key, config_value, description)
SELECT s.id, 'point_mall_enabled', 'true', '演示店积分商城与抵扣'
FROM sys_store s
WHERE s.store_code IN ('YUECHI','CHENGNAN')
ON DUPLICATE KEY UPDATE config_key = VALUES(config_key);

INSERT INTO point_goods (store_id, name, image, points_need, stock, sort, status)
SELECT s.id, g.name, g.image, g.points_need, g.stock, g.sort, 1
FROM sys_store s
CROSS JOIN (
    SELECT '舒缓修护面膜 1 片' AS name, '/assets/photos/reward-mask.jpg' AS image, 800 AS points_need, 5 AS stock, 10 AS sort
    UNION ALL SELECT '氨基酸洁面 30ml', '/assets/photos/reward-cleanser.jpg', 1200, 3, 20
    UNION ALL SELECT '小分子精华 5ml', '/assets/photos/reward-serum.jpg', 2000, 2, 30
    UNION ALL SELECT '面部检测 1 次', '/assets/photos/scan-guide.jpg', 600, 8, 40
) g
LEFT JOIN point_goods existing ON existing.store_id = s.id AND (existing.name = g.name OR existing.image = g.image)
WHERE s.store_code IN ('YUECHI','CHENGNAN') AND existing.id IS NULL
ORDER BY s.id, g.sort;
