-- =====================================================================
-- D-392: 惠农网对标功能链路 · 建表迁移（4 张旁路表，不动 CRMEB 核心表）
-- 依据: D-391 规划 docs/惠农网对标-功能链路规划-20261121.md
-- 库  : simadongpin_mer_test
-- 回滚: 本文件末尾 回滚段（DROP 4 表 + 清演示 ext）；执行前已确认 4 表均不存在
-- =====================================================================

-- 1. 采购需求单
CREATE TABLE IF NOT EXISTS `eb_meishida_rfq` (
  `rfq_id` int unsigned NOT NULL AUTO_INCREMENT COMMENT '需求单ID',
  `user_id` int unsigned NOT NULL DEFAULT 0 COMMENT '发布人 uid',
  `mer_id` int unsigned NOT NULL DEFAULT 0 COMMENT '0=公开需求',
  `title` varchar(40) NOT NULL DEFAULT '' COMMENT '品名',
  `cate_id` int unsigned NOT NULL DEFAULT 0 COMMENT '冻品品类(eb_store_category)',
  `spec_desc` varchar(200) NOT NULL DEFAULT '' COMMENT '规格描述',
  `qty` decimal(10,2) NOT NULL DEFAULT 0.00 COMMENT '采购量',
  `unit` varchar(10) NOT NULL DEFAULT '' COMMENT '箱/件/斤/kg',
  `cycle` tinyint NOT NULL DEFAULT 1 COMMENT '1单次 2长期',
  `expect_date` date DEFAULT NULL COMMENT '期望到货日期',
  `region_id` int unsigned NOT NULL DEFAULT 0 COMMENT '收货区域',
  `address` varchar(200) NOT NULL DEFAULT '' COMMENT '收货地',
  `expect_price_min` decimal(10,2) DEFAULT NULL COMMENT '价格预期下限',
  `expect_price_max` decimal(10,2) DEFAULT NULL COMMENT '价格预期上限',
  `cert_require` varchar(200) NOT NULL DEFAULT '' COMMENT '资质要求JSON(检疫/SC/专票)',
  `cold_chain` varchar(20) NOT NULL DEFAULT '' COMMENT '冷链要求(常温/冷藏/冷冻)',
  `remark` varchar(500) NOT NULL DEFAULT '' COMMENT '补充说明',
  `is_anonymous` tinyint NOT NULL DEFAULT 0 COMMENT '匿名发布',
  `deadline` date DEFAULT NULL COMMENT '报价截止',
  `quote_visibility` tinyint NOT NULL DEFAULT 1 COMMENT '1仅我可看 2公开比价',
  `status` tinyint NOT NULL DEFAULT 2 COMMENT '0草稿 1待审核 2采购中 3报价中 4已选商 5已转订单 6已关闭 7已驳回',
  `quote_count` int unsigned NOT NULL DEFAULT 0 COMMENT '报价数(冗余)',
  `selected_quote_id` int unsigned NOT NULL DEFAULT 0 COMMENT '选中报价ID',
  `order_id` varchar(32) NOT NULL DEFAULT '' COMMENT '转成的订单号',
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  `is_del` tinyint NOT NULL DEFAULT 0,
  PRIMARY KEY (`rfq_id`),
  KEY `idx_status_deadline` (`status`,`deadline`),
  KEY `idx_user` (`user_id`),
  KEY `idx_cate` (`cate_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达-采购需求单(RFQ)';

-- 2. 报价单
CREATE TABLE IF NOT EXISTS `eb_meishida_rfq_quote` (
  `quote_id` int unsigned NOT NULL AUTO_INCREMENT COMMENT '报价ID',
  `rfq_id` int unsigned NOT NULL DEFAULT 0 COMMENT '需求单ID',
  `mer_id` int unsigned NOT NULL DEFAULT 0 COMMENT '报价商家',
  `user_id` int unsigned NOT NULL DEFAULT 0 COMMENT '操作人 uid',
  `unit_price` decimal(10,2) NOT NULL DEFAULT 0.00 COMMENT '单价(按需求单位)',
  `moq` decimal(10,2) NOT NULL DEFAULT 0.00 COMMENT '起订量',
  `supply_qty` decimal(10,2) NOT NULL DEFAULT 0.00 COMMENT '可供量',
  `freight` decimal(10,2) NOT NULL DEFAULT 0.00 COMMENT '运费(0=含运)',
  `delivery_days` int NOT NULL DEFAULT 0 COMMENT '交货天数',
  `pay_type` tinyint NOT NULL DEFAULT 1 COMMENT '1全额担保 2定金+尾款',
  `invoice_type` tinyint NOT NULL DEFAULT 0 COMMENT '0不开 1普票 2专票',
  `valid_until` date DEFAULT NULL COMMENT '报价有效期',
  `remark` varchar(200) NOT NULL DEFAULT '' COMMENT '备注',
  `status` tinyint NOT NULL DEFAULT 1 COMMENT '1有效 2已选中 3已失效 4已撤回',
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`quote_id`),
  KEY `idx_rfq_status` (`rfq_id`,`status`),
  KEY `idx_mer` (`mer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达-RFQ报价单';

-- 3. 商户认证与 VIP 扩展（1:1 eb_merchant）
CREATE TABLE IF NOT EXISTS `eb_meishida_merchant_ext` (
  `mer_id` int unsigned NOT NULL COMMENT '关联 eb_merchant.mer_id',
  `cert_level` tinyint NOT NULL DEFAULT 0 COMMENT '0未认证 1基础 2食品资质 3冷链认证',
  `cert_verified_at` int unsigned NOT NULL DEFAULT 0 COMMENT '最近认证通过时间',
  `vip_flag` tinyint NOT NULL DEFAULT 0 COMMENT 'VIP标 0/1(cert>=2且保证金>=门槛;可运营覆盖)',
  `vip_since` int unsigned NOT NULL DEFAULT 0 COMMENT 'VIP生效时间',
  `selling_point_limit` tinyint NOT NULL DEFAULT 4 COMMENT '卖点条数上限',
  `remark` varchar(200) NOT NULL DEFAULT '' COMMENT '运营备注',
  `update_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`mer_id`),
  KEY `idx_vip` (`vip_flag`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达-商户认证与VIP扩展';

-- 4. 店铺卖点关键词（店铺级为主，product_id 预留商品级）
CREATE TABLE IF NOT EXISTS `eb_meishida_selling_point` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `mer_id` int unsigned NOT NULL DEFAULT 0 COMMENT '归属店铺(0=平台预置词库)',
  `product_id` int unsigned NOT NULL DEFAULT 0 COMMENT '0=店铺级 >0=商品级(预留)',
  `keyword` varchar(20) NOT NULL DEFAULT '' COMMENT '卖点词',
  `type` tinyint NOT NULL DEFAULT 1 COMMENT '1平台预置 2商家自定义',
  `sort` int NOT NULL DEFAULT 0,
  `is_show` tinyint NOT NULL DEFAULT 1,
  `create_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_mer_show_sort` (`mer_id`,`is_show`,`sort`),
  UNIQUE KEY `uk_mer_prod_kw` (`mer_id`,`product_id`,`keyword`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达-店铺卖点关键词';

-- =====================================================================
-- 种子数据
-- =====================================================================

-- 5.1 平台预置卖点词库（mer_id=0）
INSERT INTO `eb_meishida_selling_point` (`mer_id`,`product_id`,`keyword`,`type`,`sort`,`is_show`,`create_time`) VALUES
(0,0,'死亡包赔',1,10,1,UNIX_TIMESTAMP()),
(0,0,'公母保障',1,20,1,UNIX_TIMESTAMP()),
(0,0,'货版一致',1,30,1,UNIX_TIMESTAMP()),
(0,0,'冷链直达',1,40,1,UNIX_TIMESTAMP()),
(0,0,'可开专票',1,50,1,UNIX_TIMESTAMP()),
(0,0,'检疫齐全',1,60,1,UNIX_TIMESTAMP()),
(0,0,'整箱发货',1,70,1,UNIX_TIMESTAMP()),
(0,0,'支持拿样',1,80,1,UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE `keyword`=VALUES(`keyword`);

-- 5.2 商户扩展行（11 商家全建行，默认 cert_level=0/vip_flag=0，不伪造资金）
INSERT INTO `eb_meishida_merchant_ext` (`mer_id`,`cert_level`,`cert_verified_at`,`vip_flag`,`vip_since`,`selling_point_limit`,`remark`,`update_time`)
SELECT `mer_id`, 0, 0, 0, 0, 4, '', UNIX_TIMESTAMP() FROM `eb_merchant` WHERE `is_del`=0
ON DUPLICATE KEY UPDATE `mer_id`=VALUES(`mer_id`);

-- 5.3 演示态：3 家店铺设 cert_level=2 + vip_flag=1（运营手工覆盖，不动 eb_merchant.margin 资金字段）
UPDATE `eb_meishida_merchant_ext`
   SET `cert_level`=2, `cert_verified_at`=UNIX_TIMESTAMP(), `vip_flag`=1, `vip_since`=UNIX_TIMESTAMP(),
       `remark`='D-392 演示态：vip_flag 手工覆盖（未真实缴纳保证金）', `update_time`=UNIX_TIMESTAMP()
 WHERE `mer_id` IN (2,3,4);

-- 5.4 演示态：3 家店铺各配 2-3 个卖点（店铺级）
INSERT INTO `eb_meishida_selling_point` (`mer_id`,`product_id`,`keyword`,`type`,`sort`,`is_show`,`create_time`) VALUES
(2,0,'冷链直达',1,10,1,UNIX_TIMESTAMP()),
(2,0,'货版一致',1,20,1,UNIX_TIMESTAMP()),
(2,0,'支持拿样',1,30,1,UNIX_TIMESTAMP()),
(3,0,'死亡包赔',1,10,1,UNIX_TIMESTAMP()),
(3,0,'检疫齐全',1,20,1,UNIX_TIMESTAMP()),
(4,0,'可开专票',1,10,1,UNIX_TIMESTAMP()),
(4,0,'整箱发货',1,20,1,UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE `keyword`=VALUES(`keyword`);

-- =====================================================================
-- 断言
-- =====================================================================
SELECT 'tables' chk, COUNT(*) v FROM information_schema.TABLES
 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME LIKE 'eb_meishida_%';
SELECT 'rfq_cols' chk, COUNT(*) v FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='eb_meishida_rfq';
SELECT 'quote_cols' chk, COUNT(*) v FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='eb_meishida_rfq_quote';
SELECT 'ext_cols' chk, COUNT(*) v FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='eb_meishida_merchant_ext';
SELECT 'point_cols' chk, COUNT(*) v FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='eb_meishida_selling_point';
SELECT 'seed_kw' chk, COUNT(*) v FROM eb_meishida_selling_point WHERE mer_id=0;
SELECT 'ext_rows' chk, COUNT(*) v, SUM(vip_flag=1) vip FROM eb_meishida_merchant_ext;
SELECT 'demo_points' chk, mer_id, GROUP_CONCAT(keyword ORDER BY sort) kws FROM eb_meishida_selling_point WHERE mer_id>0 GROUP BY mer_id;
SELECT 'merchant_margin_untouched' chk, COUNT(*) total, SUM(is_margin=1) margin_set, SUM(margin) sum_margin FROM eb_merchant WHERE is_del=0;

-- =====================================================================
-- 回滚段（需要时手工执行）
-- =====================================================================
-- DROP TABLE IF EXISTS `eb_meishida_selling_point`;
-- DROP TABLE IF EXISTS `eb_meishida_rfq_quote`;
-- DROP TABLE IF EXISTS `eb_meishida_rfq`;
-- DROP TABLE IF EXISTS `eb_meishida_merchant_ext`;
