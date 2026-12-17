-- 017 首页宣传视频默认值与门店联系信息回填（业务规则 §23）
UPDATE sys_store SET address='四川省广安市岳池县九龙街道建设路 88 号', phone='0826-5221888', business_hours='09:30-21:00'
WHERE id=1 AND (address IS NULL OR address='');
UPDATE sys_store SET address='四川省广安市广安区城南建安南路 126 号', phone='0826-2335666', business_hours='10:00-20:30'
WHERE id=2 AND (address IS NULL OR address='');

INSERT INTO sys_config (store_id,config_key,config_value) VALUES (0,'home_banner',JSON_OBJECT('video','/assets/video/promo.mp4'))
ON DUPLICATE KEY UPDATE config_value=IF(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(config_value,'$.video')),'')='',
    JSON_SET(config_value,'$.video','/assets/video/promo.mp4'), config_value);
INSERT INTO sys_config (store_id,config_key,config_value) VALUES (1,'home_banner',JSON_OBJECT('video','/assets/video/promo.mp4'))
ON DUPLICATE KEY UPDATE config_value=IF(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(config_value,'$.video')),'')='',
    JSON_SET(config_value,'$.video','/assets/video/promo.mp4'), config_value);
INSERT INTO sys_config (store_id,config_key,config_value) VALUES (2,'home_banner',JSON_OBJECT('video','/assets/video/promo.mp4'))
ON DUPLICATE KEY UPDATE config_value=IF(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(config_value,'$.video')),'')='',
    JSON_SET(config_value,'$.video','/assets/video/promo.mp4'), config_value);