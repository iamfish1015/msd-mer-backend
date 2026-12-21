<?php
// +----------------------------------------------------------------------
// | 每食达二开：场景热度聚合仓库（D-794）
// | 口径与 MarketHeatRepository 一致，但按 scene_cate 映射聚合：
// |   售卖 = 在售商品数 + 当日上新商品数
// |   采购 = 商品浏览 PV + 当日新建 RFQ
// |   交易 = 当日已支付订单商品件数（排除退款行）
// | 同一商品分类可服务多个场景，场景热度不跨场景相加。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;
use think\exception\ValidateException;

class SceneHeatRepository
{
    public function aggregate(string $date, bool $dry = false): array
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date)) {
            throw new ValidateException('日期格式应为 YYYY-MM-DD');
        }
        $start = $date . ' 00:00:00';
        $end = $date . ' 23:59:59';
        $tsStart = strtotime($start);
        $tsEnd = strtotime($end);
        $prev7 = date('Y-m-d', strtotime($date . ' -7 days'));

        $scenes = Db::name('meishida_scene_cate')->where('status', 1)
            ->order('sort asc')->select()->toArray();
        $rows = [];
        foreach ($scenes as $scene) {
            $sceneKey = (string)$scene['scene_key'];
            $ids = $this->cateIds($scene['store_cate_ids']);
            if (!$ids) {
                $rows[] = [
                    'scene_key' => $sceneKey,
                    'scene_name' => $scene['scene_name'],
                    'sale_heat' => 0, 'purchase_heat' => 0, 'trade_heat' => 0,
                    'skipped' => true,
                ];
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
                'stat_date' => $date,
                'scene_key' => $sceneKey,
                'scene_name' => $scene['scene_name'],
                'sale_heat' => $sale,
                'purchase_heat' => $purchase,
                'trade_heat' => $trade,
                'sale_wow' => $this->pct($sale, $this->heatValue($sceneKey, $prev7, 'sale_heat')),
                'purchase_wow' => $this->pct($purchase, $this->heatValue($sceneKey, $prev7, 'purchase_heat')),
                'trade_wow' => $this->pct($trade, $this->heatValue($sceneKey, $prev7, 'trade_heat')),
                'detail_json' => json_encode([
                    'on_sale' => (int)$onSale,
                    'new' => (int)$newCount,
                    'pv' => (int)$pv,
                    'rfq' => (int)$rfq,
                    'paid_items' => $trade,
                ], JSON_UNESCAPED_UNICODE),
            ];
            $rows[] = $row;
            if (!$dry) $this->upsert($row);
        }
        return $rows;
    }

    /**
     * 近 N 天场景热度汇总；默认取表内最新日期，避免当天数据未跑时空白
     */
    public function week(int $days = 7, string $end = ''): array
    {
        $days = max(1, min(30, $days));
        if ($end === '') {
            $end = (string)Db::name('meishida_scene_heat')->max('stat_date');
        }
        if (!$end) $end = date('Y-m-d');
        $start = date('Y-m-d', strtotime($end . ' -' . ($days - 1) . ' days'));

        $list = Db::name('meishida_scene_cate')->where('status', 1)
            ->order('sort asc')->select()->toArray();
        $heatRows = Db::name('meishida_scene_heat')
            ->whereBetween('stat_date', [$start, $end])
            ->order('stat_date asc')->select()->toArray();
        $map = [];
        foreach ($heatRows as $r) {
            $key = (string)$r['scene_key'];
            if (!isset($map[$key])) {
                $map[$key] = [
                    'scene_key' => $key,
                    'scene_name' => $r['scene_name'],
                    'sale' => 0,
                    'purchase' => 0,
                    'trade' => 0,
                    'sale_wow' => 0,
                    'purchase_wow' => 0,
                    'trade_wow' => 0,
                    'days' => 0,
                ];
            }
            $map[$key]['sale'] += (int)$r['sale_heat'];
            $map[$key]['purchase'] += (int)$r['purchase_heat'];
            $map[$key]['trade'] += (int)$r['trade_heat'];
            $map[$key]['sale_wow'] = (float)$r['sale_wow'];
            $map[$key]['purchase_wow'] = (float)$r['purchase_wow'];
            $map[$key]['trade_wow'] = (float)$r['trade_wow'];
            $map[$key]['days']++;
        }

        $result = [];
        foreach ($list as $s) {
            $key = (string)$s['scene_key'];
            $item = $map[$key] ?? [
                'scene_key' => $key,
                'scene_name' => $s['scene_name'],
                'sale' => 0, 'purchase' => 0, 'trade' => 0,
                'sale_wow' => 0, 'purchase_wow' => 0, 'trade_wow' => 0,
                'days' => 0,
            ];
            $item['scene_name'] = $s['scene_name'];
            $result[] = $item;
        }
        usort($result, function ($a, $b) {
            return ($b['sale'] <=> $a['sale']) ?: ($b['trade'] <=> $a['trade']);
        });
        return [
            'start_date' => $start,
            'end_date' => $end,
            'days' => $days,
            'list' => $result,
        ];
    }

    private function cateIds($raw): array
    {
        $ids = [];
        foreach (explode(',', (string)$raw) as $v) {
            $v = (int)trim($v);
            if ($v > 0) $ids[] = $v;
        }
        return array_values(array_unique($ids));
    }

    private function heatValue(string $sceneKey, string $date, string $field): int
    {
        $row = Db::name('meishida_scene_heat')
            ->where('scene_key', $sceneKey)->where('stat_date', $date)->find();
        return $row ? (int)$row[$field] : 0;
    }

    private function pct(int $today, int $prev): float
    {
        if ($prev <= 0) return 0;
        return round(($today - $prev) / $prev * 100, 2);
    }

    private function upsert(array $row): void
    {
        $exists = Db::name('meishida_scene_heat')
            ->where('stat_date', $row['stat_date'])
            ->where('scene_key', $row['scene_key'])
            ->find();
        if ($exists) {
            Db::name('meishida_scene_heat')->where('heat_id', $exists['heat_id'])->update($row);
        } else {
            Db::name('meishida_scene_heat')->insert($row);
        }
    }
}
