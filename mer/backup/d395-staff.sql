-- D-395: 商家员工绑定表（小程序 uid ↔ mer_id 桥接，RFQ 报价鉴权用）
-- 回滚: DROP TABLE IF EXISTS eb_meishida_merchant_staff;
CREATE TABLE IF NOT EXISTS `eb_meishida_merchant_staff` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `mer_id` int unsigned NOT NULL DEFAULT 0 COMMENT '商家ID',
  `uid` int unsigned NOT NULL DEFAULT 0 COMMENT '小程序用户uid',
  `role` tinyint NOT NULL DEFAULT 1 COMMENT '1管理员 2员工',
  `is_del` tinyint NOT NULL DEFAULT 0,
  `create_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_mer_uid` (`mer_id`,`uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='每食达-商家员工绑定(小程序uid)';

-- 演示绑定：fuyan001(uid=2) 绑 mer 2 桂海岛冻品旗舰店（管理员）
INSERT INTO `eb_meishida_merchant_staff` (`mer_id`,`uid`,`role`,`create_time`)
VALUES (2, 2, 1, UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE `is_del`=0, `role`=1;

SELECT 'staff_rows' chk, COUNT(*) v FROM eb_meishida_merchant_staff;
SELECT 'binding' chk, mer_id, uid, role FROM eb_meishida_merchant_staff;
