-- D-472 订阅消息基建（配置表 + 发送日志表）
-- 口径：配置驱动；status 默认 0（停用），template_id 为空时只记日志不发送
-- 回滚：DROP TABLE eb_meishida_notify_log; DROP TABLE eb_meishida_notify_config;
CREATE TABLE IF NOT EXISTS `eb_meishida_notify_config` (
  `id` int unsigned NOT NULL AUTO_INCREMENT COMMENT '主键',
  `notify_key` varchar(64) NOT NULL DEFAULT '' COMMENT '通知场景标识（唯一）',
  `template_id` varchar(128) NOT NULL DEFAULT '' COMMENT '微信订阅消息模板 ID（空=未配置）',
  `page` varchar(128) NOT NULL DEFAULT '' COMMENT '点击跳转页面（小程序路径）',
  `fields_json` text COMMENT '字段映射 JSON（模板字段 => 数据来源）',
  `status` tinyint NOT NULL DEFAULT 0 COMMENT '状态：1启用 0停用',
  `remark` varchar(255) NOT NULL DEFAULT '' COMMENT '备注',
  `create_time` datetime DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `update_time` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_notify_key` (`notify_key`),
  KEY `idx_status` (`status`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COMMENT = '每食达订阅消息配置（D-472）';

CREATE TABLE IF NOT EXISTS `eb_meishida_notify_log` (
  `id` int unsigned NOT NULL AUTO_INCREMENT COMMENT '主键',
  `notify_key` varchar(64) NOT NULL DEFAULT '' COMMENT '通知场景标识',
  `uid` int unsigned NOT NULL DEFAULT 0 COMMENT '接收人 uid',
  `openid` varchar(64) NOT NULL DEFAULT '' COMMENT '接收人 openid',
  `biz_id` varchar(64) NOT NULL DEFAULT '' COMMENT '业务单号（订单号/RFQ ID/售后 ID）',
  `payload_json` text COMMENT '下发字段 JSON',
  `result` varchar(32) NOT NULL DEFAULT '' COMMENT '结果：ok/skip_disabled/skip_no_template/skip_no_openid/skip_no_data/fail_errcode/fail_exception',
  `remark` varchar(255) NOT NULL DEFAULT '' COMMENT '结果备注（errcode/errmsg）',
  `create_time` int unsigned NOT NULL DEFAULT 0 COMMENT '创建时间（时间戳）',
  PRIMARY KEY (`id`),
  KEY `idx_key_time` (`notify_key`, `create_time`),
  KEY `idx_uid` (`uid`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COMMENT = '每食达订阅消息发送日志（D-472）';
