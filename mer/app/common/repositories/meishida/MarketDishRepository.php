<?php
// +----------------------------------------------------------------------
// | 每食达二开：菜品优先模型 v1（D-495 / F8）
// | 平台侧：菜品 → 主食材行情品类 → 产地价 + 主食材热度
// | 外发：不显示门店名；门店采样榜需 ≥100 家样本，未达不发布
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class MarketDishRepository
{
    const SAMPLE_GATE = 100;

    protected $priceRepository;

    public function __construct(MarketPriceRepository $priceRepository)
    {
        $this->priceRepository = $priceRepository;
    }

    public function dishes()
    {
        $dishes = Db::name('meishida_dish')->where('status', 1)->order('sort asc, dish_id asc')->select()->toArray();
        $cates = Db::name('meishida_market_cate')->where('status', 1)->select()->toArray();
        $cateNames = [];
        foreach ($cates as $c) $cateNames[(int)$c['market_cate_id']] = $c['cate_name'];

        // 主食材统一用产地价作为参考，避免三口径混算；无产地价则显示暂无
        $origin = $this->priceRepository->overview('origin');
        $priceCards = [];
        foreach ($origin['cards'] as $card) $priceCards[(int)$card['market_cate_id']] = $card['latest'];

        $latestHeatDate = Db::name('meishida_market_heat')->order('stat_date desc')->value('stat_date');
        $heatMap = [];
        if ($latestHeatDate) {
            $rows = Db::name('meishida_market_heat')->where('stat_date', $latestHeatDate)->select()->toArray();
            foreach ($rows as $r) $heatMap[(int)$r['market_cate_id']] = $r;
        }

        $list = [];
        $sampledPublished = false;
        foreach ($dishes as $d) {
            $mainId = (int)$d['main_cate_id'];
            $ids = array_filter(array_map('intval', explode(',', (string)$d['ingredient_cate_ids'])));
            $names = [];
            foreach ($ids as $id) if (isset($cateNames[$id])) $names[] = $cateNames[$id];
            $price = $priceCards[$mainId] ?? null;
            $heat = $heatMap[$mainId] ?? null;
            if ((int)$d['sample_stores'] >= self::SAMPLE_GATE) $sampledPublished = true;
            $list[] = [
                'dish_id' => (int)$d['dish_id'],
                'dish_key' => $d['dish_key'],
                'dish_name' => $d['dish_name'],
                'main_cate_id' => $mainId,
                'main_cate_name' => $cateNames[$mainId] ?? '',
                'ingredient_names' => $names,
                'usage_text' => $d['usage_text'],
                'sample_stores' => (int)$d['sample_stores'],
                'publish_scope' => $d['publish_scope'],
                'price' => $price ? [
                    'price_main' => (float)$price['price_main'],
                    'unit' => $price['unit'],
                    'spec_name' => $price['spec_name'],
                    'region' => $price['region'],
                    'market_name' => $price['market_name'],
                    'price_date' => $price['price_date'],
                    'change_amount' => $price['change_amount'],
                    'change_rate' => $price['change_rate'],
                    'source_text' => $price['source_text'],
                    'low_sample' => $price['low_sample'],
                    'price_type_text' => '产地价格',
                ] : null,
                'heat' => $heat ? [
                    'stat_date' => $heat['stat_date'],
                    'sale_heat' => (int)$heat['sale_heat'],
                    'purchase_heat' => (int)$heat['purchase_heat'],
                    'trade_heat' => (int)$heat['trade_heat'],
                ] : null,
                'has_data' => (bool)($price || $heat),
            ];
        }

        return [
            'model_version' => 'v1',
            'model_name' => '平台菜品模型 v1 · 食材映射参考',
            'price_basis' => '主食材产地价',
            'sample_gate' => self::SAMPLE_GATE,
            'sampled_published' => $sampledPublished,
            'sample_note' => '门店采样榜需 ≥' . self::SAMPLE_GATE . ' 家门店样本后发布；当前为平台菜品→主食材映射参考，不显示门店名。',
            'latest_heat_date' => $latestHeatDate ?: '',
            'dishes' => $list,
        ];
    }
}
