-- +----------------------------------------------------------------------
-- 每食达 · 分润「对外合作线」DDL（2026-12-24）
-- 适用：eb_meishida_profit_external_bind 建表 + eb_meishida_order_profit 扩列
-- 说明：
--   1) 只加表/加列/加索引，不改既有列类型；历史 order_profit 行 line_type 回填 1（品牌联盟线）。
--   2) external_bind_id 允许 NULL（品牌联盟线行写 NULL，对外合作线行写绑定 id；历史行默认 0）。
--   3) 生产执行前请先备份；执行后重启 Swoole 容器（repository/service 内有结构探测缓存）。
-- +----------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `eb_meishida_profit_external_bind` (
  `id` int NOT NULL AUTO_INCREMENT,
  `mer_id` int NOT NULL DEFAULT 0 COMMENT '商户ID（甲方）',
  `staff_uid` int NOT NULL DEFAULT 0 COMMENT '外部职人/渠道 uid（乙方）',
  `staff_name` varchar(64) NOT NULL DEFAULT '' COMMENT '外部职人/渠道昵称快照',
  `staff_type` tinyint NOT NULL DEFAULT 1 COMMENT '合作对象类型：1=职人 2=渠道',
  `bind_rate` decimal(5,2) NOT NULL DEFAULT 0.00 COMMENT '职人/渠道分润比例%（平台区间 5–30）',
  `platform_rate` decimal(5,2) NOT NULL DEFAULT 0.00 COMMENT '平台抽成比例%（平台区间 10–20）',
  `merchant_rate` decimal(5,2) NOT NULL DEFAULT 0.00 COMMENT '商户留存比例%（=100−平台−职人，≥20）',
  `status` tinyint NOT NULL DEFAULT 0 COMMENT '启用状态：0=停用 1=生效',
  `audit_status` tinyint NOT NULL DEFAULT 0 COMMENT '审核状态：0=待审核 1=通过 2=驳回',
  `audit_by` int NOT NULL DEFAULT 0 COMMENT '审核人 admin_id',
  `audit_time` datetime NULL DEFAULT NULL COMMENT '审核时间',
  `audit_remark` varchar(255) NOT NULL DEFAULT '' COMMENT '审核备注（驳回必填）',
  `agreement_url` varchar(500) NOT NULL DEFAULT '' COMMENT '合作协议 URL',
  `start_at` datetime NULL DEFAULT NULL COMMENT '合作生效开始时间（空=不限）',
  `end_at` datetime NULL DEFAULT NULL COMMENT '合作生效结束时间（空=不限）',
  `remark` varchar(255) NOT NULL DEFAULT '' COMMENT '商户备注',
  `created_by` int NOT NULL DEFAULT 0 COMMENT '发起人 merchant_admin_id',
  `created_at` datetime NULL DEFAULT NULL,
  `updated_at` datetime NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_mer_staff` (`mer_id`,`staff_uid`),
  KEY `idx_staff_uid` (`staff_uid`),
  KEY `idx_status_audit` (`status`,`audit_status`),
  KEY `idx_audit_status` (`audit_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达·分润对外合作线·商户×外部职人合作绑定';

ALTER TABLE `eb_meishida_order_profit`
  ADD COLUMN `line_type` tinyint NOT NULL DEFAULT 1 COMMENT '分润线：1=品牌联盟线 2=对外合作线' AFTER `is_test`,
  ADD COLUMN `external_bind_id` int NULL DEFAULT 0 COMMENT '对外合作绑定ID（eb_meishida_profit_external_bind.id；品牌线为 NULL/0）' AFTER `line_type`,
  ADD KEY `idx_line_type_create` (`line_type`,`create_time`),
  ADD KEY `idx_external_bind` (`external_bind_id`);

-- 历史行回填：品牌联盟线（1）
UPDATE `eb_meishida_order_profit` SET `line_type` = 1 WHERE `line_type` IS NULL OR `line_type` = 0;
UPDATE `eb_meishida_order_profit` SET `external_bind_id` = 0 WHERE `external_bind_id` IS NULL AND `line_type` = 1;
