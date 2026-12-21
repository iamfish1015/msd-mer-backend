-- D-419 商品视频演示：商品 2
-- 视频文件：test 站 public/uploads/meishida/demo-product.mp4（CC0 花束演示片，1.1MB）
-- 站点 nginx 静态后缀已补 mp4/webm/mov/m4v（备份 /tmp/d417/test.mer.conf.bak）
-- 回滚：UPDATE eb_store_product SET video_link='' WHERE product_id=2;
--       删除 public/uploads/meishida/demo-product.mp4；
--       还原 /opt/1panel/www/conf.d/test.mer.simadongpin.com.conf 并 nginx -s reload。
UPDATE `eb_store_product`
SET `video_link` = 'https://test.mer.simadongpin.com/uploads/meishida/demo-product.mp4'
WHERE `product_id` = 2;
