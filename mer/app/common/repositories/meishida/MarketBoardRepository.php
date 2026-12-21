<?php
// +----------------------------------------------------------------------
// | 每食达二开：行情大盘与榜单（D-491 / F5 + F7）
// | 大盘：覆盖度、供需比、品种结构、地域覆盖（全部取真实行情/热度数据）
// | 榜单：涨幅榜/跌幅榜（三口径最新涨跌）、热销榜（近 N 天交易热度累计）
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;
use think\exception\ValidateException;

class MarketBoardRepository
{
    protected $priceRepository;

    public function __construct(MarketPriceRepository $priceRepository)
    {
        $this->priceRepository = $priceRepository;
    }

    /**
     * 行情大盘
     */
    public function board(int $days = 7)
    {
        $days = max(7, min(30, $days));
        $cates = Db::name('meishida_market_cate')->where('status', 1)->order('sort asc')->select()->toArray();
        $overviews = [];
        foreach (['origin', 'wholesale', 'ecommerce'] as $type) {
            $overviews[$type] = $this->priceRepository->overview($type);
        }

        $latestHeatDate = Db::name('meishida_market_heat')->order('stat_date desc')->value('stat_date');
        $heatRows = [];
        if ($latestHeatDate) {
            $rows = Db::name('meishida_market_heat')->where('stat_date', $latestHeatDate)->select()->toArray();
            foreach ($rows as $r) $heatRows[(int)$r['market_cate_id']] = $r;
        }
        $heatFrom = $latestHeatDate ? date('Y-m-d', strtotime($latestHeatDate . ' -' . ($days - 1) . ' days')) : date('Y-m-d');
        $heatSumRows = Db::name('meishida_market_heat')
            ->where('stat_date', '>=', $heatFrom)
            ->field('market_cate_id, SUM(sale_heat) sale, SUM(purchase_heat) purchase, SUM(trade_heat) trade')
            ->group('market_cate_id')
            ->select()
            ->toArray();
        $heatSum = [];
        foreach ($heatSumRows as $r) $heatSum[(int)$r['market_cate_id']] = $r;

        $priceCountRows = Db::name('meishida_market_price')
            ->where('status', 1)
            ->field('market_cate_id, COUNT(*) c')
            ->group('market_cate_id')
            ->select()
            ->toArray();
        $priceCount = [];
        foreach ($priceCountRows as $r) $priceCount[(int)$r['market_cate_id']] = (int)$r['c'];

        $priceCates = count($priceCount);
        $priceRecords = (int)Db::name('meishida_market_price')->where('status', 1)->count();
        $latestPriceDate = '';
        foreach ($overviews as $o) {
            if (!empty($o['latest_date']) && $o['latest_date'] > $latestPriceDate) $latestPriceDate = $o['latest_date'];
        }
        $regionRows = Db::name('meishida_market_price')
            ->where('status', 1)
            ->whereIn('price_type', ['origin', 'wholesale'])
            ->where('region', '<>', '')
            ->field('region, COUNT(*) cnt, COUNT(DISTINCT market_cate_id) cates, MAX(price_date) latest_date')
            ->group('region')
            ->order('cnt desc')
            ->limit(10)
            ->select()
            ->toArray();

        $supplyDemand = [];
        $structure = [];
        $totalTrade = 0;
        foreach ($cates as $c) $totalTrade += (int)($heatSum[(int)$c['market_cate_id']]['trade'] ?? 0);
        foreach ($cates as $c) {
            $id = (int)$c['market_cate_id'];
            $h = $heatRows[$id] ?? null;
            $s = $heatSum[$id] ?? null;
            $sale = $h ? (int)$h['sale_heat'] : 0;
            $purchase = $h ? (int)$h['purchase_heat'] : 0;
            $supplyDemand[] = [
                'market_cate_id' => $id,
                'cate_name' => $c['cate_name'],
                'sale_heat' => $sale,
                'purchase_heat' => $purchase,
                'ratio' => $sale > 0 ? round($purchase / $sale, 2) : 0,
            ];
            $trade = (int)($s['trade'] ?? 0);
            $structure[] = [
                'market_cate_id' => $id,
                'cate_name' => $c['cate_name'],
                'sale_heat' => (int)($s['sale'] ?? 0),
                'purchase_heat' => (int)($s['purchase'] ?? 0),
                'trade_heat' => $trade,
                'trade_share' => $totalTrade > 0 ? round($trade / $totalTrade * 100, 1) : 0,
                'price_count' => $priceCount[$id] ?? 0,
            ];
        }
        usort($supplyDemand, function ($a, $b) { return $b['ratio'] <=> $a['ratio']; });
        usort($structure, function ($a, $b) {
            if ($b['trade_heat'] !== $a['trade_heat']) return $b['trade_heat'] <=> $a['trade_heat'];
            return $b['sale_heat'] <=> $a['sale_heat'];
        });

        return [
            'days' => $days,
            'coverage' => [
                'cate_total' => count($cates),
                'price_cates' => $priceCates,
                'heat_cates' => count($heatRows),
                'price_records' => $priceRecords,
                'region_count' => count($regionRows),
                'latest_price_date' => $latestPriceDate,
                'latest_heat_date' => $latestHeatDate ?: '',
            ],
            'supply_demand' => $supplyDemand,
            'structure' => $structure,
            'regions' => array_map(function ($r) {
                return [
                    'region' => $r['region'],
                    'count' => (int)$r['cnt'],
                    'cates' => (int)$r['cates'],
                    'latest_date' => $r['latest_date'],
                ];
            }, $regionRows),
        ];
    }

    /**
     * 榜单：price_up / price_down / trade
     */
    public function rank(string $type, int $days = 7)
    {
        if (!in_array($type, ['price_up', 'price_down', 'trade'], true)) {
            throw new ValidateException('榜单类型不合法');
        }
        $days = max(7, min(30, $days));
        if ($type === 'trade') return $this->tradeRank($days);
        $list = [];
        foreach (['origin', 'wholesale', 'ecommerce'] as $priceType) {
            $o = $this->priceRepository->overview($priceType);
            foreach ($o['cards'] as $card) {
                if (!$card['latest'] || $card['latest']['change_rate'] === null) continue;
                $l = $card['latest'];
                $rate = (float)$l['change_rate'];
                if ($type === 'price_up' && $rate <= 0) continue;
                if ($type === 'price_down' && $rate >= 0) continue;
                $list[] = [
                    'market_cate_id' => (int)$card['market_cate_id'],
                    'cate_name' => $card['cate_name'],
                    'price_type' => $priceType,
                    'price_type_text' => $this->priceRepository->typeText($priceType),
                    'price_main' => (float)$l['price_main'],
                    'unit' => $l['unit'],
                    'spec_name' => $l['spec_name'],
                    'region' => $l['region'],
                    'market_name' => $l['market_name'],
                    'price_date' => $l['price_date'],
                    'change_amount' => (float)$l['change_amount'],
                    'change_rate' => $rate,
                ];
            }
        }
        usort($list, function ($a, $b) use ($type) {
            return $type === 'price_up' ? ($b['change_rate'] <=> $a['change_rate']) : ($a['change_rate'] <=> $b['change_rate']);
        });
        return [
            'type' => $type,
            'days' => $days,
            'list' => array_slice($list, 0, 10),
        ];
    }

    private function tradeRank(int $days)
    {
        $latestDate = Db::name('meishida_market_heat')->order('stat_date desc')->value('stat_date');
        if (!$latestDate) return ['type' => 'trade', 'days' => $days, 'list' => []];
        $from = date('Y-m-d', strtotime($latestDate . ' -' . ($days - 1) . ' days'));
        $rows = Db::name('meishida_market_heat')
            ->where('stat_date', '>=', $from)
            ->field('market_cate_id, SUM(sale_heat) sale, SUM(purchase_heat) purchase, SUM(trade_heat) trade, MAX(stat_date) latest_date')
            ->group('market_cate_id')
            ->having('trade > 0')
            ->order('trade desc')
            ->limit(10)
            ->select()
            ->toArray();
        $cates = Db::name('meishida_market_cate')->where('status', 1)->select()->toArray();
        $names = [];
        foreach ($cates as $c) $names[(int)$c['market_cate_id']] = $c['cate_name'];
        $list = array_map(function ($r) use ($names) {
            return [
                'market_cate_id' => (int)$r['market_cate_id'],
                'cate_name' => $names[(int)$r['market_cate_id']] ?? '',
                'trade_heat' => (int)$r['trade'],
                'sale_heat' => (int)$r['sale'],
                'purchase_heat' => (int)$r['purchase'],
                'latest_date' => $r['latest_date'],
            ];
        }, $rows);
        return ['type' => 'trade', 'days' => $days, 'from' => $from, 'list' => $list];
    }
}
