-- D-500 阶段 7 营销 G1：平台券首期 4 张（满减券）
-- 口径：D-041 券与满减活动互斥取最优；券可与商品档位价叠加；等级/积分/会员权益不参与价格（D-038）
-- 规则：type=10 平台通用券；send_type=0 用户主动领取；mer_id=0 平台券；不限新客（可后续按 send_type=2 另发新人券）
-- 有效期：领取窗口 2026-11-24 ~ 2026-12-31 23:59:59；券自领取起 30 天内有效（coupon_type=0, coupon_time=30）
-- 限量：500 / 200 / 100 / 50；status=1 上架；is_del=0
-- 幂等：按 title 判重，重复执行不新增
-- 回滚：DELETE FROM eb_store_coupon WHERE type = 10 AND title IN ('满100减5', '满200减12', '满500减35', '满1000减80');
--       回滚前先确认 eb_store_coupon_user 无引用（有领取记录时先处理用户券）

INSERT INTO `eb_store_coupon`
(`mer_id`, `is_timeout`, `start_time`, `end_time`, `is_limited`, `total_count`, `remain_count`,
 `send_type`, `full_reduction`, `title`, `coupon_price`, `use_min_price`, `coupon_type`, `coupon_time`,
 `use_start_time`, `use_end_time`, `sort`, `status`, `type`)
SELECT 0, 1, '2026-11-24 00:00:00', '2026-12-31 23:59:59', 1, 500, 500,
       0, 0.00, '满100减5', 5.00, 100, 0, 30, NULL, NULL, 40, 1, 10
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `eb_store_coupon` WHERE `title` = '满100减5');

INSERT INTO `eb_store_coupon`
(`mer_id`, `is_timeout`, `start_time`, `end_time`, `is_limited`, `total_count`, `remain_count`,
 `send_type`, `full_reduction`, `title`, `coupon_price`, `use_min_price`, `coupon_type`, `coupon_time`,
 `use_start_time`, `use_end_time`, `sort`, `status`, `type`)
SELECT 0, 1, '2026-11-24 00:00:00', '2026-12-31 23:59:59', 1, 200, 200,
       0, 0.00, '满200减12', 12.00, 200, 0, 30, NULL, NULL, 30, 1, 10
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `eb_store_coupon` WHERE `title` = '满200减12');

INSERT INTO `eb_store_coupon`
(`mer_id`, `is_timeout`, `start_time`, `end_time`, `is_limited`, `total_count`, `remain_count`,
 `send_type`, `full_reduction`, `title`, `coupon_price`, `use_min_price`, `coupon_type`, `coupon_time`,
 `use_start_time`, `use_end_time`, `sort`, `status`, `type`)
SELECT 0, 1, '2026-11-24 00:00:00', '2026-12-31 23:59:59', 1, 100, 100,
       0, 0.00, '满500减35', 35.00, 500, 0, 30, NULL, NULL, 20, 1, 10
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `eb_store_coupon` WHERE `title` = '满500减35');

INSERT INTO `eb_store_coupon`
(`mer_id`, `is_timeout`, `start_time`, `end_time`, `is_limited`, `total_count`, `remain_count`,
 `send_type`, `full_reduction`, `title`, `coupon_price`, `use_min_price`, `coupon_type`, `coupon_time`,
 `use_start_time`, `use_end_time`, `sort`, `status`, `type`)
SELECT 0, 1, '2026-11-24 00:00:00', '2026-12-31 23:59:59', 1, 50, 50,
       0, 0.00, '满1000减80', 80.00, 1000, 0, 30, NULL, NULL, 10, 1, 10
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `eb_store_coupon` WHERE `title` = '满1000减80');
