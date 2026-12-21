-- D-470 全局模板文案（商品详情只读区块）
-- 旁路表：不改 eb_store_product 核心表；平台级全局 6 块文案，按 sort 升序展示
-- 缓存：后端按 tag meishida_detail_block 缓存，改文案后需清缓存（或等 TTL 过期）
-- 回滚：DROP TABLE eb_meishida_detail_block
CREATE TABLE IF NOT EXISTS `eb_meishida_detail_block` (
  `id` int unsigned NOT NULL AUTO_INCREMENT COMMENT '主键',
  `block_key` varchar(64) NOT NULL DEFAULT '' COMMENT '区块标识（唯一）',
  `title` varchar(64) NOT NULL DEFAULT '' COMMENT '区块标题',
  `content` text COMMENT '区块正文',
  `sort` int NOT NULL DEFAULT 0 COMMENT '排序（升序）',
  `status` tinyint NOT NULL DEFAULT 1 COMMENT '状态：1启用 0停用',
  `create_time` datetime DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `update_time` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_block_key` (`block_key`),
  KEY `idx_status_sort` (`status`, `sort`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COMMENT = '每食达全局模板文案（D-470）';
