<?php
// +----------------------------------------------------------------------
// | 每食达二开：人气榜周快照（D-456）
// | 口径：本周（ISO 周，周一 00:00 起）已支付订单的商品件数
// | 表：eb_meishida_rank_snapshot（period_type=week / rank_type=product|shop）
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;

class MeishidaRankRepository
{
    const TABLE = 'meishida_rank_snapshot';
    const TOP = 20;

    /** 生成指定周快照（默认本周），返回各榜写入条数 */
    public function build(?string $week = null): array
    {
        [$periodKey, $start, $end] = $this->window($week);
        $productRows = $this->weekRows('product', $start, $end);
        $shopRows = $this->weekRows('shop', $start, $end);
        $now = time();

        Db::transaction(function () use ($periodKey, $productRows, $shopRows, $now) {
            foreach (['product' => $productRows, 'shop' => $shopRows] as $type => $rows) {
                Db::name(self::TABLE)->where('period_type', 'week')->where('period_key', $periodKey)
                    ->where('rank_type', $type)->delete();
                $insert = [];
                foreach ($rows as $i => $row) {
                    $insert[] = [
                        'period_type' => 'week',
                        'period_key' => $periodKey,
                        'rank_type' => $type,
                        'rank_no' => $i + 1,
                        'target_id' => (int)$row['target_id'],
                        'score' => (int)$row['score'],
                        'create_time' => $now,
                    ];
                }
                if ($insert) Db::name(self::TABLE)->insertAll($insert);
            }
        });

        return [
            'period_key' => $periodKey,
            'period_label' => $this->label($periodKey),
            'product' => count($productRows),
            'shop' => count($shopRows),
        ];
    }

    /** 最新周快照列表（含周期信息） */
    public function latest(string $rankType, int $limit = self::TOP): array
    {
        $periodKey = (string)Db::name(self::TABLE)->where('period_type', 'week')
            ->where('rank_type', $rankType)->order('period_key DESC')->value('period_key');
        if ($periodKey === '') {
            return ['period_key' => '', 'period_label' => '', 'updated_at' => '', 'list' => []];
        }
        $rows = Db::name(self::TABLE)->where('period_type', 'week')->where('period_key', $periodKey)
            ->where('rank_type', $rankType)->order('rank_no ASC')->limit($limit)
            ->field('rank_no,target_id,score,create_time')->select()->toArray();
        $updated = 0;
        foreach ($rows as &$row) {
            $updated = max($updated, (int)$row['create_time']);
            $row['rank_no'] = (int)$row['rank_no'];
            $row['target_id'] = (int)$row['target_id'];
            $row['score'] = (int)$row['score'];
            unset($row['create_time']);
        }
        unset($row);
        return [
            'period_key' => $periodKey,
            'period_label' => $this->label($periodKey),
            'updated_at' => $updated ? date('Y-m-d H:i', $updated) : '',
            'list' => $rows,
        ];
    }

    private function weekRows(string $type, int $start, int $end): array
    {
        $query = Db::name('store_order_product')->alias('op')
            ->join('store_order o', 'o.order_id = op.order_id')
            ->where('o.paid', 1)->where('o.is_del', 0)
            ->where('o.pay_time', '>=', date('Y-m-d H:i:s', $start))
            ->where('o.pay_time', '<', date('Y-m-d H:i:s', $end));
        if ($type === 'product') {
            return $query->field('op.product_id AS target_id, SUM(op.product_num) AS score')
                ->group('op.product_id')->order('score DESC, op.product_id DESC')
                ->limit(self::TOP)->select()->toArray();
        }
        return $query->field('o.mer_id AS target_id, SUM(op.product_num) AS score')
            ->group('o.mer_id')->order('score DESC, o.mer_id DESC')
            ->limit(self::TOP)->select()->toArray();
    }

    /** @return array{0:string,1:int,2:int} */
    private function window(?string $week): array
    {
        $start = 0;
        if ($week && preg_match('/^\d{4}-W\d{2}$/', $week)) {
            [$y, $w] = explode('-W', $week);
            $start = (int)strtotime($y . 'W' . $w . '1 00:00:00');
        }
        if ($start <= 0) $start = (int)strtotime('monday this week 00:00:00');
        return [date('o-\WW', $start), $start, $start + 7 * 86400];
    }

    private function label(string $periodKey): string
    {
        if (!preg_match('/^(\d{4})-W(\d{2})$/', $periodKey, $m)) return '';
        $start = (int)strtotime($m[1] . 'W' . $m[2] . '1 00:00:00');
        if ($start <= 0) return '';
        return date('m.d', $start) . '–' . date('m.d', $start + 6 * 86400);
    }
}
