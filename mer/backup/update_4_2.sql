SET FOREIGN_KEY_CHECKS=0;

CREATE TABLE `eb_delivery_service_apply`  (
`delivery_service_apply_id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '配送员申请ID',
`uid` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '申请用户UID',
`service_id` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '审核通过后关联的配送员ID',
`avatar` varchar(250) NOT NULL DEFAULT '' COMMENT '配送员头像',
`name` varchar(50) NOT NULL DEFAULT '' COMMENT '配送员姓名',
`phone` varchar(20) NOT NULL DEFAULT '' COMMENT '配送员手机号',
`certificate_front` varchar(250) NOT NULL DEFAULT '' COMMENT '证件照正面',
`certificate_back` varchar(250) NOT NULL DEFAULT '' COMMENT '证件照反面',
`certificate_images` text NOT NULL COMMENT '证明证书，多个图片地址用英文逗号分隔',
`remark` varchar(255) NOT NULL DEFAULT '' COMMENT '申请备注',
`extend` text NULL COMMENT '扩展字段，JSON字符串',
`status` tinyint(3) NOT NULL DEFAULT 0 COMMENT '审核状态：0待审核，1审核通过，-1审核拒绝',
`audit_admin_id` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '审核管理员ID',
`audit_reason` varchar(255) NOT NULL DEFAULT '' COMMENT '审核说明或拒绝原因',
`audit_time` datetime NULL DEFAULT NULL COMMENT '审核时间',
`create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '申请时间',
`update_time` datetime NULL DEFAULT NULL COMMENT '更新时间',
PRIMARY KEY (`delivery_service_apply_id`) USING BTREE,
INDEX `idx_uid_status`(`uid`, `status`) USING BTREE,
INDEX `idx_status_create_time`(`status`, `create_time`) USING BTREE,
INDEX `idx_service_id`(`service_id`) USING BTREE
);

CREATE TABLE `eb_delivery_service_bill`  (
`delivery_service_bill_id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '配送员资金流水ID',
`bill_sn` varchar(32) NOT NULL DEFAULT '' COMMENT '流水编号',
`service_id` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '配送员ID',
`uid` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '配送员用户UID',
`delivery_order_id` int(10) UNSIGNED NULL DEFAULT NULL COMMENT '配送单ID，非配送收入流水可为空',
`order_id` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '商城订单ID',
`order_sn` varchar(32) NOT NULL DEFAULT '' COMMENT '商城订单编号',
`mer_id` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '订单所属商户ID',
`delivery_type` tinyint(3) UNSIGNED NOT NULL DEFAULT 0 COMMENT '配送类型：0商户配送，3平台配送',
`bill_type` varchar(32) NOT NULL DEFAULT 'delivery_income' COMMENT '流水类型：delivery_income配送收入',
`pm` tinyint(3) UNSIGNED NOT NULL DEFAULT 1 COMMENT '收支类型：0支出，1收入',
`amount` decimal(10, 2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT '变动金额',
`status` tinyint(4) NOT NULL DEFAULT 0 COMMENT '状态：-1失效，0待结算，1可提现',
`title` varchar(64) NOT NULL DEFAULT '' COMMENT '流水标题',
`mark` varchar(255) NOT NULL DEFAULT '' COMMENT '流水备注',
`create_time` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
`update_time` timestamp NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
PRIMARY KEY (`delivery_service_bill_id`) USING BTREE,
UNIQUE INDEX `uniq_bill_sn`(`bill_sn`) USING BTREE,
UNIQUE INDEX `uniq_delivery_bill`(`delivery_order_id`, `bill_type`) USING BTREE,
INDEX `idx_service_status_time`(`service_id`, `status`, `create_time`) USING BTREE,
INDEX `idx_uid`(`uid`) USING BTREE,
INDEX `idx_order_id`(`order_id`) USING BTREE,
INDEX `idx_mer_delivery_type`(`mer_id`, `delivery_type`) USING BTREE
);

CREATE TABLE `eb_delivery_service_withdraw`  (
`delivery_service_withdraw_id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '配送员提现申请ID',
`withdraw_sn` varchar(32) NOT NULL DEFAULT '' COMMENT '提现申请编号',
`service_id` int(11) NOT NULL DEFAULT 0 COMMENT '配送员身份ID',
`uid` int(11) NOT NULL DEFAULT 0 COMMENT '配送员用户UID',
`mer_id` int(11) NOT NULL DEFAULT 0 COMMENT '商户ID，平台配送为0',
`service_type` tinyint(3) UNSIGNED NOT NULL DEFAULT 0 COMMENT '配送员身份类型：0平台，1商户',
`amount` decimal(10, 2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT '申请提现金额',
`status` tinyint(4) NOT NULL DEFAULT 0 COMMENT '状态：-2已取消，-1已拒绝，0待审核，1待打款，2已打款',
`payment_method` tinyint(3) UNSIGNED NOT NULL DEFAULT 0 COMMENT '收款方式：0银行卡，1微信，2支付宝',
`payment_info` text NOT NULL COMMENT '收款信息',
`payment_sn` varchar(64) NOT NULL DEFAULT '' COMMENT '打款流水号',
`delivery_service_bill_id` bigint(20) UNSIGNED NULL DEFAULT NULL COMMENT '打款成功后关联的配送员资金流水ID',
`audit_admin_id` int(11) UNSIGNED NOT NULL DEFAULT 0 COMMENT '审核管理员ID',
`audit_reason` varchar(255) NOT NULL DEFAULT '' COMMENT '审核说明或拒绝原因',
`remark` varchar(255) NOT NULL DEFAULT '' COMMENT '提现备注',
`audit_time` timestamp NULL DEFAULT NULL COMMENT '审核时间',
`pay_time` timestamp NULL DEFAULT NULL COMMENT '打款时间',
`create_time` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT '申请时间',
`update_time` timestamp NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
`payment_vouchers` text NULL COMMENT '转账凭证图片，JSON数组',
PRIMARY KEY (`delivery_service_withdraw_id`) USING BTREE,
UNIQUE INDEX `uniq_withdraw_sn`(`withdraw_sn`) USING BTREE,
UNIQUE INDEX `uniq_delivery_service_bill_id`(`delivery_service_bill_id`) USING BTREE,
INDEX `idx_service_status_time`(`service_id`, `status`, `create_time`) USING BTREE,
INDEX `idx_uid_status_time`(`uid`, `status`, `create_time`) USING BTREE,
INDEX `idx_mer_type_status`(`mer_id`, `service_type`, `status`) USING BTREE
);

ALTER TABLE `eb_delivery_station` MODIFY COLUMN `type` tinyint(2) UNSIGNED NOT NULL DEFAULT 0 COMMENT '同城配送类型: 0 商家 1 达达 2 uu 3 平台' AFTER `mark`;

CREATE TABLE `eb_merchant_member`  (
`id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '会员ID',
`uid` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '用户uid',
`mer_id` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '商户id',
`level` tinyint(3) UNSIGNED NOT NULL DEFAULT 1 COMMENT '会员等级',
`financial_status` tinyint(3) UNSIGNED NOT NULL DEFAULT 1 COMMENT '财务状态:0冻结,1正常',
`is_logoff` tinyint(3) UNSIGNED NOT NULL DEFAULT 0 COMMENT '是否注销',
`logoff_time` datetime NULL DEFAULT NULL COMMENT '注销时间',
`create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
`update_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
PRIMARY KEY (`id`) USING BTREE,
UNIQUE INDEX `uk_uid_mer_id`(`uid`, `mer_id`) USING BTREE,
INDEX `idx_mer_id_level`(`mer_id`, `level`) USING BTREE,
INDEX `idx_mer_id_logoff`(`mer_id`, `is_logoff`) USING BTREE
);

CREATE TABLE `eb_merchant_member_benefits`  (
`id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '权益ID',
`mer_id` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '商户id,0为系统预设',
`name` varchar(64) NOT NULL DEFAULT '' COMMENT '权益名称',
`selected_icon` varchar(256) NOT NULL DEFAULT '' COMMENT '选中状态图标地址',
`unselected_icon` varchar(256) NOT NULL DEFAULT '' COMMENT '未选中状态图标地址',
`link` varchar(256) NOT NULL DEFAULT '' COMMENT '权益跳转链接',
`sort` smallint(6) NOT NULL DEFAULT 0 COMMENT '排序值，数值越小越靠前',
`benefit_type` tinyint(3) UNSIGNED NULL DEFAULT NULL COMMENT '权益类型',
`can_del` tinyint(3) UNSIGNED NOT NULL DEFAULT 0 COMMENT '是否允许删除：0=否，1=是',
`is_del` tinyint(3) UNSIGNED NOT NULL DEFAULT 0 COMMENT '软删除状态：0=未删除，1=已删除',
`create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
`update_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
PRIMARY KEY (`id`) USING BTREE,
INDEX `idx_mer_id`(`mer_id`) USING BTREE
);

CREATE TABLE `eb_merchant_member_level`  (
`id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '等级ID',
`mer_id` int(10) UNSIGNED NOT NULL DEFAULT 0,
`level` tinyint(3) UNSIGNED NOT NULL DEFAULT 1 COMMENT '等级序号，从1开始',
`name` varchar(64) NOT NULL DEFAULT '' COMMENT '等级名称',
`threshold_amount` decimal(10, 2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT '升级所需累计消费金额',
`benefits` varchar(255) NOT NULL DEFAULT '' COMMENT '权益ID列表，多个ID使用英文逗号分隔',
`coupon_ids` varchar(255) NOT NULL DEFAULT '' COMMENT '入会或升级赠送的优惠券ID列表，多个ID使用英文逗号分隔',
`discount` decimal(5, 2) UNSIGNED NOT NULL DEFAULT 100.00 COMMENT '等级默认折扣百分比',
`is_del` tinyint(3) UNSIGNED NOT NULL DEFAULT 0 COMMENT '软删除状态：0=未删除，1=已删除',
`create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
`update_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
PRIMARY KEY (`id`) USING BTREE,
UNIQUE INDEX `uk_mer_level`(`mer_id`, `level`) USING BTREE,
INDEX `idx_mer_id`(`mer_id`) USING BTREE
);

CREATE TABLE `eb_merchant_member_level_record`  (
`id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '记录ID',
`uid` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '用户uid',
`mer_id` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '商户id',
`before_level` tinyint(3) UNSIGNED NOT NULL DEFAULT 0 COMMENT '变更前等级',
`after_level` tinyint(3) UNSIGNED NOT NULL DEFAULT 1 COMMENT '变更后等级',
`change_type` varchar(32) NOT NULL DEFAULT '' COMMENT '变更类型:join,consume,merchant,delete',
`change_message` varchar(255) NOT NULL DEFAULT '' COMMENT '变更说明',
`reward_coupon_ids` varchar(255) NOT NULL DEFAULT '' COMMENT '应发优惠券快照',
`rewarded_coupon_ids` varchar(255) NOT NULL DEFAULT '' COMMENT '已发优惠券',
`reward_status` tinyint(3) UNSIGNED NOT NULL DEFAULT 0 COMMENT '奖励状态:0无奖励,1待发,2已完成',
`reward_attempts` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '奖励发放尝试次数',
`reward_error` varchar(500) NOT NULL DEFAULT '' COMMENT '最近一次发放错误',
`reward_time` datetime NULL DEFAULT NULL COMMENT '奖励完成时间',
`create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
`remark` varchar(255) NULL DEFAULT '' COMMENT '备注',
PRIMARY KEY (`id`) USING BTREE,
INDEX `idx_uid_mer_id`(`uid`, `mer_id`) USING BTREE,
INDEX `idx_mer_id_level`(`mer_id`, `after_level`) USING BTREE,
INDEX `idx_reward_status_id`(`reward_status`, `id`) USING BTREE
);

CREATE TABLE `eb_merchant_member_product_price`  (
`id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
`mer_id` int(10) UNSIGNED NOT NULL DEFAULT 0,
`product_id` int(10) UNSIGNED NOT NULL DEFAULT 0,
`value_id` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '商品规格属性值ID',
`level` tinyint(3) UNSIGNED NOT NULL DEFAULT 1 COMMENT '适用会员等级',
`price` decimal(10, 2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT '该等级对应的商品规格会员价',
`create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
`update_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
PRIMARY KEY (`id`) USING BTREE,
UNIQUE INDEX `uk_member_product_price`(`mer_id`, `product_id`, `value_id`, `level`) USING BTREE,
INDEX `idx_member_product`(`mer_id`, `product_id`) USING BTREE
);

CREATE TABLE `eb_shopping_credits_merchant_money_record`  (
`id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
`mer_id` int(10) UNSIGNED NOT NULL DEFAULT 0,
`link_no` varchar(64) NOT NULL DEFAULT '' COMMENT '关联业务单号',
`link_type` varchar(48) NOT NULL DEFAULT '' COMMENT '关联业务类型',
`amount` decimal(12, 2) NOT NULL DEFAULT 0.00 COMMENT '商户余额变动，正数增加、负数扣减',
`balance` decimal(12, 2) NOT NULL DEFAULT 0.00 COMMENT '变动后商户余额',
`title` varchar(128) NOT NULL DEFAULT '' COMMENT '流水标题',
`create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
PRIMARY KEY (`id`) USING BTREE,
UNIQUE INDEX `uk_mer_link`(`mer_id`, `link_type`, `link_no`) USING BTREE,
INDEX `idx_mer_id`(`mer_id`) USING BTREE
);

CREATE TABLE `eb_shopping_credits_order`  (
`id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
`mer_id` int(10) UNSIGNED NOT NULL DEFAULT 0,
`uid` int(10) UNSIGNED NOT NULL DEFAULT 0,
`order_no` varchar(32) NOT NULL DEFAULT '' COMMENT '购物金充值订单号',
`recharge_amount` decimal(10, 2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT '用户实际支付的充值本金金额',
`gift_amount` decimal(10, 2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT '充值套餐赠送的购物金金额',
`pay_type` varchar(32) NOT NULL DEFAULT '' COMMENT '支付方式',
`pay_channel` varchar(20) NOT NULL DEFAULT '' COMMENT '支付客户端渠道',
`paid` tinyint(3) UNSIGNED NOT NULL DEFAULT 0 COMMENT '支付状态：0=未支付，1=已支付',
`pay_time` datetime NULL DEFAULT NULL COMMENT '支付完成时间',
`out_trade_no` varchar(64) NOT NULL DEFAULT '' COMMENT '支付服务方订单号',
`create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
`update_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
`is_wechat_shipping` tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
`refund_status` tinyint(3) UNSIGNED NOT NULL DEFAULT 0 COMMENT '0未退款,1申请中,2已退款',
PRIMARY KEY (`id`) USING BTREE,
UNIQUE INDEX `uk_order_no`(`order_no`) USING BTREE,
INDEX `idx_mer_uid`(`mer_id`, `uid`) USING BTREE,
INDEX `idx_pay_type`(`pay_type`) USING BTREE
);

CREATE TABLE `eb_shopping_credits_package`  (
`id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '购物金套餐ID',
`mer_id` int(10) UNSIGNED NOT NULL DEFAULT 0,
`recharge_amount` decimal(10, 2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT '套餐充值本金金额',
`gift_amount` decimal(10, 2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT '套餐赠送购物金金额',
`sort` smallint(6) NOT NULL DEFAULT 0,
`show_status` tinyint(3) UNSIGNED NOT NULL DEFAULT 1,
`create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
`update_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
PRIMARY KEY (`id`) USING BTREE,
INDEX `idx_mer_id`(`mer_id`) USING BTREE
);

CREATE TABLE `eb_shopping_credits_refund_order`  (
`id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
`refund_order_no` varchar(32) NOT NULL COMMENT '购物金退款单号',
`order_no` varchar(32) NOT NULL COMMENT '原购物金充值订单号',
`mer_id` int(10) UNSIGNED NOT NULL DEFAULT 0,
`uid` int(10) UNSIGNED NOT NULL DEFAULT 0,
`refund_reason` varchar(255) NOT NULL DEFAULT '',
`is_all` tinyint(3) UNSIGNED NOT NULL DEFAULT 1,
`refund_status` tinyint(4) NOT NULL DEFAULT 0 COMMENT '0待审核,1拒绝,2已退款,4撤销',
`refusing_refund_reason` varchar(255) NOT NULL DEFAULT '' COMMENT '用户提交的退款原因',
`refund_amount` decimal(10, 2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT '退还的充值本金金额',
`refund_gift_amount` decimal(10, 2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT '退款时收回的赠送购物金金额',
`audit_id` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '审核管理员ID',
`audit_type` tinyint(4) NOT NULL DEFAULT 0 COMMENT '审核结果：-1=拒绝，0=待审核，1=同意',
`audit_time` datetime NULL DEFAULT NULL COMMENT '审核时间',
`refund_time` datetime NULL DEFAULT NULL,
`refund_pay_type` varchar(20) NOT NULL DEFAULT '',
`mer_remark` varchar(512) NOT NULL DEFAULT '',
`create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
`update_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
PRIMARY KEY (`id`) USING BTREE,
UNIQUE INDEX `uk_refund_order_no`(`refund_order_no`) USING BTREE,
INDEX `idx_mer_status`(`mer_id`, `refund_status`) USING BTREE,
INDEX `idx_order_no`(`order_no`) USING BTREE
);


CREATE TABLE `eb_user_shopping_credits`  (
`id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '用户购物金账户ID',
`uid` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '用户ID',
`mer_id` int(10) UNSIGNED NOT NULL DEFAULT 0 COMMENT '商户ID',
`recharge_amount` decimal(10, 2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT '可用充值本金余额',
`gift_amount` decimal(10, 2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT '可用赠送购物金余额',
`create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
`update_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
PRIMARY KEY (`id`) USING BTREE,
UNIQUE INDEX `uk_uid_mer_id`(`uid`, `mer_id`) USING BTREE
);

CREATE TABLE `eb_user_shopping_credits_record`  (
`id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
`uid` int(10) UNSIGNED NOT NULL DEFAULT 0,
`mer_id` int(10) UNSIGNED NOT NULL DEFAULT 0,
`link_no` varchar(64) NOT NULL DEFAULT '' COMMENT '关联业务单号',
`link_type` varchar(32) NOT NULL DEFAULT '' COMMENT '关联业务类型，如recharge、refund、order、order_refund、merchant_adjust',
`type` tinyint(3) UNSIGNED NOT NULL DEFAULT 1 COMMENT '1增加,2扣减',
`title` varchar(64) NOT NULL DEFAULT '' COMMENT '流水标题',
`recharge_amount` decimal(10, 2) NOT NULL DEFAULT 0.00 COMMENT '充值本金变动金额',
`gift_amount` decimal(10, 2) NOT NULL DEFAULT 0.00 COMMENT '赠送购物金变动金额',
`balance_recharge_amount` decimal(10, 2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT '变动后本金余额',
`balance_gift_amount` decimal(10, 2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT '变动后赠送余额',
`remark` varchar(255) NOT NULL DEFAULT '',
`create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
`update_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
PRIMARY KEY (`id`) USING BTREE,
INDEX `idx_uid_mer`(`uid`, `mer_id`) USING BTREE,
INDEX `idx_link_no`(`link_no`) USING BTREE
);


ALTER TABLE `eb_delivery_config` ADD COLUMN `night_premium_config` text NULL COMMENT '夜间加价配置' AFTER `weight_premium_config`;

ALTER TABLE `eb_delivery_order` ADD COLUMN `pickup_images` text NOT NULL COMMENT '到店取货图片，多个图片地址用英文逗号分隔' AFTER `service_fee`;

ALTER TABLE `eb_delivery_order` ADD COLUMN `confirm_images` text NOT NULL COMMENT '确认送达图片，多个图片地址用英文逗号分隔' AFTER `pickup_images`;

ALTER TABLE `eb_delivery_order` ADD COLUMN `settlement_fee` decimal(10, 2) NULL DEFAULT NULL COMMENT '配送成本' AFTER `confirm_images`;

ALTER TABLE `eb_delivery_order` ADD COLUMN `pickup_time` timestamp NULL DEFAULT NULL COMMENT '取货时间' AFTER `settlement_fee`;

ALTER TABLE `eb_delivery_order` ADD COLUMN `confirm_time` timestamp NULL DEFAULT NULL COMMENT '确认送达时间' AFTER `pickup_time`;

ALTER TABLE `eb_delivery_order` MODIFY COLUMN `service_fee` decimal(10, 2) NOT NULL DEFAULT 0.00 COMMENT '服务费' AFTER `service_id`;

ALTER TABLE `eb_delivery_service` ADD COLUMN `is_open` tinyint(3) UNSIGNED NULL DEFAULT 1 COMMENT '账号状态' AFTER `status`;

ALTER TABLE `eb_delivery_service` ADD COLUMN `certificate_front` varchar(250) NULL DEFAULT NULL COMMENT '证件照正面' AFTER `sort`;

ALTER TABLE `eb_delivery_service` ADD COLUMN `certificate_back` varchar(250) NULL DEFAULT NULL COMMENT '证件照反面' AFTER `certificate_front`;

ALTER TABLE `eb_delivery_service` ADD COLUMN `certificate_images` text NULL COMMENT '证书证明' AFTER `certificate_back`;

ALTER TABLE `eb_delivery_service` ADD COLUMN `total_amount` decimal(10, 2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT '累计配送收入' AFTER `certificate_images`;

ALTER TABLE `eb_delivery_service` ADD COLUMN `available_amount` decimal(10, 2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT '可提现配送费' AFTER `total_amount`;

ALTER TABLE `eb_delivery_service` ADD COLUMN `frozen_amount` decimal(10, 2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT '提现申请处理中' AFTER `available_amount`;

ALTER TABLE `eb_delivery_service` ADD COLUMN `withdrawn_amount` decimal(10, 2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT '已提现配送费' AFTER `frozen_amount`;

ALTER TABLE `eb_delivery_service` MODIFY COLUMN `status` tinyint(3) UNSIGNED NOT NULL DEFAULT 1 COMMENT '接单状态， 1 开启 0 关闭' AFTER `is_del`;

ALTER TABLE `eb_store_order` ADD COLUMN `merchant_member_discount_price` decimal(10, 2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT '店铺会员优惠金额' AFTER `svip_discount`;

ALTER TABLE `eb_store_order` ADD COLUMN `city_delivery_type` int(10) UNSIGNED NULL DEFAULT 0 COMMENT '同城配送类型: 0 商家 1 达达 2 uu 3 平台' AFTER `merchant_take_info`;

ALTER TABLE `eb_store_order` ADD COLUMN `delivery_grab_status` int(10) UNSIGNED NULL DEFAULT 0 COMMENT '0 不支持配送员抢单\n1 支持配送员抢单' AFTER `city_delivery_type`;

ALTER TABLE `eb_store_order` ADD COLUMN `delivery_settlement_fee` decimal(10, 2) UNSIGNED NULL DEFAULT NULL COMMENT '实际配送成本' AFTER `delivery_grab_status`;

ALTER TABLE `eb_store_order` ADD COLUMN `delivery_service_fee` decimal(10, 2) NULL DEFAULT 0.00 COMMENT '配送员可得配送提成' AFTER `delivery_settlement_fee`;

ALTER TABLE `eb_store_order_product` ADD COLUMN `merchant_member_discount_price` decimal(10, 2) UNSIGNED NOT NULL DEFAULT 0.00 COMMENT '店铺会员优惠金额' AFTER `svip_discount`;

ALTER TABLE `eb_store_product` ADD COLUMN `member_price_setting` tinyint(3) UNSIGNED NOT NULL DEFAULT 0 COMMENT '0不设置会员价 1付费会员/SVIP 价格 2店铺会员价格' AFTER `svip_price_type`;

ALTER TABLE `eb_store_product` ADD COLUMN `is_price_negotiable` tinyint(1) UNSIGNED NOT NULL DEFAULT 0 COMMENT '是否价格面议：0否，1是' AFTER `activity_label_ids`;

ALTER TABLE `eb_store_product` ADD COLUMN `price_negotiable_text` varchar(255) NULL DEFAULT NULL COMMENT '价格面议其他配置内容' AFTER `is_price_negotiable`;

DELETE FROM `eb_system_menu` WHERE `menu_id` = 8981;

DELETE FROM `eb_system_menu` WHERE `menu_id` = 8992;

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10211, 10328, '/5054/10328/', '', '客服管理', '/service/customer/list', '[]', 2, 0, 0, 1, '2026-07-25 15:05:51', '2026-09-01 10:39:38', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10212, 10211, '/5054/10328/10211/', '', '客服自动回复', '/systemForm/customer_keyword', '[]', 0, 0, 0, 1, '2026-07-25 15:06:12', '2026-09-01 10:39:38', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10215, 10211, '/5054/10328/10211/', '', '客服设置', '/systemForm/Basics/service', '[]', 0, 0, 0, 1, '2026-07-25 15:08:43', '2026-09-01 10:39:38', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10216, 10211, '/5054/10328/10211/', '', '客服列表', '/service/customer/list', '[]', 0, 0, 0, 1, '2026-07-25 15:09:03', '2026-09-01 10:39:38', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10217, 10328, '/5054/10328/', '', '客服设置', '/systemForm/Basics/service', '[]', 0, 1, 0, 1, '2026-07-25 15:11:34', '2026-09-01 10:40:14', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10218, 5054, '/5054/', '', '配送管理', '/delivery', '[]', 0, 1, 0, 1, '2026-07-25 15:24:41', '2026-07-25 15:25:36', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10219, 10218, '/5054/10218/', '', '配送员管理', '/delivery/personnel_manage', '[]', 3, 1, 0, 1, '2026-07-25 15:25:28', '2026-07-27 15:53:21', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10220, 10218, '/5054/10218/', '', '配送统计', '/delivery/delivice_statistic', '[]', 0, 1, 0, 1, '2026-07-25 15:26:11', '2026-07-25 15:26:11', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10221, 10218, '/5054/10218/', '', '配送设置', '/delivery/delivery_setting', '[]', 0, 1, 0, 1, '2026-07-25 15:54:17', '2026-07-25 16:55:00', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10222, 10021, '/10021/', '', '核销记录', '/order/verifyRecord', '[]', 0, 1, 0, 1, '2026-07-27 09:49:04', '2026-07-27 09:49:03', 2);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10223, 9688, '/9688/', '', '核销记录', '/order/verifyRecord', '[]', 0, 1, 0, 1, '2026-07-27 09:53:31', '2026-07-27 09:53:31', 1);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10224, 10330, '/512/10330/', '', '次卡核销记录', '/order/verifyRecord', '[]', 0, 1, 1, 1, '2026-07-27 09:54:43', '2026-09-02 11:30:43', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10225, 10329, '/540/10329/', '', '次卡核销记录', '/order/verifyRecord', '[]', 0, 1, 0, 1, '2026-07-27 09:58:09', '2026-09-02 11:29:29', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10226, 10218, '/5054/10218/', '', '配送员审核', '/delivery/personnel_review', '[]', 2, 1, 0, 1, '2026-07-27 15:51:36', '2026-07-27 15:53:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10227, 515, '/515/', '', '配送员结算', '/deliverymanExtract', '[]', 0, 1, 0, 1, '2026-07-28 09:59:42', '2026-07-28 09:59:42', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10228, 10227, '/515/10227/', '', '提成审核', '/accounts/deliverymanExtract', '[]', 0, 1, 0, 1, '2026-07-28 10:00:11', '2026-08-08 11:07:21', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10229, 537, '/515/537/', '', '提现配置', '/systemForm/Basics/withdraw', '[]', 0, 1, 0, 1, '2026-07-28 10:28:17', '2026-07-28 10:29:49', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10230, 525, '/525/', '', '配送提现管理', '/systemForm/Basics/mer_withdraw', '[]', 0, 1, 1, 1, '2026-08-03 17:18:38', '2026-08-03 17:18:37', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10231, 0, '/', 'user-solid', '会员', '/member', '[]', 3, 1, 1, 1, '2026-08-04 10:17:51', '2026-08-04 10:25:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10232, 10231, '/10231/', '', '会员概览', '/member/overview', '[]', 0, 1, 1, 1, '2026-08-04 10:19:00', '2026-08-04 10:19:00', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10233, 10231, '/10231/', '', '会员列表', '/member/customer', '[]', 0, 1, 1, 1, '2026-08-04 14:16:29', '2026-08-12 09:55:03', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10234, 10231, '/10231/', '', '会员设置', '/member/benefits', '[]', 0, 1, 1, 1, '2026-08-05 10:11:34', '2026-08-05 10:11:34', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10235, 10234, '/10231/10234/', '', '会员权益', '/member/benefits', '[]', 0, 1, 1, 1, '2026-08-05 10:11:50', '2026-08-05 10:11:49', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10236, 10234, '/10231/10234/', '', '会员等级', '/member/level', '[]', 0, 1, 1, 1, '2026-08-05 11:53:47', '2026-08-05 11:53:46', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10237, 10231, '/10231/', '', '购物金', '/member/shopping-credits', '[]', 0, 1, 1, 1, '2026-08-05 17:59:28', '2026-08-12 12:58:27', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10238, 10237, '/10231/10237/', '', '充值套餐', '/member/recharge', '[]', 30, 1, 1, 1, '2026-08-05 17:59:46', '2026-08-12 12:58:27', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10239, 10227, '/515/10227/', '', '提成流水', '/accounts/deliverySettlement', '[]', 0, 1, 0, 1, '2026-08-06 18:16:37', '2026-08-06 18:16:36', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10240, 525, '/525/', '', '配送员结算', '/accounts/deliverySettlement', '[]', 0, 1, 1, 1, '2026-08-07 09:56:00', '2026-08-07 09:56:00', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10241, 10240, '/525/10240/', '', '提现管理', '/accounts/deliverymanExtract', '[]', 0, 1, 1, 1, '2026-08-07 09:56:37', '2026-09-09 15:53:04', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10242, 10240, '/525/10240/', '', '配送费记录', '/accounts/deliverySettlement', '[]', 0, 1, 1, 1, '2026-08-07 09:57:27', '2026-09-09 15:53:17', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10243, 540, '/540/', '', '配送订单', '/order/deliveryOrder', '[]', 0, 1, 0, 1, '2026-08-07 11:44:07', '2026-08-07 11:44:06', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10244, 10234, '/10231/10234/', '', '会员协议', '/member/agreement', '[]', 0, 1, 1, 1, '2026-08-07 15:40:51', '2026-08-07 15:40:51', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10245, 10237, '/10231/10237/', '', '充值订单', '/member/recharge/order', '[]', 20, 1, 1, 1, '2026-08-07 16:03:36', '2026-08-12 12:58:27', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10246, 10237, '/10231/10237/', '', '充值退款', '/member/recharge/refund', '[]', 10, 1, 1, 1, '2026-08-08 14:51:38', '2026-08-12 12:58:27', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10248, 10232, '/10231/10232/', '', '权限', '/member/overview', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10249, 10233, '/10231/10233/', '', '权限', '/member/customer', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10250, 10234, '/10231/10234/', '', '权限', '/member/benefits', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10251, 10235, '/10231/10234/10235/', '', '权限', '/member/benefits', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10252, 10236, '/10231/10234/10236/', '', '权限', '/member/level', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10254, 10238, '/10231/10237/10238/', '', '权限', '/member/recharge', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 12:58:27', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10255, 10244, '/10231/10234/10244/', '', '权限', '/member/agreement', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10263, 10248, '/10231/10232/10248/', '', '统计', 'merchantMemberStatistics', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10264, 10249, '/10231/10233/10249/', '', '客户列表', 'merchantMemberCustomerList', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10265, 10249, '/10231/10233/10249/', '', '客户详情', 'merchantMemberCustomerDetail', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10266, 10249, '/10231/10233/10249/', '', '等级记录', 'merchantMemberCustomerLevelRecords', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10267, 10249, '/10231/10233/10249/', '', '购物金记录', 'merchantMemberCustomerCreditsRecords', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10268, 10249, '/10231/10233/10249/', '', '调整等级', 'merchantMemberCustomerLevelUpdate', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10269, 10249, '/10231/10233/10249/', '', '购物金冻结', 'merchantMemberCustomerFinancialStatus', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10270, 10249, '/10231/10233/10249/', '', '调整购物金', 'merchantMemberCustomerCreditsAdjust', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10271, 10250, '/10231/10234/10250/', '', '权益列表', 'merchantMemberBenefitsList', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10272, 10251, '/10231/10234/10235/10251/', '', '权益列表', 'merchantMemberBenefitsList', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10273, 10250, '/10231/10234/10250/', '', '保存权益', 'merchantMemberBenefitsSave', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10274, 10251, '/10231/10234/10235/10251/', '', '保存权益', 'merchantMemberBenefitsSave', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10275, 10255, '/10231/10234/10244/10255/', '', '协议详情', 'merchantMemberAgreementDetail', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10276, 10255, '/10231/10234/10244/10255/', '', '保存协议', 'merchantMemberAgreementSave', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10277, 10255, '/10231/10234/10244/10255/', '', '会员页配置', 'merchantMemberDiyPageDetail', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10278, 10255, '/10231/10234/10244/10255/', '', '保存会员页', 'merchantMemberDiyPageSave', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10279, 10252, '/10231/10234/10236/10252/', '', '等级列表', 'merchantMemberLevelList', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10280, 10252, '/10231/10234/10236/10252/', '', '等级详情', 'merchantMemberLevelDetail', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10281, 10252, '/10231/10234/10236/10252/', '', '添加等级', 'merchantMemberLevelCreate', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10282, 10252, '/10231/10234/10236/10252/', '', '编辑等级', 'merchantMemberLevelUpdate', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10283, 10252, '/10231/10234/10236/10252/', '', '删除等级', 'merchantMemberLevelDelete', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 10:28:31', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10284, 10254, '/10231/10237/10238/10254/', '', '套餐列表', 'merchantShoppingCreditsPackageList', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 12:58:27', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10286, 10254, '/10231/10237/10238/10254/', '', '套餐详情', 'merchantShoppingCreditsPackageDetail', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 12:58:27', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10288, 10254, '/10231/10237/10238/10254/', '', '添加套餐', 'merchantShoppingCreditsPackageCreate', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 12:58:27', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10290, 10254, '/10231/10237/10238/10254/', '', '编辑套餐', 'merchantShoppingCreditsPackageUpdate', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 12:58:27', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10292, 10254, '/10231/10237/10238/10254/', '', '删除套餐', 'merchantShoppingCreditsPackageDelete', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 12:58:27', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10294, 10254, '/10231/10237/10238/10254/', '', '套餐状态', 'merchantShoppingCreditsPackageStatus', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 12:58:27', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10296, 10326, '/10231/10237/10245/10326/', '', '充值订单', 'merchantShoppingCreditsOrderList', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 12:58:27', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10298, 10327, '/10231/10237/10246/10327/', '', '退款订单', 'merchantShoppingCreditsRefundList', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 12:58:27', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10300, 10327, '/10231/10237/10246/10327/', '', '退款详情', 'merchantShoppingCreditsRefundDetail', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 12:58:27', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10302, 10327, '/10231/10237/10246/10327/', '', '退款审核', 'merchantShoppingCreditsRefundAudit', '', 1, 1, 1, 0, '2026-08-12 10:28:31', '2026-08-12 12:58:27', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10326, 10245, '/10231/10237/10245/', '', '权限', '/member/recharge/order', '', 1, 1, 1, 0, '2026-08-12 12:58:27', '2026-08-12 12:58:27', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10327, 10246, '/10231/10237/10246/', '', '权限', '/member/recharge/refund', '', 1, 1, 1, 0, '2026-08-12 12:58:27', '2026-08-12 12:58:27', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10328, 5054, '/5054/', '', '平台客服', '/service/customer', '[]', 2, 1, 0, 1, '2026-09-01 10:39:22', '2026-09-01 10:39:30', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10329, 540, '/540/', '', '核销订单', '/order', '[]', 0, 1, 0, 1, '2026-09-02 11:28:12', '2026-09-02 11:28:11', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10330, 512, '/512/', '', '核销订单', '/order/cancellation', '[]', 0, 1, 1, 1, '2026-09-02 11:30:07', '2026-09-02 11:32:37', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10331, 512, '/512/', '', '预约管理', '/order/reservation', '[]', 0, 1, 1, 1, '2026-09-02 11:31:51', '2026-09-02 11:32:46', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10332, 0, '/', 'delete', '测试', '11', '[]', 0, 1, 0, 1, '2026-09-10 10:06:19', '2026-09-10 10:06:18', 1);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10333, 10229, '/515/537/10229/', '', '权限', '/systemForm/Basics/withdraw', '', 1, 1, 0, 0, '2026-09-20 10:18:00', '2026-09-20 10:18:00', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10334, 10217, '/5054/10328/10217/', '', '权限', '/systemForm/Basics/service', '', 1, 1, 0, 0, '2026-09-20 10:18:01', '2026-09-20 10:18:01', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10335, 10221, '/5054/10218/10221/', '', '权限', '/delivery/delivery_setting', '', 1, 1, 0, 0, '2026-09-20 10:18:08', '2026-09-20 10:18:08', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10336, 10226, '/5054/10218/10226/', '', '权限', '/delivery/personnel_review', '', 1, 1, 0, 0, '2026-09-20 10:18:10', '2026-09-20 10:18:10', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10337, 10219, '/5054/10218/10219/', '', '权限', '/delivery/personnel_manage', '', 1, 1, 0, 0, '2026-09-20 10:18:11', '2026-09-20 10:18:10', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10338, 7649, '/9492/6370/1303/7649/', '', '分账商户申请统计', 'systemMerchantApplymentsTitle', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10339, 10333, '/515/537/10229/10333/', '', '编辑配置信息', 'configSave', 'withdraw', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10340, 10334, '/5054/10328/10217/10334/', '', '编辑配置信息', 'configSave', 'service', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10341, 10335, '/5054/10218/10221/10335/', '', '平台配送设置信息', 'systemPlatformDeliveryConfigSettings', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10342, 10335, '/5054/10218/10221/10335/', '', '更新平台配送设置', 'systemPlatformDeliveryConfigUpdate', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10343, 7691, '/110/9360/5124/1653/1655/7691/', '', '平台配送订单列表', 'systemDeliveryOrderManageLst', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10344, 7691, '/110/9360/5124/1653/1655/7691/', '', '平台配送订单统计', 'systemDeliveryOrderManageTitle', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10345, 7691, '/110/9360/5124/1653/1655/7691/', '', '平台配送订单批量派单', 'systemDeliveryOrderBatchDispatch', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10346, 7691, '/110/9360/5124/1653/1655/7691/', '', '平台配送订单批量确认送达', 'systemDeliveryOrderBatchConfirm', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10347, 7691, '/110/9360/5124/1653/1655/7691/', '', '平台配送派单', 'systemDeliveryOrderDispatch', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10348, 7691, '/110/9360/5124/1653/1655/7691/', '', '平台配送改派', 'systemDeliveryOrderUpdateDispatch', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10349, 7691, '/110/9360/5124/1653/1655/7691/', '', '平台配送确认送达', 'systemDeliveryOrderConfirm', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10350, 10336, '/5054/10218/10226/10336/', '', '配送员申请列表', 'systemDeliveryServiceApplyLst', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10351, 10336, '/5054/10218/10226/10336/', '', '配送员申请统计', 'systemDeliveryServiceApplyTitle', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10352, 10336, '/5054/10218/10226/10336/', '', '配送员申请详情', 'systemDeliveryServiceApplyDetail', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10353, 10336, '/5054/10218/10226/10336/', '', '审核配送员申请', 'systemDeliveryServiceApplyAudit', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10354, 10337, '/5054/10218/10219/10337/', '', '配送员列表', 'systemDeliveryServiceLst', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10355, 10337, '/5054/10218/10219/10337/', '', '配送员详情', 'systemDeliveryServiceDetail', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10356, 10337, '/5054/10218/10219/10337/', '', '配送员配送订单', 'systemDeliveryServiceOrderList', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10357, 10337, '/5054/10218/10219/10337/', '', '配送员提现成功记录', 'systemDeliveryServiceWithdrawSuccessList', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10358, 10337, '/5054/10218/10219/10337/', '', '配送员统计列表', 'systemDeliveryServiceStatisticsList', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10359, 10337, '/5054/10218/10219/10337/', '', '添加配送员', 'systemDeliveryServiceCreate', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10360, 10337, '/5054/10218/10219/10337/', '', '编辑配送员', 'systemDeliveryServiceUpdate', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10361, 10337, '/5054/10218/10219/10337/', '', '修改配送员接单状态', 'systemDeliveryServiceStatus', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10362, 10337, '/5054/10218/10219/10337/', '', '修改配送员状态', 'systemDeliveryServiceOpen', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10363, 10337, '/5054/10218/10219/10337/', '', '删除配送员', 'systemDeliveryServiceDelete', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10364, 7772, '/540/542/7772/', '', '退款单状态统计', 'systemRefundOrderTitle', '', 1, 1, 0, 0, '2026-09-20 10:19:32', '2026-09-20 10:19:32', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10365, 8554, '/525/1102/8554/', '', '统计', 'merchantOrderReceiptTitle', '', 1, 1, 1, 0, '2026-09-20 10:24:30', '2026-09-20 10:24:30', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10366, 9892, '9330/9558/9892/', '', '配送员详情', 'merchantDeliveryServiceDetail', '', 1, 1, 1, 0, '2026-09-20 10:24:30', '2026-09-20 10:24:30', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10367, 9892, '9330/9558/9892/', '', '配送员配送订单', 'merchantDeliveryServiceOrderList', '', 1, 1, 1, 0, '2026-09-20 10:24:30', '2026-09-20 10:24:30', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10368, 9892, '9330/9558/9892/', '', '配送员提现成功记录', 'merchantDeliveryServiceWithdrawSuccessList', '', 1, 1, 1, 0, '2026-09-20 10:24:30', '2026-09-20 10:24:30', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10369, 9892, '9330/9558/9892/', '', '修改状态', 'merchantDeliveryServiceOpen', '', 1, 1, 1, 0, '2026-09-20 10:24:30', '2026-09-20 10:24:30', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10370, 8567, '9332/1651/8567/', '', '商户配送订单列表', 'merchantDeliveryOrderManageLst', '', 1, 1, 1, 0, '2026-09-20 10:24:30', '2026-09-20 10:24:30', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10371, 8567, '9332/1651/8567/', '', '商户配送订单统计', 'merchantDeliveryOrderManageTitle', '', 1, 1, 1, 0, '2026-09-20 10:24:30', '2026-09-20 10:24:30', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10372, 8567, '9332/1651/8567/', '', '商户配送订单批量派单', 'merchantDeliveryOrderBatchDispatch', '', 1, 1, 1, 0, '2026-09-20 10:24:30', '2026-09-20 10:24:30', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10373, 8567, '9332/1651/8567/', '', '商户配送订单批量确认送达', 'merchantDeliveryOrderBatchConfirm', '', 1, 1, 1, 0, '2026-09-20 10:24:30', '2026-09-20 10:24:30', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10374, 10248, '/10231/10232/10248/', '', '统计', 'merchantMemberStatisticsBase', '', 1, 1, 1, 0, '2026-09-20 10:24:30', '2026-09-20 10:24:30', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10375, 10248, '/10231/10232/10248/', '', '等级统计', 'merchantMemberStatisticsLevel', '', 1, 1, 1, 0, '2026-09-20 10:24:30', '2026-09-20 10:24:30', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10376, 10248, '/10231/10232/10248/', '', '渠道统计', 'merchantMemberStatisticsChannel', '', 1, 1, 1, 0, '2026-09-20 10:24:30', '2026-09-20 10:24:30', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10377, 10248, '/10231/10232/10248/', '', '会员趋势', 'merchantMemberStatisticsMemberTrend', '', 1, 1, 1, 0, '2026-09-20 10:24:30', '2026-09-20 10:24:30', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10378, 10248, '/10231/10232/10248/', '', '消费趋势', 'merchantMemberStatisticsConsumeTrend', '', 1, 1, 1, 0, '2026-09-20 10:24:30', '2026-09-20 10:24:30', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10379, 10249, '/10231/10233/10249/', '', '会员导出', 'merchantMemberCustomerExport', '', 1, 1, 1, 0, '2026-09-20 10:24:30', '2026-09-20 10:24:30', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10380, 10327, '/10231/10237/10246/10327/', '', '退款统计', 'merchantShoppingCreditsRefundStatistics', '', 1, 1, 1, 0, '2026-09-20 10:24:30', '2026-09-20 10:24:30', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10381, 8595, '/512/528/8595/', '', '状态统计', 'merchantStoreRefundOrderTitle', '', 1, 1, 1, 0, '2026-09-20 10:24:30', '2026-09-20 10:24:30', 0);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10382, 9694, '/9688/9690/9694/', '', '退款单状态统计', 'systemRefundOrderTitle', '', 1, 1, 0, 0, '2026-09-20 10:25:32', '2026-09-20 10:25:32', 1);

INSERT INTO `eb_system_menu` (`menu_id`, `pid`, `path`, `icon`, `menu_name`, `route`, `params`, `sort`, `is_show`, `is_mer`, `is_menu`, `create_time`, `update_time`, `is_agent`) VALUES (10383, 10064, '/10021/10023/10064/', '', '退款单状态统计', 'systemRefundOrderTitle', '', 1, 1, 0, 0, '2026-09-20 10:26:35', '2026-09-20 10:26:35', 2);

UPDATE `eb_system_menu` SET `pid` = 95, `path` = '/95/', `icon` = '', `menu_name` = '商品评价', `route` = '/product/reviews', `params` = '[]', `sort` = 0, `is_show` = 1, `is_mer` = 1, `is_menu` = 1, `create_time` = '2020-06-30 02:34:52', `update_time` = '2026-09-02 11:33:23', `is_agent` = 0 WHERE `menu_id` = 544;

UPDATE `eb_system_menu` SET `pid` = 10329, `path` = '/540/10329/', `icon` = '', `menu_name` = '到店自提订单', `route` = '/order/cancellation', `params` = '[]', `sort` = 0, `is_show` = 1, `is_mer` = 0, `is_menu` = 1, `create_time` = '2020-08-16 23:26:34', `update_time` = '2026-09-02 11:29:22', `is_agent` = 0 WHERE `menu_id` = 784;

UPDATE `eb_system_menu` SET `pid` = 10330, `path` = '/512/10330/', `icon` = '', `menu_name` = '到店自提订单', `route` = '/order/cancellation', `params` = '[]', `sort` = 125, `is_show` = 1, `is_mer` = 1, `is_menu` = 1, `create_time` = '2020-08-17 07:29:21', `update_time` = '2026-09-02 11:30:58', `is_agent` = 0 WHERE `menu_id` = 789;

UPDATE `eb_system_menu` SET `pid` = 0, `path` = '/', `icon` = 's-open', `menu_name` = '装修', `route` = '/theme', `params` = '[]', `sort` = 95, `is_show` = 1, `is_mer` = 0, `is_menu` = 1, `create_time` = '2022-03-11 18:10:21', `update_time` = '2026-09-14 14:09:15', `is_agent` = 0 WHERE `menu_id` = 1665;

UPDATE `eb_system_menu` SET `pid` = 10328, `path` = '/5054/10328/', `icon` = '', `menu_name` = '客服自动回复', `route` = '/systemForm/customer_keyword', `params` = '[]', `sort` = 0, `is_show` = 1, `is_mer` = 0, `is_menu` = 1, `create_time` = '2022-03-20 18:15:27', `update_time` = '2026-09-01 10:39:49', `is_agent` = 0 WHERE `menu_id` = 1668;

UPDATE `eb_system_menu` SET `pid` = 0, `path` = '/', `icon` = 's-custom', `menu_name` = '员工', `route` = '/service', `params` = '[]', `sort` = 94, `is_show` = 1, `is_mer` = 0, `is_menu` = 1, `create_time` = '2022-03-25 19:42:06', `update_time` = '2026-09-14 14:08:52', `is_agent` = 0 WHERE `menu_id` = 5054;

UPDATE `eb_system_menu` SET `pid` = 10328, `path` = '/5054/10328/', `icon` = '', `menu_name` = '客服列表', `route` = '/service/customer/list', `params` = '[]', `sort` = 0, `is_show` = 1, `is_mer` = 0, `is_menu` = 1, `create_time` = '2022-03-26 01:50:56', `update_time` = '2026-09-01 10:40:05', `is_agent` = 0 WHERE `menu_id` = 5088;

UPDATE `eb_system_menu` SET `pid` = 784, `path` = '/540/10329/784/', `icon` = '', `menu_name` = '权限', `route` = '/order/cancellation', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 0, `is_menu` = 0, `create_time` = '2022-05-17 17:34:45', `update_time` = '2026-09-02 11:28:31', `is_agent` = 0 WHERE `menu_id` = 7771;

UPDATE `eb_system_menu` SET `pid` = 5088, `path` = '/5054/10328/5088/', `icon` = '', `menu_name` = '权限', `route` = '/service/customer/list', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 0, `is_menu` = 0, `create_time` = '2022-05-17 17:34:45', `update_time` = '2026-09-01 10:40:05', `is_agent` = 0 WHERE `menu_id` = 7791;

UPDATE `eb_system_menu` SET `pid` = 1668, `path` = '/5054/10328/1668/', `icon` = '', `menu_name` = '权限', `route` = '/systemForm/customer_keyword', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 0, `is_menu` = 0, `create_time` = '2022-05-17 17:34:45', `update_time` = '2026-09-01 10:39:49', `is_agent` = 0 WHERE `menu_id` = 7792;

UPDATE `eb_system_menu` SET `pid` = 7771, `path` = '/540/10329/784/7771/', `icon` = '', `menu_name` = '核销', `route` = 'systemOrderTakeStat', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 0, `is_menu` = 0, `create_time` = '2022-05-17 17:34:46', `update_time` = '2026-09-02 11:28:31', `is_agent` = 0 WHERE `menu_id` = 8318;

UPDATE `eb_system_menu` SET `pid` = 7771, `path` = '/540/10329/784/7771/', `icon` = '', `menu_name` = '核销订单', `route` = 'systemTakeOrderLst', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 0, `is_menu` = 0, `create_time` = '2022-05-18 01:34:46', `update_time` = '2026-09-02 11:28:31', `is_agent` = 0 WHERE `menu_id` = 8319;

UPDATE `eb_system_menu` SET `pid` = 7771, `path` = '/540/10329/784/7771/', `icon` = '', `menu_name` = '头部统计', `route` = 'systemTakeOrderTitle', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 0, `is_menu` = 0, `create_time` = '2022-05-17 17:34:46', `update_time` = '2026-09-02 11:28:31', `is_agent` = 0 WHERE `menu_id` = 8320;

UPDATE `eb_system_menu` SET `pid` = 7791, `path` = '/5054/10328/5088/7791/', `icon` = '', `menu_name` = '列表', `route` = 'adminServiceLst', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 0, `is_menu` = 0, `create_time` = '2022-05-17 17:34:46', `update_time` = '2026-09-01 10:40:05', `is_agent` = 0 WHERE `menu_id` = 8396;

UPDATE `eb_system_menu` SET `pid` = 7791, `path` = '/5054/10328/5088/7791/', `icon` = '', `menu_name` = '登录', `route` = 'adminServiceLogin', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 0, `is_menu` = 0, `create_time` = '2022-05-17 17:34:46', `update_time` = '2026-09-01 10:40:05', `is_agent` = 0 WHERE `menu_id` = 8397;

UPDATE `eb_system_menu` SET `pid` = 7791, `path` = '/5054/10328/5088/7791/', `icon` = '', `menu_name` = '添加', `route` = 'adminServiceCreate', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 0, `is_menu` = 0, `create_time` = '2022-05-17 17:34:46', `update_time` = '2026-09-01 10:40:05', `is_agent` = 0 WHERE `menu_id` = 8398;

UPDATE `eb_system_menu` SET `pid` = 7791, `path` = '/5054/10328/5088/7791/', `icon` = '', `menu_name` = '编辑', `route` = 'adminServiceUpdate', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 0, `is_menu` = 0, `create_time` = '2022-05-17 17:34:46', `update_time` = '2026-09-01 10:40:05', `is_agent` = 0 WHERE `menu_id` = 8399;

UPDATE `eb_system_menu` SET `pid` = 7791, `path` = '/5054/10328/5088/7791/', `icon` = '', `menu_name` = '修改状态', `route` = 'adminServiceSwitchStatus', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 0, `is_menu` = 0, `create_time` = '2022-05-17 17:34:46', `update_time` = '2026-09-01 10:40:05', `is_agent` = 0 WHERE `menu_id` = 8400;

UPDATE `eb_system_menu` SET `pid` = 7791, `path` = '/5054/10328/5088/7791/', `icon` = '', `menu_name` = '删除', `route` = 'adminServiceDelete', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 0, `is_menu` = 0, `create_time` = '2022-05-17 17:34:46', `update_time` = '2026-09-01 10:40:05', `is_agent` = 0 WHERE `menu_id` = 8401;

UPDATE `eb_system_menu` SET `pid` = 7791, `path` = '/5054/10328/5088/7791/', `icon` = '', `menu_name` = '客服的全部用户 ', `route` = 'adminServiceServiceUserList', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 0, `is_menu` = 0, `create_time` = '2022-05-17 17:34:46', `update_time` = '2026-09-01 10:40:05', `is_agent` = 0 WHERE `menu_id` = 8402;

UPDATE `eb_system_menu` SET `pid` = 7791, `path` = '/5054/10328/5088/7791/', `icon` = '', `menu_name` = '用户与客服聊天记录', `route` = 'adminServiceServiceUserLogLst', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 0, `is_menu` = 0, `create_time` = '2022-05-17 17:34:46', `update_time` = '2026-09-01 10:40:05', `is_agent` = 0 WHERE `menu_id` = 8403;

UPDATE `eb_system_menu` SET `pid` = 7791, `path` = '/5054/10328/5088/7791/', `icon` = '', `menu_name` = '客服的聊天用户列表', `route` = 'adminServiceServiceMerchantUserList', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 0, `is_menu` = 0, `create_time` = '2022-05-17 17:34:46', `update_time` = '2026-09-01 10:40:05', `is_agent` = 0 WHERE `menu_id` = 8404;

UPDATE `eb_system_menu` SET `pid` = 7791, `path` = '/5054/10328/5088/7791/', `icon` = '', `menu_name` = '用户与商户聊天记录', `route` = 'adminServiceMerchantUserLogLst', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 0, `is_menu` = 0, `create_time` = '2022-05-17 17:34:46', `update_time` = '2026-09-01 10:40:05', `is_agent` = 0 WHERE `menu_id` = 8405;

UPDATE `eb_system_menu` SET `pid` = 7792, `path` = '/5054/10328/1668/7792/', `icon` = '', `menu_name` = '列表', `route` = 'adminServiceReplyLst', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 0, `is_menu` = 0, `create_time` = '2022-05-17 17:34:46', `update_time` = '2026-09-01 10:39:49', `is_agent` = 0 WHERE `menu_id` = 8406;

UPDATE `eb_system_menu` SET `pid` = 7792, `path` = '/5054/10328/1668/7792/', `icon` = '', `menu_name` = '添加', `route` = 'adminServiceReplyCreate', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 0, `is_menu` = 0, `create_time` = '2022-05-17 17:34:46', `update_time` = '2026-09-01 10:39:49', `is_agent` = 0 WHERE `menu_id` = 8407;

UPDATE `eb_system_menu` SET `pid` = 7792, `path` = '/5054/10328/1668/7792/', `icon` = '', `menu_name` = '编辑', `route` = 'adminServiceReplyUpdate', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 0, `is_menu` = 0, `create_time` = '2022-05-17 17:34:46', `update_time` = '2026-09-01 10:39:49', `is_agent` = 0 WHERE `menu_id` = 8408;

UPDATE `eb_system_menu` SET `pid` = 7792, `path` = '/5054/10328/1668/7792/', `icon` = '', `menu_name` = '切换状态', `route` = 'adminServiceReplyStatus', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 0, `is_menu` = 0, `create_time` = '2022-05-17 17:34:46', `update_time` = '2026-09-01 10:39:49', `is_agent` = 0 WHERE `menu_id` = 8409;

UPDATE `eb_system_menu` SET `pid` = 7792, `path` = '/5054/10328/1668/7792/', `icon` = '', `menu_name` = '删除', `route` = 'adminServiceReplyDelete', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 0, `is_menu` = 0, `create_time` = '2022-05-17 17:34:46', `update_time` = '2026-09-01 10:39:49', `is_agent` = 0 WHERE `menu_id` = 8410;

UPDATE `eb_system_menu` SET `pid` = 789, `path` = '/512/10330/789/', `icon` = '', `menu_name` = '权限', `route` = '/order/cancellation', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 1, `is_menu` = 0, `create_time` = '2022-05-17 17:34:47', `update_time` = '2026-09-02 11:30:58', `is_agent` = 0 WHERE `menu_id` = 8594;

UPDATE `eb_system_menu` SET `pid` = 544, `path` = '/95/544/', `icon` = '', `menu_name` = '权限', `route` = '/product/reviews', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 1, `is_menu` = 0, `create_time` = '2022-05-18 01:34:47', `update_time` = '2026-09-02 11:32:16', `is_agent` = 0 WHERE `menu_id` = 8602;

UPDATE `eb_system_menu` SET `pid` = 544, `path` = '/95/544/', `icon` = '', `menu_name` = '附加权限', `route` = 'append_/product/reviews', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 1, `is_menu` = 0, `create_time` = '2022-05-18 01:34:47', `update_time` = '2026-09-02 11:32:16', `is_agent` = 0 WHERE `menu_id` = 8603;

UPDATE `eb_system_menu` SET `pid` = 8594, `path` = '/512/10330/789/8594/', `icon` = '', `menu_name` = '统计', `route` = 'merchantStoreOrderTakeTitle', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 1, `is_menu` = 0, `create_time` = '2022-05-17 17:34:47', `update_time` = '2026-09-02 11:30:58', `is_agent` = 0 WHERE `menu_id` = 8842;

UPDATE `eb_system_menu` SET `pid` = 8594, `path` = '/512/10330/789/8594/', `icon` = '', `menu_name` = '列表', `route` = 'merchantStoreTakeOrderLst', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 1, `is_menu` = 0, `create_time` = '2022-05-17 17:34:47', `update_time` = '2026-09-02 11:30:58', `is_agent` = 0 WHERE `menu_id` = 8843;

UPDATE `eb_system_menu` SET `pid` = 8602, `path` = '/95/544/8602/', `icon` = '', `menu_name` = '列表', `route` = 'merchantProductReplyLst', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 1, `is_menu` = 0, `create_time` = '2022-05-18 01:34:47', `update_time` = '2026-09-02 11:32:16', `is_agent` = 0 WHERE `menu_id` = 8887;

UPDATE `eb_system_menu` SET `pid` = 8602, `path` = '/95/544/8602/', `icon` = '', `menu_name` = '回复表单', `route` = 'merchantProductReplyForm', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 1, `is_menu` = 0, `create_time` = '2022-05-18 01:34:47', `update_time` = '2026-09-02 11:32:16', `is_agent` = 0 WHERE `menu_id` = 8888;

UPDATE `eb_system_menu` SET `pid` = 8602, `path` = '/95/544/8602/', `icon` = '', `menu_name` = '回复', `route` = 'merchantProductReplyReply', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 1, `is_menu` = 0, `create_time` = '2022-05-18 01:34:47', `update_time` = '2026-09-02 11:32:16', `is_agent` = 0 WHERE `menu_id` = 8889;

UPDATE `eb_system_menu` SET `pid` = 8602, `path` = '/95/544/8602/', `icon` = '', `menu_name` = '排序', `route` = 'merchantProductReplySort', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 1, `is_menu` = 0, `create_time` = '2022-05-18 01:34:47', `update_time` = '2026-09-02 11:32:16', `is_agent` = 0 WHERE `menu_id` = 8890;

UPDATE `eb_system_menu` SET `pid` = 8603, `path` = '/95/544/8603/', `icon` = '', `menu_name` = '上传图片', `route` = 'merchantUploadImage', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 1, `is_menu` = 0, `create_time` = '2022-05-18 01:34:47', `update_time` = '2026-09-02 11:32:16', `is_agent` = 0 WHERE `menu_id` = 8891;

UPDATE `eb_system_menu` SET `pid` = 8603, `path` = '/95/544/8603/', `icon` = '', `menu_name` = '图片列表', `route` = 'merchantAttachmentLst', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 1, `is_menu` = 0, `create_time` = '2022-05-18 01:34:47', `update_time` = '2026-09-02 11:32:16', `is_agent` = 0 WHERE `menu_id` = 8892;

UPDATE `eb_system_menu` SET `pid` = 10331, `path` = '/512/10331/', `icon` = '', `menu_name` = '预约设置', `route` = '/product/reservation', `params` = '[]', `sort` = 116, `is_show` = 1, `is_mer` = 1, `is_menu` = 1, `create_time` = '2025-04-24 17:26:25', `update_time` = '2026-09-02 11:32:07', `is_agent` = 0 WHERE `menu_id` = 9405;

UPDATE `eb_system_menu` SET `pid` = 10331, `path` = '/512/10331/', `icon` = '', `menu_name` = '预约日历', `route` = '/order/reservation', `params` = '[]', `sort` = 120, `is_show` = 1, `is_mer` = 1, `is_menu` = 1, `create_time` = '2025-05-15 09:40:30', `update_time` = '2026-09-02 11:31:59', `is_agent` = 0 WHERE `menu_id` = 9406;

UPDATE `eb_system_menu` SET `pid` = 9406, `path` = '/512/10331/9406/', `icon` = '', `menu_name` = '权限', `route` = '/order/reservation', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 1, `is_menu` = 0, `create_time` = '2025-06-04 14:40:44', `update_time` = '2026-09-02 11:31:59', `is_agent` = 0 WHERE `menu_id` = 9418;

UPDATE `eb_system_menu` SET `pid` = 9418, `path` = '/512/10331/9406/9418/', `icon` = '', `menu_name` = '预约日历', `route` = 'merchantReservationServiceList', `params` = '', `sort` = 1, `is_show` = 1, `is_mer` = 1, `is_menu` = 0, `create_time` = '2025-06-04 14:41:01', `update_time` = '2026-09-02 11:31:59', `is_agent` = 0 WHERE `menu_id` = 9439;

UPDATE `eb_system_menu` SET `pid` = 9688, `path` = '/9688/', `icon` = '', `menu_name` = '核销订单', `route` = '/order/cancellation', `params` = '[]', `sort` = 0, `is_show` = 1, `is_mer` = 0, `is_menu` = 1, `create_time` = '2025-12-22 09:54:30', `update_time` = '2026-07-27 09:53:03', `is_agent` = 1 WHERE `menu_id` = 9691;

UPDATE `eb_system_menu` SET `pid` = 10021, `path` = '/10021/', `icon` = '', `menu_name` = '核销订单', `route` = '/order/cancellation', `params` = '[]', `sort` = 0, `is_show` = 1, `is_mer` = 0, `is_menu` = 1, `create_time` = '2026-01-31 11:37:04', `update_time` = '2026-07-27 09:48:17', `is_agent` = 2 WHERE `menu_id` = 10024;

INSERT INTO `eb_system_notice_config` (`notice_config_id`, `notice_title`, `const_key`, `notice_info`, `notice_sys`, `notice_sms`, `notice_wechat`, `wechat_tempkey`, `wechat_content`, `wechat_tempid`, `notice_routine`, `routine_tempkey`, `routine_content`, `routine_tempid`, `type`, `sms_tempid`, `sms_ali_tempid`, `sms_content`, `create_time`, `update_time`, `kid`) VALUES (36, '配送订单通知', 'DELIVERY_ORDER_NOTICE', '配送订单给配送员提醒', -1, -1, 1, '55459', '客户地址{{thing5.DATA}}\n商品名称{{thing8.DATA}}\n结算金额{{amount27.DATA}}\n配送日期{{time18.DATA}}\n门店名称{{thing16.DATA}}', NULL, -1, NULL, '', NULL, 0, NULL, NULL, NULL, '2026-09-17 15:20:01', '2026-09-17 15:20:01', '0');

UPDATE `eb_system_notice_config` SET `notice_title` = '订单发货通知', `const_key` = 'DELIVER_GOODS_CODE', `notice_info` = '发货给用户的提醒', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = 1, `wechat_tempkey` = '42984', `wechat_content` = '订单编号{{character_string2.DATA}}\r\n商品名称{{thing4.DATA}}\r\n快递公司{{thing13.DATA}}\r\n快递单号{{character_string14.DATA}}\r\n发货时间{{time12.DATA}}', `wechat_tempid` = 'AJRS_HlBgYWtj4oLn1Fgl_FD-rHt10ZrBG-8jyNIjjw', `notice_routine` = 1, `routine_tempkey` = '1458', `routine_content` = '快递单号{{character_string2.DATA}}\n快递公司{{thing1.DATA}}\n发货时间{{time3.DATA}}\n订单商品{{thing5.DATA}}', `routine_tempid` = 'JlBgvN3Y1Q7uivE7WkgpgZsWVMFA7bQLHKbpT72QZig', `type` = 0, `sms_tempid` = '520269', `sms_ali_tempid` = NULL, `sms_content` = '亲爱的用户${nickname}您的商品${store_name}，订单号${order_id}已发货，请注意查收！', `create_time` = '2021-11-18 19:56:53', `update_time` = '2026-09-17 11:58:04', `kid` = '[2,1,3,5]' WHERE `notice_config_id` = 1;

UPDATE `eb_system_notice_config` SET `notice_title` = '用户下单成功通知', `const_key` = 'ORDER_CREATE', `notice_info` = '创建订单给商户通知', `notice_sys` = -1, `notice_sms` = -1, `notice_wechat` = 1, `wechat_tempkey` = '46624', `wechat_content` = '订单号{{character_string1.DATA}}\r\n商品名称{{thing2.DATA}}\r\n订单金额{{amount3.DATA}}\r\n联系方式{{phone_number5.DATA}}\r\n下单时间{{time9.DATA}}', `wechat_tempid` = 'JWSXKNnIojSUzNlCE5A46dcrAZP5J4qcM3tYDC4vDWU', `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 1, `sms_tempid` = NULL, `sms_ali_tempid` = NULL, `sms_content` = NULL, `create_time` = '2021-11-18 20:23:21', `update_time` = '2026-09-17 11:58:03', `kid` = '0' WHERE `notice_config_id` = 2;

UPDATE `eb_system_notice_config` SET `notice_title` = '订单已签收通知', `const_key` = 'ORDER_TAKE_SUCCESS', `notice_info` = '确认收货给用户发送短信提醒', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = 1, `wechat_tempkey` = '42985', `wechat_content` = '订单编号{{character_string2.DATA}}\r\n商品名称{{thing4.DATA}}\r\n订单金额{{amount9.DATA}}\r\n商品数量{{number5.DATA}}\r\n签收时间{{character_string7.DATA}}', `wechat_tempid` = 'gb0RfKp3KDXK98acAzP868w8kccf-9N1Dm8UxDdvgIU', `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 0, `sms_tempid` = '520271', `sms_ali_tempid` = NULL, `sms_content` = '亲，您的订单${order_id},商品${store_name}已确认收货,感谢您的光临！', `create_time` = '2021-11-18 22:17:50', `update_time` = '2026-09-17 11:58:03', `kid` = '0' WHERE `notice_config_id` = 3;

UPDATE `eb_system_notice_config` SET `notice_title` = '订单支付成功通知', `const_key` = 'ORDER_PAY_SUCCESS', `notice_info` = '用户支付成功提醒', `notice_sys` = 1, `notice_sms` = 0, `notice_wechat` = 1, `wechat_tempkey` = '43216', `wechat_content` = '订单号{{character_string2.DATA}}\r\n商品名称{{thing3.DATA}}\r\n支付金额{{amount5.DATA}}\r\n下单时间{{time4.DATA}}', `wechat_tempid` = 'Z_Xr5n4i3brA_dyIWpjsFzEYHgeHNCpmLycf5SkWGdg', `notice_routine` = 1, `routine_tempkey` = '1927', `routine_content` = '付款单号{{character_string1.DATA}}\n付款金额{{amount2.DATA}}\n付款时间{{date3.DATA}}\n订单金额{{amount5.DATA}}', `routine_tempid` = '0XsZ3x-n6O7kKmNImBM1NqDRCAv46-PJVB4H_feqPHI', `type` = 0, `sms_tempid` = '520268', `sms_ali_tempid` = NULL, `sms_content` = '您购买的商品已支付成功，支付金额${pay_price}元，订单号${order_id},感谢您的光临！', `create_time` = '2021-11-18 22:32:52', `update_time` = '2026-09-17 11:58:06', `kid` = '[1,2,3,5]' WHERE `notice_config_id` = 4;

UPDATE `eb_system_notice_config` SET `notice_title` = '改价提醒', `const_key` = 'PRICE_REVISION_CODE', `notice_info` = '改价提醒', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = -1, `wechat_tempkey` = NULL, `wechat_content` = '', `wechat_tempid` = NULL, `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 0, `sms_tempid` = '528288', `sms_ali_tempid` = NULL, `sms_content` = '您的订单${order_id}，实际支付金额已被修改为${pay_price}。', `create_time` = '2021-11-18 22:33:31', `update_time` = '2026-07-16 17:46:00', `kid` = '0' WHERE `notice_config_id` = 5;

UPDATE `eb_system_notice_config` SET `notice_title` = '提醒付款通知', `const_key` = 'ORDER_PAY_FALSE', `notice_info` = '订单关闭前提醒付款通知', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = -1, `wechat_tempkey` = NULL, `wechat_content` = '', `wechat_tempid` = NULL, `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 0, `sms_tempid` = '528116', `sms_ali_tempid` = NULL, `sms_content` = '您有未付款订单,订单号为:${order_id}，商品数量有限，请及时付款。', `create_time` = '2021-11-18 22:34:21', `update_time` = '2026-07-16 17:46:02', `kid` = '0' WHERE `notice_config_id` = 6;

UPDATE `eb_system_notice_config` SET `notice_title` = '退货退款申请结果通知', `const_key` = 'REFUND_FAIL_CODE', `notice_info` = '商家拒绝退款给用户提醒', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = 1, `wechat_tempkey` = '46232', `wechat_content` = '订单编号{{character_string8.DATA}}\r\n申请类型{{phrase3.DATA}}\r\n处理结果{{thing6.DATA}}\r\n退款商品{{thing4.DATA}}\r\n退款金额{{amount5.DATA}}', `wechat_tempid` = '43-N90sjMNUUIHk3nnu87tbHfoJPfIarvkHw2dr8w2o', `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 0, `sms_tempid` = '536112', `sms_ali_tempid` = NULL, `sms_content` = '您的订单${order_id},商品${store_name}商家拒绝退款，可与商家沟通处理。', `create_time` = '2021-11-18 22:35:12', `update_time` = '2026-09-17 11:58:04', `kid` = '0' WHERE `notice_config_id` = 7;

UPDATE `eb_system_notice_config` SET `notice_title` = '退货退款申请结果通知', `const_key` = 'REFUND_SUCCESS_CODE', `notice_info` = '商家同意退款给用户提醒', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = 1, `wechat_tempkey` = '46232', `wechat_content` = '订单编号{{character_string8.DATA}}\r\n申请类型{{phrase3.DATA}}\r\n处理结果{{thing6.DATA}}\r\n退款商品{{thing4.DATA}}\r\n退款金额{{amount5.DATA}}', `wechat_tempid` = '43-N90sjMNUUIHk3nnu87vXLGZvh9pSUdqM5421TnuE', `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 0, `sms_tempid` = '536113', `sms_ali_tempid` = NULL, `sms_content` = '您的订单${order_id},商品${store_name}商家已同意退款，具体可查看商城订单。', `create_time` = '2021-11-18 22:35:43', `update_time` = '2026-09-17 11:58:04', `kid` = '0' WHERE `notice_config_id` = 8;

UPDATE `eb_system_notice_config` SET `notice_title` = '退款成功通知', `const_key` = 'REFUND_CONFORM_CODE', `notice_info` = '退款成功给用户通知', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = 1, `wechat_tempkey` = '46622', `wechat_content` = '订单编号{{character_string1.DATA}}\r\n商品名称{{thing2.DATA}}\r\n退款金额{{amount3.DATA}}\r\n退款时间{{time5.DATA}}', `wechat_tempid` = 'cZjOlhiNYwNwhlDxkZxW7j4z27dcIs_hW1flY1xjfLY', `notice_routine` = 1, `routine_tempkey` = '1451', `routine_content` = '退款状态{{thing1.DATA}}\n退款商品{{thing2.DATA}}\n退款单号{{character_string6.DATA}}\n退款金额{{amount3.DATA}}\n备注{{thing13.DATA}}', `routine_tempid` = '2Q8E54llbH98crxHyELdTEYP33d_VVTAVy55Pm0BIfc', `type` = 0, `sms_tempid` = '536111', `sms_ali_tempid` = NULL, `sms_content` = '您的订单${order_id},商品${store_name}商家已退款，请注意查收！', `create_time` = '2021-11-18 22:36:30', `update_time` = '2026-09-17 11:58:09', `kid` = '[1,2,6,3,13]' WHERE `notice_config_id` = 9;

UPDATE `eb_system_notice_config` SET `notice_title` = '订单支付成功通知', `const_key` = 'ADMIN_PAY_SUCCESS_CODE', `notice_info` = '订单支付成功通知给管理员通知', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = 1, `wechat_tempkey` = '43216', `wechat_content` = '订单号{{character_string2.DATA}}\r\n商品名称{{thing3.DATA}}\r\n支付金额{{amount5.DATA}}\r\n下单时间 {{time4.DATA}}', `wechat_tempid` = 'Z_Xr5n4i3brA_dyIWpjsF4FfLRH0oCP3ua3GrxHM4Ug', `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 1, `sms_tempid` = '520273', `sms_ali_tempid` = NULL, `sms_content` = '${admin_name}管理员，您有一笔已支付的订单待处理，订单号为${order_id}！', `create_time` = '2021-11-18 22:37:15', `update_time` = '2026-09-17 11:58:04', `kid` = '0' WHERE `notice_config_id` = 10;

UPDATE `eb_system_notice_config` SET `notice_title` = '退款通知', `const_key` = 'ADMIN_RETURN_GOODS_CODE', `notice_info` = '申请退款客服通知', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = 1, `wechat_tempkey` = '45762', `wechat_content` = '订单编号{{character_string10.DATA}}\r\n商品名称{{thing8.DATA}}\r\n退款金额{{amount2.DATA}}\r\n退款时间{{time3.DATA}}', `wechat_tempid` = 'K_JDfTLecJ8z0NhLPEk1RYoKgII8vqrYpLWSO4HQ0nE', `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 1, `sms_tempid` = '520274', `sms_ali_tempid` = NULL, `sms_content` = '${admin_name}管理员,您有一笔退款订单待处理，订单号${order_id}!', `create_time` = '2021-11-18 22:38:07', `update_time` = '2026-09-17 11:58:05', `kid` = '0' WHERE `notice_config_id` = 11;

UPDATE `eb_system_notice_config` SET `notice_title` = '订单已签收通知', `const_key` = 'ADMIN_TAKE_DELIVERY_CODE', `notice_info` = '确认收货给管理员通知', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = 1, `wechat_tempkey` = '42985', `wechat_content` = '订单编号{{character_string2.DATA}}\r\n商品名称{{thing4.DATA}}\r\n订单金额{{amount9.DATA}}\r\n商品数量{{number5.DATA}}\r\n签收时间{{character_string7.DATA}}', `wechat_tempid` = 'gb0RfKp3KDXK98acAzP86yyNcaQpfFqgzTiaPe507yg', `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 1, `sms_tempid` = '520422', `sms_ali_tempid` = NULL, `sms_content` = '{$admin_name}管理员,您有一笔订单已经确认收货，订单号{$order_id}!', `create_time` = '2021-11-18 22:39:03', `update_time` = '2026-09-17 11:58:05', `kid` = '0' WHERE `notice_config_id` = 12;

UPDATE `eb_system_notice_config` SET `notice_title` = '退货信息提醒', `const_key` = 'ADMIN_DELIVERY_CODE', `notice_info` = '退货信息提醒', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = -1, `wechat_tempkey` = NULL, `wechat_content` = '', `wechat_tempid` = NULL, `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 1, `sms_tempid` = '440415', `sms_ali_tempid` = NULL, `sms_content` = '${admin_name}管理员,您有一笔退款订单用户已发货，订单号${order_id}！', `create_time` = '2021-11-18 22:41:09', `update_time` = '2026-07-16 17:46:37', `kid` = '0' WHERE `notice_config_id` = 13;

UPDATE `eb_system_notice_config` SET `notice_title` = '预售尾款支付通知', `const_key` = 'PAY_PRESELL_CODE', `notice_info` = '预售尾款支付通知', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = -1, `wechat_tempkey` = NULL, `wechat_content` = '', `wechat_tempid` = NULL, `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 0, `sms_tempid` = '543128', `sms_ali_tempid` = NULL, `sms_content` = '您好，您于${date}支付定金的${product_name}商品，快去付尾款啦～', `create_time` = '2021-11-18 22:42:03', `update_time` = '2026-07-16 17:46:08', `kid` = '0' WHERE `notice_config_id` = 14;

UPDATE `eb_system_notice_config` SET `notice_title` = '直播审核通过主播通知', `const_key` = 'BROADCAST_ROOM_CODE', `notice_info` = '直播审核通过主播通知', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = -1, `wechat_tempkey` = NULL, `wechat_content` = '', `wechat_tempid` = NULL, `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 1, `sms_tempid` = '549311', `sms_ali_tempid` = NULL, `sms_content` = '微信号${wechat}，您好！您创建的直播间审核已通过，请于${date}之前在微信中搜索直播小程序进入直播间。', `create_time` = '2021-11-18 22:44:00', `update_time` = '2026-07-16 17:46:38', `kid` = '0' WHERE `notice_config_id` = 15;

UPDATE `eb_system_notice_config` SET `notice_title` = '入驻申请通过提醒', `const_key` = 'APPLY_MER_SUCCESS', `notice_info` = '入驻申请通过提醒', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = -1, `wechat_tempkey` = NULL, `wechat_content` = '', `wechat_tempid` = NULL, `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 1, `sms_tempid` = '544837', `sms_ali_tempid` = NULL, `sms_content` = '您好，您${date}提交的${mer}商户入驻申请已通过，商户账号：${phone}, 密码：${pwd}，请前往${site_name}商城查看。', `create_time` = '2021-11-18 22:44:41', `update_time` = '2026-07-16 17:46:40', `kid` = '0' WHERE `notice_config_id` = 16;

UPDATE `eb_system_notice_config` SET `notice_title` = '入驻申请未通过提醒', `const_key` = 'APPLY_MER_FAIL', `notice_info` = '入驻申请未通过提醒', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = -1, `wechat_tempkey` = NULL, `wechat_content` = '', `wechat_tempid` = NULL, `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 0, `sms_tempid` = '544838', `sms_ali_tempid` = NULL, `sms_content` = '您好，您${date}提交的${mer}商户入驻申请审核未通过，请前往{$site}商城—个人中心—商户入驻查看。', `create_time` = '2021-11-18 22:45:11', `update_time` = '2026-07-16 17:46:09', `kid` = '0' WHERE `notice_config_id` = 17;

UPDATE `eb_system_notice_config` SET `notice_title` = '直播未通过通知', `const_key` = 'BROADCAST_ROOM_FAIL', `notice_info` = '直播未通过通知', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = -1, `wechat_tempkey` = NULL, `wechat_content` = '', `wechat_tempid` = NULL, `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 1, `sms_tempid` = '549038', `sms_ali_tempid` = NULL, `sms_content` = '微信号 ${wechat}，您好，您创建的直播间审核未通过，请前往商户后台查看', `create_time` = '2021-11-18 22:45:41', `update_time` = '2026-07-16 17:46:40', `kid` = '0' WHERE `notice_config_id` = 18;

UPDATE `eb_system_notice_config` SET `notice_title` = '到货提醒通知', `const_key` = 'PRODUCT_INCREASE', `notice_info` = '到货提醒用户通知', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = -1, `wechat_tempkey` = '', `wechat_content` = '', `wechat_tempid` = NULL, `notice_routine` = 1, `routine_tempkey` = '5019', `routine_content` = '商品名称 {{thing1.DATA}}\n商品价格{{amount5.DATA}}\n温馨提示{{thing2.DATA}}', `routine_tempid` = 'tlfnKWUga8HAUHYn9w1dX8ieU-TwtO3atkc-zqSOGfM', `type` = 0, `sms_tempid` = '549146', `sms_ali_tempid` = NULL, `sms_content` = '亲，你想要的${product}商品已到货，请到${site}商城快去购买啦~', `create_time` = '2021-11-18 22:46:14', `update_time` = '2026-09-17 11:58:11', `kid` = '[1,5,2]' WHERE `notice_config_id` = 19;

UPDATE `eb_system_notice_config` SET `notice_title` = '积分即将到期提醒', `const_key` = 'INTEGRAL_INVALID', `notice_info` = '积分即将到期提醒', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = -1, `wechat_tempkey` = NULL, `wechat_content` = '', `wechat_tempid` = NULL, `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 0, `sms_tempid` = '550529', `sms_ali_tempid` = NULL, `sms_content` = '亲，您有${integral}积分即将在${date}到期，请尽快去${site}使用哈~', `create_time` = '2021-11-18 22:46:38', `update_time` = '2026-07-16 17:46:13', `kid` = '0' WHERE `notice_config_id` = 20;

UPDATE `eb_system_notice_config` SET `notice_title` = '账户资金变动提醒', `const_key` = 'USER_BALANCE_CHANGE', `notice_info` = '账户资金变动提醒', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = -1, `wechat_tempkey` = '', `wechat_content` = '', `wechat_tempid` = NULL, `notice_routine` = 1, `routine_tempkey` = '755', `routine_content` = '交易单号{{character_string1.DATA}}\n充值金额{{amount3.DATA}}\n赠送金额{{amount6.DATA}}\n充值时间{{date5.DATA}}\n', `routine_tempid` = '0kECXHo7QrYjZew0iLU-AxTnGDHbxooV0rXoO5fpqvg', `type` = 0, `sms_tempid` = '982180', `sms_ali_tempid` = NULL, `sms_content` = '您好，您于${date}在${store_name}商城${is_status}元，现账户余额为${number}元，祝您购物愉快！', `create_time` = '2021-11-19 00:48:12', `update_time` = '2026-09-17 11:58:14', `kid` = '[1,3,6,5]' WHERE `notice_config_id` = 21;

UPDATE `eb_system_notice_config` SET `notice_title` = '拼团成功', `const_key` = 'GROUP_BUYING_SUCCESS', `notice_info` = '拼团成功', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = -1, `wechat_tempkey` = '', `wechat_content` = '', `wechat_tempid` = NULL, `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 0, `sms_tempid` = '982178', `sms_ali_tempid` = NULL, `sms_content` = '${nickname}您好，您于${date}在${store_name}商城参加拼团活动已成功，详情请前往商城查询-我的订单。', `create_time` = '2021-11-19 01:27:24', `update_time` = '2026-07-16 17:46:14', `kid` = '0' WHERE `notice_config_id` = 23;

UPDATE `eb_system_notice_config` SET `notice_title` = '用户提现结果通知', `const_key` = 'EXTRACT_NOTICE', `notice_info` = '用户提现审核通知', `notice_sys` = 1, `notice_sms` = 0, `notice_wechat` = -1, `wechat_tempkey` = NULL, `wechat_content` = '', `wechat_tempid` = NULL, `notice_routine` = 1, `routine_tempkey` = '1470', `routine_content` = '提现状态{{thing1.DATA}}\n提现金额{{amount2.DATA}}\n提现账号{{thing3.DATA}}\n提现时间{{date4.DATA}}', `routine_tempid` = 'j2E-R1cVeE3x9A2Ykjp-1O8YEHQu-aaetjWqp8PxCfs', `type` = 0, `sms_tempid` = '982181', `sms_ali_tempid` = NULL, `sms_content` = '您好，您于${date}在${store_name}商城申请提现${number}元，系统审核${is_status}，详情请联系商城管理员。', `create_time` = '2021-11-21 17:34:41', `update_time` = '2026-09-17 11:58:16', `kid` = '[1,2,3,4]' WHERE `notice_config_id` = 25;

UPDATE `eb_system_notice_config` SET `notice_title` = '保证金退回申请通过通知', `const_key` = 'REFUND_MARGIN_SUCCESS', `notice_info` = '保证金退回申请通过给商户通知', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = -1, `wechat_tempkey` = NULL, `wechat_content` = '', `wechat_tempid` = NULL, `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 0, `sms_tempid` = '710327', `sms_ali_tempid` = NULL, `sms_content` = '${name}商户您好，您于${time}提交的保证金退回申请已审核通过，3-5个工作日保证金会原路返回，请留意查收！', `create_time` = '2022-04-15 17:34:41', `update_time` = '2026-07-16 17:46:16', `kid` = '0' WHERE `notice_config_id` = 26;

UPDATE `eb_system_notice_config` SET `notice_title` = '保证金退回申请未通过通知', `const_key` = 'REFUND_MARGIN_FAIL', `notice_info` = '保证金退回申请未通过给商户的通知', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = -1, `wechat_tempkey` = NULL, `wechat_content` = '', `wechat_tempid` = NULL, `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 0, `sms_tempid` = '710328', `sms_ali_tempid` = NULL, `sms_content` = '${name}商户您好，您于${time}提交的保证金退回申请审核未通过，请登录后台查看详情。', `create_time` = '2022-04-15 17:34:41', `update_time` = '2026-07-16 17:46:19', `kid` = '0' WHERE `notice_config_id` = 27;

UPDATE `eb_system_notice_config` SET `notice_title` = '短信验证码', `const_key` = 'VERIFICATION_CODE', `notice_info` = '短信验证码', `notice_sys` = -1, `notice_sms` = 1, `notice_wechat` = -1, `wechat_tempkey` = NULL, `wechat_content` = '', `wechat_tempid` = NULL, `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 0, `sms_tempid` = '538393', `sms_ali_tempid` = NULL, `sms_content` = '您的验证码是：${code}，有效期为5分钟。如非本人操作，可不予理会。', `create_time` = '2022-06-05 17:34:41', `update_time` = '2026-07-16 17:46:21', `kid` = '0' WHERE `notice_config_id` = 28;

UPDATE `eb_system_notice_config` SET `notice_title` = '商户申请分账通过', `const_key` = 'APPLYMENTS_SUCCESS', `notice_info` = '开启分账商户申请分账通过短息提醒', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = -1, `wechat_tempkey` = NULL, `wechat_content` = '', `wechat_tempid` = NULL, `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 0, `sms_tempid` = '550526', `sms_ali_tempid` = NULL, `sms_content` = '${mer_name}商户，您好！您提交的自动分账申请已审核通过，快去体验啦~', `create_time` = '2022-06-05 17:34:41', `update_time` = '2026-07-16 17:46:25', `kid` = '0' WHERE `notice_config_id` = 29;

UPDATE `eb_system_notice_config` SET `notice_title` = '商户申请分账未通过', `const_key` = 'APPLYMENTS_FAIL', `notice_info` = '开启分账商户申请分账未通过短息提醒', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = -1, `wechat_tempkey` = NULL, `wechat_content` = '', `wechat_tempid` = NULL, `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 0, `sms_tempid` = '550523', `sms_ali_tempid` = NULL, `sms_content` = '${mer_name}商户，您好！您提交的自动分账申请已被驳回，请尽快到商户后台查看详情！', `create_time` = '2022-06-05 17:34:41', `update_time` = '2026-07-16 17:46:25', `kid` = '0' WHERE `notice_config_id` = 30;

UPDATE `eb_system_notice_config` SET `notice_title` = '商户申请分账待验证', `const_key` = 'APPLYMENTS_SIGN', `notice_info` = '开启分账商户申请分账需要操作验证的短信提醒', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = -1, `wechat_tempkey` = NULL, `wechat_content` = '', `wechat_tempid` = NULL, `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 0, `sms_tempid` = '550525', `sms_ali_tempid` = NULL, `sms_content` = '${mer_name}商户，您好！您提交的自动分账申请初审通过，现在需要商户验证操作，请尽快到商户后台查看验证链接并进行相关操作', `create_time` = '2022-06-05 17:34:41', `update_time` = '2026-07-16 17:46:28', `kid` = '0' WHERE `notice_config_id` = 31;

UPDATE `eb_system_notice_config` SET `notice_title` = '付费会员开通', `const_key` = 'SVIP_PAY_SUCCESS', `notice_info` = '付费会员付款成功后给用户通知', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = -1, `wechat_tempkey` = NULL, `wechat_content` = '', `wechat_tempid` = NULL, `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 0, `sms_tempid` = '856046', `sms_ali_tempid` = NULL, `sms_content` = '恭喜您已成为${store_name}商城付费会员，拥有专享优惠权益，有效期截至${date}，祝您购物愉快！', `create_time` = '2022-12-04 19:10:18', `update_time` = '2026-07-16 17:46:29', `kid` = '0' WHERE `notice_config_id` = 32;

UPDATE `eb_system_notice_config` SET `notice_title` = '订单配送通知', `const_key` = 'ORDER_DELIVER_SUCCESS', `notice_info` = NULL, `notice_sys` = -1, `notice_sms` = -1, `notice_wechat` = 1, `wechat_tempkey` = '50079', `wechat_content` = '订单号{{character_string1.DATA}}\r\n商品名称{{thing5.DATA}}\r\n配送员{{thing9.DATA}}\r\n配送员电话{{phone_number10.DATA}}\r\n配送时间{{time8.DATA}}', `wechat_tempid` = 'vkAD2t8GtrdLyHDMEX5MNYn5VbxET5EOY6tQive61pc', `notice_routine` = 1, `routine_tempkey` = '1128', `routine_content` = '商品信息{{thing8.DATA}}\n订单编号{{character_string1.DATA}}\n配送人{{name4.DATA}}\n配送员电话{{phone_number10.DATA}}', `routine_tempid` = '-UXD3-RGylMIrmtdWgVJcUwOQJvMzssyKnC3AXlKuUs', `type` = 0, `sms_tempid` = '', `sms_ali_tempid` = NULL, `sms_content` = NULL, `create_time` = '2022-12-04 22:41:52', `update_time` = '2026-09-17 11:58:19', `kid` = '[8,1,37,10]' WHERE `notice_config_id` = 33;

UPDATE `eb_system_notice_config` SET `notice_title` = '助力成功通知', `const_key` = 'ASSIST_SUCCESS', `notice_info` = '助力成功给用户的通知', `notice_sys` = -1, `notice_sms` = 0, `notice_wechat` = -1, `wechat_tempkey` = NULL, `wechat_content` = '', `wechat_tempid` = NULL, `notice_routine` = -1, `routine_tempkey` = NULL, `routine_content` = '', `routine_tempid` = NULL, `type` = 0, `sms_tempid` = '1019710272', `sms_ali_tempid` = NULL, `sms_content` = '您好！您于{$date}发起的助力活动已成功, 请前往{$path}查看并支付，商品数量有限，请及时付款。', `create_time` = '2024-10-21 16:18:48', `update_time` = '2026-07-16 17:46:30', `kid` = '0' WHERE `notice_config_id` = 34;

UPDATE `eb_system_notice_config` SET `notice_title` = '收益到账通知', `const_key` = 'PAYMENT_RECEIVED', `notice_info` = '微信企业转账到零钱', `notice_sys` = -1, `notice_sms` = -1, `notice_wechat` = -1, `wechat_tempkey` = NULL, `wechat_content` = '', `wechat_tempid` = NULL, `notice_routine` = 1, `routine_tempkey` = '1493', `routine_content` = '收益金额{{amount3.DATA}}\n温馨提醒{{thing4.DATA}}\n时间{{time9.DATA}}', `routine_tempid` = 'CD5VsXwp1l7-_KAEr4QKVt5qWTyCC0hvttsb0hK8698', `type` = 0, `sms_tempid` = NULL, `sms_ali_tempid` = NULL, `sms_content` = NULL, `create_time` = '2025-02-25 16:47:38', `update_time` = '2026-09-17 11:58:21', `kid` = '[3,4,9]' WHERE `notice_config_id` = 35;

INSERT INTO `eb_merchant_member_benefits` (`id`, `mer_id`, `name`, `selected_icon`, `unselected_icon`, `link`, `sort`, `benefit_type`, `can_del`, `is_del`, `create_time`, `update_time`) VALUES (1, 0, '会员专享价', '', '', '', 1, NULL, 0, 0, '2026-08-12 10:28:30', '2026-08-12 10:28:30');

INSERT INTO `eb_merchant_member_benefits` (`id`, `mer_id`, `name`, `selected_icon`, `unselected_icon`, `link`, `sort`, `benefit_type`, `can_del`, `is_del`, `create_time`, `update_time`) VALUES (2, 0, '会员专享券', '', '', '', 2, NULL, 0, 0, '2026-08-12 10:28:30', '2026-08-12 10:28:30');

INSERT INTO `eb_merchant_member_benefits` (`id`, `mer_id`, `name`, `selected_icon`, `unselected_icon`, `link`, `sort`, `benefit_type`, `can_del`, `is_del`, `create_time`, `update_time`) VALUES (3, 0, '购物金', '', '', '', 3, NULL, 0, 0, '2026-08-12 10:28:30', '2026-08-12 10:28:30');

INSERT INTO `eb_merchant_member_benefits` (`id`, `mer_id`, `name`, `selected_icon`, `unselected_icon`, `link`, `sort`, `benefit_type`, `can_del`, `is_del`, `create_time`, `update_time`) VALUES (4, 0, '入会/升级有礼', '', '', '', 4, NULL, 0, 0, '2026-08-12 10:28:30', '2026-08-12 10:28:30');

INSERT INTO `eb_system_config` (`config_id`, `config_classify_id`, `config_name`, `config_key`, `config_type`, `config_rule`, `config_props`, `required`, `info`, `sort`, `user_type`, `status`, `create_time`, `linked_status`, `linked_id`, `linked_value`) VALUES (575, 114, '提现方式', 'mer_withdraw_type', 'checkbox', '0:银行卡\n1:微信\n2:支付宝', 'defaultValue = \'1\'', 0, '以上方式均需要手动转账, 全未选择默认使用微信', 0, 1, 1, '2026-08-03 17:16:33', 0, 0, 0);

INSERT INTO `eb_system_config_classify` (`config_classify_id`, `pid`, `classify_name`, `classify_key`, `info`, `sort`, `create_time`, `icon`, `status`) VALUES (114, 0, '配送提现', 'mer_withdraw', '', 0, '2026-08-03 17:15:06', '', 1);

UPDATE `eb_system_config_classify` SET `pid` = 0, `classify_name` = '提现设置', `classify_key` = 'withdraw', `info` = '', `sort` = 0, `create_time` = '2022-03-30 18:16:58', `icon` = '', `status` = 1 WHERE `config_classify_id` = 94;

SET FOREIGN_KEY_CHECKS=1;

