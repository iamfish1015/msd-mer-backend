-- D-426 商家入驻申请扩展（B5）
-- 主申请复用 eb_merchant_intention；本表存主体类型/证照等扩展字段
-- 回滚：DROP TABLE IF EXISTS eb_meishida_merchant_apply_ext;
CREATE TABLE IF NOT EXISTS `eb_meishida_merchant_apply_ext` (
  `mer_intention_id` int unsigned NOT NULL COMMENT '入驻申请ID',
  `uid` int unsigned NOT NULL DEFAULT 0 COMMENT '申请人uid',
  `subject_type` tinyint NOT NULL DEFAULT 2 COMMENT '1个体户 2企业',
  `apply_level` tinyint NOT NULL DEFAULT 1 COMMENT '申请认证等级1-4',
  `license_no` varchar(64) NOT NULL DEFAULT '' COMMENT '营业执照号/统一社会信用代码',
  `address` varchar(255) NOT NULL DEFAULT '' COMMENT '经营地址',
  `docs` longtext NULL COMMENT '资质材料JSON：license/filing/food/cold/site',
  `remark` varchar(255) NOT NULL DEFAULT '' COMMENT '备注',
  `update_time` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`mer_intention_id`),
  KEY `idx_uid` (`uid`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COMMENT = '每食达商家入驻申请扩展（B5）';
