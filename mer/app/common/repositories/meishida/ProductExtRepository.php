<?php
// +----------------------------------------------------------------------
// | 每食达二开：商品冻品属性（C7，旁路表 eb_meishida_product_ext）
// | 依据：D-417 / 每食达 v1.0 规划 C7
// | 红线：只返回商品属性文本，不涉及价格/成本
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class ProductExtRepository
{
    const TABLE = 'meishida_product_ext';
    const BLOCK = 'meishida_detail_block';

    /**
     * 商品冻品属性原始行
     */
    public function getByProductId(int $productId): array
    {
        if ($productId <= 0) return [];
        $row = Db::name(self::TABLE)->where('product_id', $productId)->find();
        return $row ?: [];
    }

    /**
     * 全局模板文案（D-470）：启用区块按 sort 升序
     * 说明：平台级只读 6 块，行数极少；不加缓存，运营改文案即时生效
     */
    public function detailBlocks(): array
    {
        return Db::name(self::BLOCK)
            ->where('status', 1)
            ->order('sort ASC')
            ->order('id ASC')
            ->field('id,block_key,title,content')
            ->select()->toArray();
    }

    /**
     * 详情装饰：把非空属性整理成 [{key,label,value}]，无数据时返回空数组
     */
    public function decorateProduct(array $product): array
    {
        $row = $this->getByProductId((int)($product['product_id'] ?? 0));
        $map = [
            'variety' => '品种',
            'brand_name' => '品牌',
            'standard_no' => '产品标准证号',
            'shelf_life' => '保质期',
            'storage_temp' => '储存温度',
            'exec_standard' => '执行标准',
            'glaze_rate' => '包冰率',
        ];
        $attrs = [];
        foreach ($map as $key => $label) {
            $value = trim((string)($row[$key] ?? ''));
            if ($value !== '') {
                $attrs[] = ['key' => $key, 'label' => $label, 'value' => $value];
            }
        }
        $product['frozen_attrs'] = $attrs;
        // D-462 视频封面（无则空串，C 端回退商品主图）
        $product['video_cover'] = trim((string)($row['video_cover'] ?? ''));
        // D-464 单品参数（产品优势 / 适合门店 / 推荐做法）
        $product['product_params'] = [
            'advantage' => trim((string)($row['product_advantage'] ?? '')),
            'fit_store' => trim((string)($row['fit_store'] ?? '')),
            'recommend' => trim((string)($row['recommend_way'] ?? '')),
        ];
        // D-470 全局模板文案（平台级，空内容块不下发）
        $blocks = [];
        foreach ($this->detailBlocks() as $b) {
            $content = trim((string)($b['content'] ?? ''));
            if ($content === '') continue;
            $blocks[] = [
                'key' => (string)($b['block_key'] ?? ''),
                'title' => (string)($b['title'] ?? ''),
                'content' => $content,
            ];
        }
        $product['detail_blocks'] = $blocks;
        return $product;
    }
}
