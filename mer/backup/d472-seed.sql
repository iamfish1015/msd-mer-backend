-- D-472 订阅消息配置种子：三个场景，默认停用（status=0），template_id 留空
-- 口径：template_id 未配置时不发送，仅写 eb_meishida_notify_log（result=skip_no_template）
-- 字段映射为预置草案，运营拿到微信模板 ID 后按模板实际字段名核对再启用
-- 回滚：DELETE FROM eb_meishida_notify_config WHERE notify_key IN
--   ('order_delivery','rfq_quote','after_sale_result');
INSERT INTO `eb_meishida_notify_config`
(`notify_key`, `template_id`, `page`, `fields_json`, `status`, `remark`)
VALUES
('order_delivery', '', 'pages/meishida-order/orders',
 '{"thing1":"order.product_name","character_string2":"order.order_sn","time3":"order.delivery_time"}',
 0, '订单发货提醒（买家）；待运营提供模板 ID 与字段映射后启用'),
('rfq_quote', '', 'pages/meishida-publish/rfq-detail?id={biz_id}',
 '{"thing1":"rfq.title","character_string2":"rfq.rfq_sn","amount3":"quote.price"}',
 0, '询价单收到新报价（RFQ 属主）；待运营提供模板 ID 与字段映射后启用'),
('after_sale_result', '', 'pages/meishida-order/after-sale',
 '{"thing1":"aftersale.order_sn","phrase2":"aftersale.result_text","amount3":"aftersale.approved_amount"}',
 0, '售后审核结果（买家）；待运营提供模板 ID 与字段映射后启用')
ON DUPLICATE KEY UPDATE
  `page` = VALUES(`page`),
  `fields_json` = VALUES(`fields_json`),
  `remark` = VALUES(`remark`);
