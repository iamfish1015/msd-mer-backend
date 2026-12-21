<?php
// +----------------------------------------------------------------------
// | 每食达二开：商品详情扩展（D-702）
// | 只做只读统计与券后价计算：浏览数、感兴趣数、评价数、好评率、券后/新人价
// | 红线：不改商品价格、不下发成本；券价仅在满足门槛且券有效时计算
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Cache;
use think\facade\Db;
use app\common\services\meishida\RatingVisibilityService;

class ProductDetailExtRepository
{
    /**
     * 在商品详情响应上追加统计与价格扩展字段
     */
    public function extend(array $data, int $uid): array
    {
        $id = (int)($data['product_id'] ?? 0);
        $merId = (int)($data['mer_id'] ?? 0);
        if (!$id) return $data;

        // 浏览数：同一用户同一商品每天只 +1，避免刷新刷量
        if ($uid > 0) {
            $key = 'msd_pv:' . $uid . ':' . $id . ':' . date('Ymd');
            if (!Cache::get($key)) {
                Db::name('store_product')->where('product_id', $id)->inc('browse', 1)->update();
                Cache::set($key, 1, 86400);
            }
        }

        $row = Db::name('store_product')->where('product_id', $id)
            ->field('browse,care_count,sales,rate,reply_count')->find() ?: [];
        $interest = (int)Db::name('user_relation')
            ->where('type', 1)->where('type_id', $id)->count();

        // 2026-12-14：评分展示关闭期，详情统计里的评价数/好评率置 0/空；顶层 rate 置空
        $ratingOn = RatingVisibilityService::enabled();
        $data['meishida_stats'] = [
            'view_users' => (int)($row['browse'] ?? 0),
            'interest_users' => $interest,
            'reply_count' => $ratingOn ? (int)($row['reply_count'] ?? 0) : 0,
            'reply_rate' => $ratingOn ? (string)($row['rate'] ?? '') : '',
            'sales' => (int)($row['sales'] ?? 0),
        ];
        if (!$ratingOn) {
            $data['rate'] = '';
            $data['reply_count'] = 0;
        }
        $data['meishida_price_extra'] = $this->couponExtra($merId, $id, (float)($data['price'] ?? 0));
        return $data;
    }

    /**
     * 计算店铺券后的最低价与新人价；无可用券时全部为 0
     */
    private function couponExtra(int $merId, int $productId, float $price): array
    {
        $out = [
            'newcomer_price' => 0,
            'newcomer_coupon' => 0,
            'after_coupon_price' => 0,
            'coupon_price' => 0,
            'coupon_title' => '',
            'coupon_end' => 0,
        ];
        if ($merId <= 0 || $price <= 0) return $out;

        $now = time();
        $rows = Db::name('store_coupon')
            ->where('mer_id', $merId)->where('status', 1)->where('is_del', 0)
            ->where('type', '<', 10)->whereIn('send_type', [0, 2])
            ->select()->toArray();

        foreach ($rows as $c) {
            if ((int)($c['is_limited'] ?? 0) === 1 && (int)($c['remain_count'] ?? 0) <= 0) continue;
            $start = $this->ts($c['start_time'] ?? 0);
            $end = $this->ts($c['end_time'] ?? 0);
            if ((int)($c['is_timeout'] ?? 0) === 1) {
                if ($start && $start > $now) continue;
                if ($end && $end < $now) continue;
            }
            if ((int)($c['coupon_type'] ?? 0) === 1) {
                $useEnd = $this->ts($c['use_end_time'] ?? 0);
                if ($useEnd && $useEnd < $now) continue;
            }
            if ((int)($c['type'] ?? 0) === 1) {
                $hit = Db::name('store_coupon_product')
                    ->where('coupon_id', $c['coupon_id'])->where('product_id', $productId)->count();
                if (!$hit) continue;
            }
            if ($price < (float)($c['use_min_price'] ?? 0)) continue;

            $after = max(0, round($price - (float)($c['coupon_price'] ?? 0), 2));
            if ((int)($c['send_type'] ?? 0) === 2) {
                if (!$out['newcomer_price'] || $after < $out['newcomer_price']) {
                    $out['newcomer_price'] = $after;
                    $out['newcomer_coupon'] = (float)$c['coupon_price'];
                }
            } elseif (!$out['after_coupon_price'] || $after < $out['after_coupon_price']) {
                $out['after_coupon_price'] = $after;
                $out['coupon_price'] = (float)$c['coupon_price'];
                $out['coupon_title'] = (string)($c['title'] ?? '');
                $out['coupon_end'] = ((int)($c['is_timeout'] ?? 0) === 1) ? $end : 0;
            }
        }
        return $out;
    }

    private function ts($value): int
    {
        if (!$value) return 0;
        if (is_numeric($value)) return (int)$value;
        $t = strtotime((string)$value);
        return $t ?: 0;
    }
}
