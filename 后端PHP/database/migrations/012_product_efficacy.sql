-- 012 商品功效特性：自动推荐按特性匹配（业务规则 §15）
SET @product_ddl = IF(EXISTS(SELECT 1 FROM information_schema.columns
    WHERE table_schema=DATABASE() AND table_name='product' AND column_name='efficacy'),
    'DO 0', 'ALTER TABLE product ADD COLUMN efficacy VARCHAR(64) NULL AFTER skin_types');
PREPARE product_change FROM @product_ddl;
EXECUTE product_change;
DEALLOCATE PREPARE product_change;

UPDATE product SET efficacy = 'hydration' WHERE name = '氨基酸温和洁面';
UPDATE product SET efficacy = 'acne,cleanse' WHERE name = '净透控油洁面';
UPDATE product SET efficacy = 'redness' WHERE name = '草本舒缓洁面';
UPDATE product SET efficacy = 'redness' WHERE name = '植萃舒缓按摩膏';
UPDATE product SET efficacy = 'cleanse,pore' WHERE name = '温和导出液';
UPDATE product SET efficacy = 'hydration' WHERE name = '小分子玻尿酸';
UPDATE product SET efficacy = 'cleanse,pore' WHERE name = '小气泡深层清洁仪';
UPDATE product SET efficacy = 'firming' WHERE name = '多肽紧致精华';
UPDATE product SET efficacy = 'redness,firming' WHERE name = '舒缓修护面膜';
UPDATE product SET efficacy = 'hydration' WHERE name = '补水按摩乳';
UPDATE product SET efficacy = 'hydration' WHERE name = '柔润按摩霜';
UPDATE product SET efficacy = 'hydration' WHERE name = '轻盈按摩凝露';
UPDATE product SET efficacy = 'acne,cleanse,pore' WHERE name = '矿物净肤泥膜';
UPDATE product SET efficacy = 'hydration' WHERE name = '柔润清洁凝露';
UPDATE product SET efficacy = 'firming,hydration' WHERE name = '神经酰胺精华';
UPDATE product SET efficacy = 'redness,hydration' WHERE name = '舒缓保湿精华';
UPDATE product SET efficacy = 'firming' WHERE name = '射频紧致仪';
UPDATE product SET efficacy = 'firming,hydration' WHERE name = '眼周润护精华';
UPDATE product SET efficacy = 'firming,hydration' WHERE name = '柔润紧致面霜';
UPDATE product SET efficacy = 'hydration' WHERE name = '水润保湿面膜';
UPDATE product SET efficacy = 'hydration' WHERE name = '丝润滋养面膜';
UPDATE product SET efficacy = 'cleanse' WHERE name = '温和净肤凝露';
UPDATE product SET efficacy = 'hydration,cleanse' WHERE name = '柔润净肤乳';
UPDATE product SET efficacy = 'redness' WHERE name = '舒缓按摩膏';
UPDATE product SET efficacy = 'hydration' WHERE name = '清润身体乳';
UPDATE product SET efficacy = 'hydration' WHERE name = '柔润身体霜';