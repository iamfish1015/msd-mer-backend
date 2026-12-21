-- 每食达 step5：成本模块默认值（按单配送费）+ 计价单位
-- 口径：配送费按单计，首 3 件 7 元，每超过 1 件 +1 元；例 5 件 = 7 + 2 = 9 元
-- 幂等：CREATE/INSERT IGNORE；ALTER 只执行一次（执行前先核对列）。

ALTER TABLE `eb_meishida_cost_module`
  ADD COLUMN `calc_unit` varchar(8) NOT NULL DEFAULT 'item' COMMENT 'item按件/order按单' AFTER `amount`;

INSERT IGNORE INTO `eb_meishida_commission_config`
(`group_key`,`group_name`,`config_key`,`config_name`,`config_type`,`value`,`default_value`,`min_value`,`max_value`,`unit`,`sort`) VALUES
('cost','成本模块默认值','cost.delivery_base','配送费首单基础价（元/单）','number','7.00','7.00',0.00,1000.00,'元',1),
('cost','成本模块默认值','cost.delivery_included_qty','配送费含件数（件）','number','3','3',0,1000,'件',2),
('cost','成本模块默认值','cost.delivery_extra','超出含件数后每件加价（元/件）','number','1.00','1.00',0.00,1000.00,'元',3);

-- 回滚：
-- ALTER TABLE `eb_meishida_cost_module` DROP COLUMN `calc_unit`;
-- DELETE FROM `eb_meishida_commission_config` WHERE `config_key` LIKE 'cost.delivery%';
