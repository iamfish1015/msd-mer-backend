-- +----------------------------------------------------------------------
-- 每食达 · 2026-12-24 B1 补齐接口最小表 DDL（测试库/生产库通用；全部 IF NOT EXISTS 可重复执行）
-- 1) eb_meishida_kefu_ai_*      AI 自动回复（controller/repository 使用）
-- 2) eb_meishida_customer_urge 商户客户催款记录（幂等键 mer_id+uid+urge_date）
-- 3) eb_meishida_customer_reconcile 商户客户对账确认记录（幂等键 mer_id+uid+period）
-- 4) eb_meishida_import_job    商品批量导入任务记录（商户端/平台端导入列表数据源）
-- +----------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `eb_meishida_kefu_ai_merchant` (
  `mer_id` int unsigned NOT NULL COMMENT '商户ID；0=平台占位不使用',
  `autoreply_enabled` tinyint NOT NULL DEFAULT '1' COMMENT '1=开启自动回复 0=关闭/只建议',
  `mode` varchar(16) NOT NULL DEFAULT 'auto' COMMENT 'auto=自动回复 suggest_only=只建议不自动发',
  `circuit_open` tinyint NOT NULL DEFAULT '0' COMMENT '1=已熔断（24h 投诉>=2 自动熔断）',
  `circuit_at` datetime DEFAULT NULL,
  `circuit_reason` varchar(200) NOT NULL DEFAULT '',
  `complaint_24h` int NOT NULL DEFAULT '0' COMMENT '最近 24h 投诉数',
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`mer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='AI 自动回复商户开关/熔断状态';

CREATE TABLE IF NOT EXISTS `eb_meishida_kefu_ai_reply` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `mer_id` int NOT NULL DEFAULT '0' COMMENT '商户ID；0=未归属',
  `uid` int NOT NULL DEFAULT '0' COMMENT '买家UID',
  `buyer_log_id` int unsigned NOT NULL DEFAULT '0' COMMENT '买家消息 service_log_id',
  `ai_log_id` int unsigned NOT NULL DEFAULT '0' COMMENT 'AI 消息 service_log_id；0=未发出',
  `trace_id` varchar(40) NOT NULL DEFAULT '' COMMENT 'AI 调用 trace_id',
  `intent` varchar(24) NOT NULL DEFAULT '' COMMENT '意图 key',
  `intent_text` varchar(32) NOT NULL DEFAULT '' COMMENT '意图中文',
  `status` varchar(16) NOT NULL DEFAULT '' COMMENT 'sent/blocked/handoff/failed/skipped',
  `block_reason` varchar(32) NOT NULL DEFAULT '' COMMENT '拦截原因',
  `reply_text` varchar(500) NOT NULL DEFAULT '' COMMENT 'AI 回复正文',
  `model` varchar(48) NOT NULL DEFAULT '',
  `tokens_in` int unsigned NOT NULL DEFAULT '0',
  `tokens_out` int unsigned NOT NULL DEFAULT '0',
  `cost_cny` decimal(10,6) NOT NULL DEFAULT '0.000000',
  `gate_json` json DEFAULT NULL COMMENT '闸门判定明细',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_mer_time` (`mer_id`,`created_at`),
  KEY `idx_uid_time` (`uid`,`created_at`),
  KEY `idx_ai_log` (`ai_log_id`),
  KEY `idx_buyer_log` (`buyer_log_id`),
  KEY `idx_status_time` (`status`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='AI 自动回复尝试流水（发/拦/转人工/失败）';

CREATE TABLE IF NOT EXISTS `eb_meishida_kefu_ai_complaint` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `mer_id` int NOT NULL DEFAULT '0',
  `uid` int NOT NULL DEFAULT '0' COMMENT '买家UID',
  `ai_reply_id` bigint unsigned NOT NULL DEFAULT '0' COMMENT '关联 AI 回复 id',
  `ai_log_id` int unsigned NOT NULL DEFAULT '0' COMMENT '关联 AI 消息 id',
  `source` varchar(16) NOT NULL DEFAULT 'buyer' COMMENT 'buyer=买家/platform=平台/system=系统',
  `reason` varchar(255) NOT NULL DEFAULT '',
  `operator` varchar(64) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_mer_time` (`mer_id`,`created_at`),
  KEY `idx_uid_time` (`uid`,`created_at`),
  KEY `idx_ai_reply` (`ai_reply_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='AI 回复投诉（24h>=2 触发熔断）';

CREATE TABLE IF NOT EXISTS `eb_meishida_customer_urge` (
  `urge_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `mer_id` int unsigned NOT NULL DEFAULT '0',
  `uid` int unsigned NOT NULL DEFAULT '0',
  `urge_date` date NOT NULL COMMENT '催款日期（同客户同日幂等）',
  `overdue_amount_cents` bigint NOT NULL DEFAULT '0' COMMENT '催款时逾期金额（分）',
  `overdue_days` int NOT NULL DEFAULT '0',
  `receivable_cents` bigint NOT NULL DEFAULT '0' COMMENT '催款时应收金额（分）',
  `channel` varchar(16) NOT NULL DEFAULT 'notice' COMMENT '通知渠道 notice=站内通知',
  `notice_id` bigint unsigned NOT NULL DEFAULT '0' COMMENT 'eb_meishida_notice.notice_id',
  `note_id` bigint unsigned NOT NULL DEFAULT '0' COMMENT 'eb_meishida_customer_note.id',
  `request_id` varchar(64) NOT NULL DEFAULT '',
  `operator_admin_id` int unsigned NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`urge_id`),
  UNIQUE KEY `uk_mer_uid_date` (`mer_id`,`uid`,`urge_date`),
  KEY `idx_mer_time` (`mer_id`,`created_at`),
  KEY `idx_request` (`request_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='商户客户催款记录';

CREATE TABLE IF NOT EXISTS `eb_meishida_customer_reconcile` (
  `reconcile_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `mer_id` int unsigned NOT NULL DEFAULT '0',
  `uid` int unsigned NOT NULL DEFAULT '0',
  `period` varchar(16) NOT NULL DEFAULT '' COMMENT '账期 YYYY-MM',
  `order_count` int NOT NULL DEFAULT '0',
  `total_payable_cents` bigint NOT NULL DEFAULT '0',
  `receivable_cents` bigint NOT NULL DEFAULT '0',
  `received_cents` bigint NOT NULL DEFAULT '0',
  `overdue_cents` bigint NOT NULL DEFAULT '0',
  `overdue_days` int NOT NULL DEFAULT '0',
  `snapshot_json` json DEFAULT NULL COMMENT '确认时客户应收快照',
  `remark` varchar(255) NOT NULL DEFAULT '',
  `request_id` varchar(64) NOT NULL DEFAULT '',
  `operator_admin_id` int unsigned NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`reconcile_id`),
  UNIQUE KEY `uk_mer_uid_period` (`mer_id`,`uid`,`period`),
  KEY `idx_mer_period` (`mer_id`,`period`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='商户客户对账确认记录';

CREATE TABLE IF NOT EXISTS `eb_meishida_import_job` (
  `job_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `mer_id` int unsigned NOT NULL DEFAULT '0',
  `uid` int unsigned NOT NULL DEFAULT '0',
  `file_name` varchar(255) NOT NULL DEFAULT '',
  `total` int NOT NULL DEFAULT '0',
  `ok` int NOT NULL DEFAULT '0',
  `failed` int NOT NULL DEFAULT '0',
  `status` tinyint NOT NULL DEFAULT '0' COMMENT '0=排队中 1=处理中 2=已完成',
  `report_json` json DEFAULT NULL,
  `create_time` datetime DEFAULT NULL,
  PRIMARY KEY (`job_id`),
  KEY `idx_mer` (`mer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='商品批量导入任务记录';
