-- +----------------------------------------------------------------------
-- | 每食达 D-474：采购需求偏好（阶段 5 / A4）
-- | 依据：docs/每食达v1.0-全量建设规划-20261121.md 第 3 节 A4
-- | 口径：品类多选 + 月需求量区间 + 整箱/拆零形态；
-- |       只影响推荐，不参与任何价格（与客户类型两套模型，D-038 不变）。
-- | 红线：本表不含任何价格/成本/资金字段。
-- | 幂等：CREATE TABLE IF NOT EXISTS，可重复执行。
-- | 回滚：DROP TABLE IF EXISTS eb_meishida_buyer_pref;
-- +----------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `eb_meishida_buyer_pref` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `uid` int unsigned NOT NULL DEFAULT 0 COMMENT '买家 uid',
  `cate_ids` varchar(255) NOT NULL DEFAULT '' COMMENT '平台品类 id JSON 数组（store_category mer_id=0，level 1/2）',
  `monthly_range` tinyint unsigned NOT NULL DEFAULT 0 COMMENT '月需求量区间 1:<5k 2:5k-2万 3:2-5万 4:>5万',
  `pack_form` tinyint unsigned NOT NULL DEFAULT 0 COMMENT '采购形态 1 整箱 2 拆零 3 两者',
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_uid` (`uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达采购需求偏好（D-474，只影响推荐不参与定价）';
