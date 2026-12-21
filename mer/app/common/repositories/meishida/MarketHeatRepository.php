<?php
// +----------------------------------------------------------------------
// | 每食达二开：行情热度聚合仓库（D-489）
// | 口径（全部真实行为，不做加权造假）：
// |   售卖热度 = 在售商品数 + 当日上新商品数
// |   采购热度 = 当日商品浏览 PV + 当日新建 RFQ 数
// |   交易热度 = 当日已支付订单商品件数（排除退款行）
// | 环比 = 对比 7 天前；同比 = 对比 365 天前；基数为 0 时记 0
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;
use think\exception\ValidateException;

class MarketHeatRepository
{
    /**
     * 聚合某一天（或批量回填）
     * @return array 每个品类的聚合结果
     */
    public function aggregate(string $date, bool $dry = false)
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) {
            throw new ValidateException('日期格式应为 YYYY-MM-DD');
        }
        $start = $date . ' 00:00:00';
        $end = $date . ' 23:59:59';
        $tsStart = strtotime($start);
        $tsEnd = strtotime($end);
        $prev7 = date('Y-m-d', strtotime($date . ' -7 days'));
        $prev365 = date('Y-m-d', strtotime($date . ' -365 days'));

        $cates = Db::name('meishida_market_cate')->where('status', 1)->order('sort asc')->select()->toArray();
        $rows = [];
        foreach ($cates as $cate) {
            $cateId = (int)$cate['market_cate_id'];
            $ids = $this->cateIds($cate['store_cate_ids']);
            if (!$ids) {
                $rows[] = ['market_cate_id' => $cateId, 'cate_name' => $cate['cate_name'], 'sale' => 0, 'purchase' => 0, 'trade' => 0, 'skipped' => true];
                continue;
            }

            $onSale = Db::name('store_product')
                ->whereIn('cate_id', $ids)
                ->where('is_show', 1)->where('is_del', 0)->where('status', 1)
                ->count();
            $newCount = Db::name('store_product')
                ->whereIn('cate_id', $ids)
                ->where('is_del', 0)
                ->whereBetween('create_time', [$start, $end])
                ->count();
            $pv = Db::name('user_visit')->alias('v')
                ->join('store_product p', 'p.product_id = v.type_id')
                ->where('v.type', 'product')
                ->whereIn('p.cate_id', $ids)
                ->whereBetween('v.create_time', [$start, $end])
                ->count();
            $rfq = Db::name('meishida_rfq')
                ->whereIn('cate_id', $ids)
                ->where('is_del', 0)
                ->whereBetween('create_time', [$tsStart, $tsEnd])
                ->count();
            $tradeNum = Db::name('store_order_product')->alias('op')
                ->join('store_order o', 'o.order_id = op.order_id')
                ->join('store_product p', 'p.product_id = op.product_id')
                ->where('o.paid', 1)->where('o.is_del', 0)
                ->where('op.is_refund', 0)
                ->whereBetween('o.pay_time', [$start, $end])
                ->whereIn('p.cate_id', $ids)
                ->sum('op.product_num');

            $sale = (int)$onSale + (int)$newCount;
            $purchase = (int)$pv + (int)$rfq;
            $trade = (int)$tradeNum;

            $row = [
                'market_cate_id' => $cateId,
                'cate_name' => $cate['cate_name'],
                'stat_date' => $date,
                'sale_heat' => $sale,
                'purchase_heat' => $purchase,
                'trade_heat' => $trade,
                'sale_wow' => $this->pct($sale, $this->heatValue($cateId, $prev7, 'sale_heat')),
                'purchase_wow' => $this->pct($purchase, $this->heatValue($cateId, $prev7, 'purchase_heat')),
                'trade_wow' => $this->pct($trade, $this->heatValue($cateId, $prev7, 'trade_heat')),
                'sale_yoy' => $this->pct($sale, $this->heatValue($cateId, $prev365, 'sale_heat')),
                'purchase_yoy' => $this->pct($purchase, $this->heatValue($cateId, $prev365, 'purchase_heat')),
                'trade_yoy' => $this->pct($trade, $this->heatValue($cateId, $prev365, 'trade_heat')),
                'detail' => [
                    'on_sale' => (int)$onSale,
                    'new' => (int)$newCount,
                    'pv' => (int)$pv,
                    'rfq' => (int)$rfq,
                    'paid_items' => $trade,
                ],
            ];
            $rows[] = $row;
            if (!$dry) $this->upsert($row);
        }
        return $rows;
    }

    /**
     * 品类洞察：最新热度 + 近 N 天热度序列
     */
    public function insight(int $cateId, int $days = 30)
    {
        $cate = Db::name('meishida_market_cate')->where('market_cate_id', $cateId)->where('status', 1)->find();
        if (!$cate) throw new ValidateException('行情品类不存在');
        $days = max(7, min(90, $days));
        $from = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
        $latest = Db::name('meishida_market_heat')
            ->where('market_cate_id', $cateId)
            ->order('stat_date desc')
            ->find();
        $trend = Db::name('meishida_market_heat')
            ->where('market_cate_id', $cateId)
            ->where('stat_date', '>=', $from)
            ->order('stat_date asc')
            ->select()
            ->toArray();
        return [
            'market_cate_id' => $cateId,
            'cate_name' => $cate['cate_name'],
            'days' => $days,
            'heat' => $latest ?: null,
            'trend' => $trend,
            'has_heat' => (bool)$latest,
        ];
    }

    private function upsert(array $row)
    {
        $exists = Db::name('meishida_market_heat')
            ->where('market_cate_id', $row['market_cate_id'])
            ->where('stat_date', $row['stat_date'])
            ->find();
        $data = [
            'sale_heat' => $row['sale_heat'],
            'purchase_heat' => $row['purchase_heat'],
            'trade_heat' => $row['trade_heat'],
            'sale_wow' => $row['sale_wow'],
            'purchase_wow' => $row['purchase_wow'],
            'trade_wow' => $row['trade_wow'],
            'sale_yoy' => $row['sale_yoy'],
            'purchase_yoy' => $row['purchase_yoy'],
            'trade_yoy' => $row['trade_yoy'],
            'update_time' => date('Y-m-d H:i:s'),
        ];
        if ($exists) {
            Db::name('meishida_market_heat')->where('heat_id', $exists['heat_id'])->update($data);
            return;
        }
        $data['market_cate_id'] = $row['market_cate_id'];
        $data['stat_date'] = $row['stat_date'];
        $data['create_time'] = date('Y-m-d H:i:s');
        Db::name('meishida_market_heat')->insert($data);
    }

    private function heatValue(int $cateId, string $date, string $field)
    {
        $v = Db::name('meishida_market_heat')
            ->where('market_cate_id', $cateId)
            ->where('stat_date', $date)
            ->value($field);
        return $v === null ? 0 : (int)$v;
    }

    private function pct(int $today, int $prev)
    {
        if ($prev <= 0) return 0;
        return round(($today - $prev) / $prev * 100, 2);
    }

    private function cateIds($raw)
    {
        $ids = array_filter(array_map('intval', explode(',', (string)$raw)));
        return array_values(array_unique($ids));
    }
}
