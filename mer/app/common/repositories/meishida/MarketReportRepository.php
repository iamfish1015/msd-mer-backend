<?php
// +----------------------------------------------------------------------
// | 每食达二开：行情周报/月报（D-493 / F6）
// | 口径：week=近 7 天、month=近 30 天滚动窗口（对比上一个同长度窗口）
// | 内容：涨跌 TOP5、热销 TOP5、热度汇总、覆盖度、规则生成标题
// | 红线：不编造、不取平均、三口径分列
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;
use think\exception\ValidateException;

class MarketReportRepository
{
    protected $priceRepository;

    public function __construct(MarketPriceRepository $priceRepository)
    {
        $this->priceRepository = $priceRepository;
    }

    public function report(string $period = 'week')
    {
        if (!in_array($period, ['week', 'month'], true)) throw new ValidateException('报告周期不合法');
        $days = $period === 'month' ? 30 : 7;
        $end = date('Y-m-d');
        $start = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
        $prevEnd = date('Y-m-d', strtotime($start . ' -1 day'));
        $prevStart = date('Y-m-d', strtotime($prevEnd . ' -' . ($days - 1) . ' days'));

        $cates = Db::name('meishida_market_cate')->where('status', 1)->order('sort asc')->select()->toArray();

        // 价格涨跌：复用走势（同品类同口径，按最新记录的规格+市场回溯）
        $moves = [];
        foreach ($cates as $c) {
            foreach (['origin', 'wholesale', 'ecommerce'] as $type) {
                $t = $this->priceRepository->trend((int)$c['market_cate_id'], $type, $days);
                $points = $t['points'] ?? [];
                if (count($points) < 2) continue;
                $first = $points[0];
                $last = $points[count($points) - 1];
                $amount = round((float)$last['price'] - (float)$first['price'], 2);
                $rate = (float)$first['price'] > 0 ? round($amount / (float)$first['price'] * 100, 2) : 0;
                $moves[] = [
                    'market_cate_id' => (int)$c['market_cate_id'],
                    'cate_name' => $c['cate_name'],
                    'price_type' => $type,
                    'price_type_text' => $this->priceRepository->typeText($type),
                    'first_price' => (float)$first['price'],
                    'last_price' => (float)$last['price'],
                    'unit' => $t['unit'] ?? '',
                    'spec_name' => $t['spec_name'] ?? '',
                    'market_name' => $t['market_name'] ?? '',
                    'change_amount' => $amount,
                    'change_rate' => $rate,
                    'first_date' => $first['date'],
                    'last_date' => $last['date'],
                ];
            }
        }
        $up = array_values(array_filter($moves, function ($m) { return $m['change_rate'] > 0; }));
        $down = array_values(array_filter($moves, function ($m) { return $m['change_rate'] < 0; }));
        usort($up, function ($a, $b) { return $b['change_rate'] <=> $a['change_rate']; });
        usort($down, function ($a, $b) { return $a['change_rate'] <=> $b['change_rate']; });

        // 热销 TOP5：窗口内交易热度累计
        $hotRows = Db::name('meishida_market_heat')
            ->whereBetween('stat_date', [$start, $end])
            ->field('market_cate_id, SUM(trade_heat) trade, SUM(sale_heat) sale, SUM(purchase_heat) purchase')
            ->group('market_cate_id')
            ->having('trade > 0')
            ->order('trade desc')
            ->limit(5)
            ->select()
            ->toArray();
        $names = [];
        foreach ($cates as $c) $names[(int)$c['market_cate_id']] = $c['cate_name'];
        $hot = array_map(function ($r) use ($names) {
            return [
                'market_cate_id' => (int)$r['market_cate_id'],
                'cate_name' => $names[(int)$r['market_cate_id']] ?? '',
                'trade_heat' => (int)$r['trade'],
                'sale_heat' => (int)$r['sale'],
                'purchase_heat' => (int)$r['purchase'],
            ];
        }, $hotRows);

        $cur = $this->heatSum($start, $end);
        $prev = $this->heatSum($prevStart, $prevEnd);
        $heat = [
            'sale' => $cur['sale'],
            'purchase' => $cur['purchase'],
            'trade' => $cur['trade'],
            'sale_rate' => $this->pct($cur['sale'], $prev['sale']),
            'purchase_rate' => $this->pct($cur['purchase'], $prev['purchase']),
            'trade_rate' => $this->pct($cur['trade'], $prev['trade']),
            'prev_sale' => $prev['sale'],
            'prev_purchase' => $prev['purchase'],
            'prev_trade' => $prev['trade'],
        ];

        $priceRecords = (int)Db::name('meishida_market_price')
            ->where('status', 1)
            ->whereBetween('price_date', [$start, $end])
            ->count();
        $priceCates = count(Db::name('meishida_market_price')
            ->where('status', 1)
            ->whereBetween('price_date', [$start, $end])
            ->field('market_cate_id')
            ->group('market_cate_id')
            ->select()
            ->toArray());
        $heatDays = count(Db::name('meishida_market_heat')
            ->whereBetween('stat_date', [$start, $end])
            ->field('stat_date')
            ->group('stat_date')
            ->select()
            ->toArray());
        $coverage = [
            'days' => $days,
            'price_records' => $priceRecords,
            'price_cates' => $priceCates,
            'heat_days' => $heatDays,
        ];

        $headline = $this->headline($period, $start, $end, $coverage, $up, $down, $hot, $heat);

        return [
            'period' => $period,
            'period_name' => $period === 'month' ? '月报' : '周报',
            'days' => $days,
            'start_date' => $start,
            'end_date' => $end,
            'prev_start_date' => $prevStart,
            'prev_end_date' => $prevEnd,
            'headline' => $headline,
            'coverage' => $coverage,
            'top_gainers' => array_slice($up, 0, 5),
            'top_losers' => array_slice($down, 0, 5),
            'hot_cates' => $hot,
            'heat' => $heat,
            'has_data' => $priceRecords > 0 || $heatDays > 0,
        ];
    }

    private function heatSum(string $start, string $end)
    {
        $row = Db::name('meishida_market_heat')
            ->whereBetween('stat_date', [$start, $end])
            ->field('COALESCE(SUM(sale_heat),0) sale, COALESCE(SUM(purchase_heat),0) purchase, COALESCE(SUM(trade_heat),0) trade')
            ->find();
        return [
            'sale' => (int)($row['sale'] ?? 0),
            'purchase' => (int)($row['purchase'] ?? 0),
            'trade' => (int)($row['trade'] ?? 0),
        ];
    }

    private function pct(int $today, int $prev)
    {
        if ($prev <= 0) return 0;
        return round(($today - $prev) / $prev * 100, 2);
    }

    private function headline(string $period, string $start, string $end, array $coverage, array $up, array $down, array $hot, array $heat)
    {
        $label = $period === 'month' ? '近 30 天' : '近 7 天';
        if ($coverage['price_records'] === 0 && $coverage['heat_days'] === 0) {
            return $label . '暂无行情数据，等待运营采集。';
        }
        $parts = [];
        $parts[] = $label . '（' . $start . ' ~ ' . $end . '）：'
            . $coverage['price_cates'] . ' 个品类有价格、' . $coverage['heat_days'] . ' 天有热度';
        if ($up) $parts[] = '涨幅第一 ' . $up[0]['cate_name'] . '（' . $up[0]['price_type_text'] . '）'
            . ' +' . $this->fmt($up[0]['change_rate']) . '%';
        if ($down) $parts[] = '跌幅第一 ' . $down[0]['cate_name'] . '（' . $down[0]['price_type_text'] . '）'
            . ' ' . $this->fmt($down[0]['change_rate']) . '%';
        if ($hot) $parts[] = '热销第一 ' . $hot[0]['cate_name'] . ' ' . $hot[0]['trade_heat'] . ' 件';
        $parts[] = '交易热度合计 ' . $heat['trade'] . ' 件';
        return implode('；', $parts) . '。';
    }

    private function fmt($n)
    {
        return (string)round((float)$n, 2);
    }
}
