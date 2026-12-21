-- 每食达 P1：服务商/团长收益绑定（分润角色 -> 用户 uid）
-- 用途：分润快照入账时，service_provider / leader 角色按商户绑定找到收益人
CREATE TABLE IF NOT EXISTS `eb_meishida_role_binding` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `role_key` varchar(32) NOT NULL DEFAULT '' COMMENT 'service_provider/leader',
  `uid` int unsigned NOT NULL DEFAULT 0 COMMENT '收益人 uid',
  `mer_id` int unsigned NOT NULL DEFAULT 0 COMMENT '商户ID；0=全平台',
  `name` varchar(64) NOT NULL DEFAULT '' COMMENT '备注名称',
  `status` tinyint NOT NULL DEFAULT 1 COMMENT '1启用 0停用',
  `is_del` tinyint NOT NULL DEFAULT 0,
  `create_time` datetime DEFAULT NULL,
  `update_time` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_role_mer_uid` (`role_key`,`mer_id`,`uid`),
  KEY `idx_role_mer` (`role_key`,`mer_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达服务商/团长收益绑定';

-- 回滚：DROP TABLE IF EXISTS `eb_meishida_role_binding`;
