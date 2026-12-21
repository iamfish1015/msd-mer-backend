-- +----------------------------------------------------------------------
-- | 每食达 P0-2：原生提现入口收敛 —— 提现渠道开关（2026-12-12）
-- | 目标库：simadongpin_mer（表前缀 eb_，与 backend/.env DB_PREFIX 一致）
-- | 执行：mysql -u<user> -p <db> < p0-withdraw-native-guard.sql
-- | 幂等：唯一键 (config_key, mer_id) + WHERE NOT EXISTS，可重复执行
-- | ⚠️ 本文件【待部署执行】：本轮修复只写源码与本 SQL，未连接任何数据库、未部署、未重启。
-- |
-- | 键：msd_withdraw_channel（eb_system_config_value，mer_id=0）
-- |   读取：UserExtractRepository::nativeChannelOpen() → systemConfigNoCache()（直查库、不读缓存，改值即时生效）
-- |   'meishida'  = 关闭 CRMEB 原生提现入口（推荐/默认）。以下接口统一返回 {status:400,message:"原生提现入口已关闭…"}：
-- |                 GET  /api/user/extract/lst
-- |                 GET  /api/user/extract/detail/:id
-- |                 GET  /api/user/extract/banklst
-- |                 POST /api/user/extract/create
-- |                 GET  /api/user/extract/history_bank
-- |                 POST /api/recharge/brokerage（佣金转余额，同源写 eb_user_extract）
-- |   'native'    = 回滚：重新放行上述原生入口（仅运维回滚用）
-- |   缺省/删行/空值/拼错 = 同样按「关闭」处理（代码故障安全，不依赖本行存在）
-- |
-- | 回滚（二选一，按需评估风险后执行）：
-- |   ① 放开原生入口：
-- |      UPDATE `eb_system_config_value` SET `value`='native'
-- |       WHERE `config_key`='msd_withdraw_channel' AND `mer_id`=0;
-- |   ② 恢复「配置缺省」口径（仍是关闭，但删掉显式配置行）：
-- |      DELETE FROM `eb_system_config_value` WHERE `config_key`='msd_withdraw_channel' AND `mer_id`=0;
-- +----------------------------------------------------------------------

-- ---------------------------------------------------------------------------
-- 1) 提现渠道开关（默认 meishida；重复执行不会插重）
-- ---------------------------------------------------------------------------
INSERT INTO `eb_system_config_value` (`config_key`,`value`,`mer_id`,`create_time`)
SELECT 'msd_withdraw_channel','meishida',0,NOW() FROM DUAL
WHERE NOT EXISTS (
  SELECT 1 FROM `eb_system_config_value` WHERE `config_key`='msd_withdraw_channel' AND `mer_id`=0
);

-- ---------------------------------------------------------------------------
-- 2) 可选（非本次必需）：旧版 H5/uni-app「佣金提现页」入口展示开关
--    仅影响旧页面入口渲染（pages/users/user_cash、pages/users/user_spread_money），
--    不影响小程序新页面（佣金中心/收益工作台走 /api/meishida/withdraw/*）。
--    服务端拦截以 msd_withdraw_channel 为准，本项不参与鉴权。
-- ---------------------------------------------------------------------------
-- UPDATE `eb_system_config_value` SET `value`='0' WHERE `config_key`='extract_switch' AND `mer_id`=0;
-- 还原：UPDATE `eb_system_config_value` SET `value`='1' WHERE `config_key`='extract_switch' AND `mer_id`=0;

-- ---------------------------------------------------------------------------
-- 3) 执行后自检
-- ---------------------------------------------------------------------------
SELECT 'MSD_WITHDRAW_CHANNEL' AS k, `config_key`, `value`, `mer_id`
FROM `eb_system_config_value`
WHERE `config_key`='msd_withdraw_channel' AND `mer_id`=0;

-- 原生提现历史数据规模（应为 0 行；若不为 0 需人工对账后再决定是否清通道）
SELECT 'USER_EXTRACT_ROWS' AS k, COUNT(*) AS n FROM `eb_user_extract`;
