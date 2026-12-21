-- D-776 公测商家资料收集表（幂等；回滚见文末）
CREATE TABLE IF NOT EXISTS `eb_meishida_beta_apply` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `mer_name` varchar(60) NOT NULL DEFAULT '' COMMENT '店铺名',
  `contact_name` varchar(30) NOT NULL DEFAULT '' COMMENT '联系人',
  `phone` varchar(11) NOT NULL DEFAULT '' COMMENT '手机号',
  `wechat` varchar(60) NOT NULL DEFAULT '' COMMENT '微信号',
  `mer_type` varchar(30) NOT NULL DEFAULT '' COMMENT '商户类型',
  `category` varchar(60) NOT NULL DEFAULT '' COMMENT '经营类目',
  `city` varchar(60) NOT NULL DEFAULT '' COMMENT '城市/区域',
  `brand` varchar(60) NOT NULL DEFAULT '' COMMENT '品牌名',
  `product_count` int unsigned NOT NULL DEFAULT 0 COMMENT '商品数量',
  `price_range` varchar(120) NOT NULL DEFAULT '' COMMENT '价格区间说明',
  `remark` varchar(500) NOT NULL DEFAULT '' COMMENT '备注',
  `images` text COMMENT '品牌/资质/工厂实拍图片 JSON（≤30）',
  `products` text COMMENT '商品清单 JSON（≤50）',
  `status` tinyint NOT NULL DEFAULT 0 COMMENT '0待处理 1处理中 2已完成',
  `ip` varchar(45) NOT NULL DEFAULT '',
  `ua` varchar(200) NOT NULL DEFAULT '',
  `create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_phone` (`phone`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='公测商家资料收集';

-- 存量表补列（v2 商品清单；MySQL 8 不支持 ADD COLUMN IF NOT EXISTS，重复执行会报错可忽略）
-- ALTER TABLE `eb_meishida_beta_apply` ADD COLUMN `products` text COMMENT '商品清单 JSON（≤50）' AFTER `images`;

-- 回滚：DROP TABLE IF EXISTS `eb_meishida_beta_apply`;
