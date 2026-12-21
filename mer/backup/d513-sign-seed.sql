-- D-513 G5 签到配置（test 站）
-- 规则：第 1–6 天 +10 分，第 7 天 +30 分；断签由原生签到按“昨日无记录”自动重置。
-- 注意：test 库 sign_day_config 的 value 为转义 JSON（\\uXXXX），不能按中文 sign_day 匹配；
--        HERE 按当前 test 配置的 group_data_id（503–509）更新，重装库后需按 group_data_id 重新核对。
-- 幂等：重复执行结果一致；积分开关仅补 1 次。
-- 回滚：第 1–6 天恢复 10/22/33/40/50/60，第 7 天恢复 100；integral_status 恢复 0（若原为开启则保留）。

SET @sign_gid := (SELECT group_id FROM eb_system_group WHERE group_key = 'sign_day_config' LIMIT 1);

UPDATE eb_system_group_data
SET value = JSON_SET(value, '$.sign_integral', 10)
WHERE group_id = @sign_gid AND group_data_id IN (503, 504, 505, 506, 507, 508);

UPDATE eb_system_group_data
SET value = JSON_SET(value, '$.sign_integral', 30)
WHERE group_id = @sign_gid AND group_data_id = 509;

UPDATE eb_system_config_value
SET value = '1'
WHERE config_key = 'integral_status' AND mer_id = 0;

INSERT INTO eb_system_config_value (config_key, value, mer_id)
SELECT 'integral_status', '1', 0
WHERE NOT EXISTS (
  SELECT 1 FROM (SELECT config_key, mer_id FROM eb_system_config_value WHERE config_key = 'integral_status' AND mer_id = 0) t
);

SELECT group_data_id,
       JSON_UNQUOTE(JSON_EXTRACT(value, '$.sign_day')) AS sign_day,
       JSON_EXTRACT(value, '$.sign_integral') AS sign_integral
FROM eb_system_group_data
WHERE group_id = @sign_gid
ORDER BY group_data_id;
