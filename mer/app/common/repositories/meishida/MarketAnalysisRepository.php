<?php
// +----------------------------------------------------------------------
// | 每食达二开：行情分析（D-497 / F4 规则版）
// | 规则：固定阈值 + 样本门槛；不接大模型、不做价格预测、不编造
// | 阈值：价格异动 ±3%、小幅 ±1%；采购热度环比 +30%；售卖热度环比 -20%
// | 样本门槛：有价品类 ≥3 且热度天数 ≥3 才形成正式价格结论
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;
use think\exception\ValidateException;

class MarketAnalysisRepository
{
    const PRICE_MOVE = 3.0;
    const PRICE_SMALL = 1.0;
    const PURCHASE_SPIKE = 30.0;
    const SALE_DROP = -20.0;
    const MIN_PRICE_CATES = 3;
    const MIN_HEAT_DAYS = 3;

    protected $reportRepository;

    public function __construct(MarketReportRepository $reportRepository)
    {
        $this->reportRepository = $reportRepository;
    }

    public function analyze(string $period = 'week')
    {
        $r = $this->reportRepository->report($period);
        $cov = $r['coverage'];
        $heat = $r['heat'];
        $up = $r['top_gainers'][0] ?? null;
        $down = $r['top_losers'][0] ?? null;
        $hasConclusion = $cov['price_cates'] >= self::MIN_PRICE_CATES && $cov['heat_days'] >= self::MIN_HEAT_DAYS;
        $signals = [];

        // 1. 样本与覆盖
        if ($cov['price_records'] === 0 && $cov['heat_days'] === 0) {
            $signals[] = $this->signal('warn', '本期无行情数据', '没有可用的价格与热度记录，暂不生成分析结论。', '价格 0 条 / 热度 0 天');
        } else {
            if ($cov['price_records'] === 0) {
                $signals[] = $this->signal('warn', '本期无价格数据', '只有热度数据，无法形成价格方向判断；运营录入价格后再看。', '价格 0 条 / 热度 ' . $cov['heat_days'] . ' 天');
            } elseif ($cov['price_cates'] < self::MIN_PRICE_CATES) {
                $signals[] = $this->signal('info', '价格样本不足', '有价品类仅 ' . $cov['price_cates'] . ' 个（门槛 ' . self::MIN_PRICE_CATES . ' 个），价格结论仅供参考。', '有价品类 ' . $cov['price_cates'] . ' / ' . self::MIN_PRICE_CATES . '，价格记录 ' . $cov['price_records'] . ' 条');
            }
            if ($cov['heat_days'] > 0 && $cov['heat_days'] < self::MIN_HEAT_DAYS) {
                $signals[] = $this->signal('info', '热度天数不足', '热度仅 ' . $cov['heat_days'] . ' 天（门槛 ' . self::MIN_HEAT_DAYS . ' 天），趋势判断有限。', '热度 ' . $cov['heat_days'] . ' 天 / 门槛 ' . self::MIN_HEAT_DAYS . ' 天');
            }
        }

        // 2. 价格异动
        if ($up) {
            $rate = (float)$up['change_rate'];
            if (abs($rate) >= self::PRICE_MOVE) {
                $signals[] = $this->signal('warn', $up['cate_name'] . ' 涨幅较大', '本期 ' . $up['price_type_text'] . ' 上涨 ' . $this->pctText($rate) . '，关注成本传导。', $up['first_date'] . ' ' . $up['first_price'] . ' → ' . $up['last_date'] . ' ' . $up['last_price'] . ' ' . $up['unit']);
            } elseif (abs($rate) >= self::PRICE_SMALL) {
                $signals[] = $this->signal('info', $up['cate_name'] . ' 小幅上涨', '本期 ' . $up['price_type_text'] . ' 上涨 ' . $this->pctText($rate) . '，波动有限。', $up['first_price'] . ' → ' . $up['last_price'] . ' ' . $up['unit']);
            }
        }
        if ($down) {
            $rate = (float)$down['change_rate'];
            if (abs($rate) >= self::PRICE_MOVE) {
                $signals[] = $this->signal('opportunity', $down['cate_name'] . ' 跌幅较大', '本期 ' . $down['price_type_text'] . ' 下跌 ' . $this->pctText($rate) . '，可关注采购窗口（不构成价格承诺）。', $down['first_date'] . ' ' . $down['first_price'] . ' → ' . $down['last_date'] . ' ' . $down['last_price'] . ' ' . $down['unit']);
            } elseif (abs($rate) >= self::PRICE_SMALL) {
                $signals[] = $this->signal('info', $down['cate_name'] . ' 小幅回落', '本期 ' . $down['price_type_text'] . ' 下跌 ' . $this->pctText($rate) . '，波动有限。', $down['first_price'] . ' → ' . $down['last_price'] . ' ' . $down['unit']);
            }
        }
        if ($cov['price_records'] > 0 && (!$up || abs((float)$up['change_rate']) < self::PRICE_SMALL) && (!$down || abs((float)$down['change_rate']) < self::PRICE_SMALL)) {
            $signals[] = $this->signal('info', '价格整体平稳', '有价格记录的品类涨跌幅均在 ±' . self::PRICE_SMALL . '% 内。', '价格记录 ' . $cov['price_records'] . ' 条');
        }

        // 3. 热度变化
        if ((float)$heat['purchase_rate'] >= self::PURCHASE_SPIKE) {
            $signals[] = $this->signal('opportunity', '采购热度上升', '本期采购热度环比 ' . $this->pctText((float)$heat['purchase_rate']) . '，需求端走强。', '采购 ' . $heat['purchase'] . '（上期 ' . $heat['prev_purchase'] . '）');
        }
        if ((float)$heat['sale_rate'] <= self::SALE_DROP) {
            $signals[] = $this->signal('warn', '售卖热度下降', '本期售卖热度环比 ' . $this->pctText((float)$heat['sale_rate']) . '，供给端收缩。', '售卖 ' . $heat['sale'] . '（上期 ' . $heat['prev_sale'] . '）');
        }
        if ($heat['trade'] === 0 && $cov['heat_days'] > 0) {
            $signals[] = $this->signal('info', '本期无成交', '窗口内没有已支付成交，交易热度为 0。', '交易热度 0');
        } elseif ($heat['trade'] > 0 && (float)$heat['trade_rate'] >= self::PURCHASE_SPIKE) {
            $signals[] = $this->signal('opportunity', '交易热度上升', '本期交易热度环比 ' . $this->pctText((float)$heat['trade_rate']) . '。', '成交件数 ' . $heat['trade'] . '（上期 ' . $heat['prev_trade'] . '）');
        }

        // 4. 热销
        if (!empty($r['hot_cates'])) {
            $top = $r['hot_cates'][0];
            $signals[] = $this->signal('info', '热销第一 ' . $top['cate_name'], '窗口内交易热度累计 ' . $top['trade_heat'] . ' 件。', '售卖 ' . $top['sale_heat'] . ' / 采购 ' . $top['purchase_heat']);
        }

        return [
            'period' => $r['period'],
            'period_name' => $r['period_name'],
            'days' => $r['days'],
            'start_date' => $r['start_date'],
            'end_date' => $r['end_date'],
            'has_conclusion' => $hasConclusion,
            'summary' => $this->summary($r, $cov, $hasConclusion),
            'coverage' => $cov,
            'signals' => $signals,
            'rules' => [
                ['name' => '价格异动', 'value' => '±' . self::PRICE_MOVE . '%'],
                ['name' => '价格小幅', 'value' => '±' . self::PRICE_SMALL . '%'],
                ['name' => '采购热度上升', 'value' => '+' . self::PURCHASE_SPIKE . '%'],
                ['name' => '售卖热度下降', 'value' => self::SALE_DROP . '%'],
                ['name' => '价格结论门槛', 'value' => '有价品类 ≥' . self::MIN_PRICE_CATES . ' 且热度 ≥' . self::MIN_HEAT_DAYS . ' 天'],
            ],
            'disclaimer' => '规则版分析由固定阈值生成，不接大模型、不做价格预测；样本不足只提示不结论；仅作经营参考，不参与商品定价。',
        ];
    }

    private function summary(array $r, array $cov, bool $hasConclusion)
    {
        $label = $r['period'] === 'month' ? '近 30 天' : '近 7 天';
        if ($cov['price_records'] === 0 && $cov['heat_days'] === 0) {
            return $label . '暂无行情数据，无法生成分析。';
        }
        $parts = [$label . '：' . $cov['price_cates'] . ' 个品类有价格、' . $cov['heat_days'] . ' 天有热度'];
        $up = $r['top_gainers'][0] ?? null;
        $down = $r['top_losers'][0] ?? null;
        if ($up) $parts[] = '涨幅第一 ' . $up['cate_name'] . ' ' . $this->pctText((float)$up['change_rate']);
        if ($down) $parts[] = '跌幅第一 ' . $down['cate_name'] . ' ' . $this->pctText((float)$down['change_rate']);
        if (!empty($r['hot_cates'])) $parts[] = '热销第一 ' . $r['hot_cates'][0]['cate_name'] . ' ' . $r['hot_cates'][0]['trade_heat'] . ' 件';
        if (!$hasConclusion) $parts[] = '价格样本未达门槛，结论仅供参考';
        return implode('；', $parts) . '。';
    }

    private function signal($level, $title, $detail, $basis)
    {
        return ['level' => $level, 'title' => $title, 'detail' => $detail, 'basis' => $basis];
    }

    private function pctText($rate)
    {
        $v = round((float)$rate, 2);
        return ($v > 0 ? '+' : '') . $v . '%';
    }
}
