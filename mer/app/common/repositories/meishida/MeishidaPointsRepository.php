<?php
// +----------------------------------------------------------------------
// | 每食达二开：G5 积分兑换（D-514）
// | 权益只做有真实执行点的两类：运费补贴平台券 / 拿样额度 +1
// | 兑换四步（扣积分、扣库存、写记录、发权益）同一事务，失败回滚
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\model\store\coupon\StoreCoupon;
use app\common\repositories\store\coupon\StoreCouponRepository;
use app\common\repositories\user\UserBillRepository;
use think\exception\ValidateException;
use think\facade\Db;

class MeishidaPointsRepository
{
    const GOODS = 'meishida_points_goods';
    const EXCHANGE = 'meishida_points_exchange';

    /**
     * 可兑换权益列表（含本月已兑/是否可兑）
     */
    public function goods(int $uid): array
    {
        $user = Db::name('user')->where('uid', $uid)->field('uid,integral')->find();
        $integral = (int)($user['integral'] ?? 0);
        $monthStart = date('Y-m-01 00:00:00');
        $rows = Db::name(self::GOODS)->where('status', 1)
            ->order('sort desc,goods_id asc')->select()->toArray();
        $list = [];
        foreach ($rows as $row) {
            $used = (int)Db::name(self::EXCHANGE)
                ->where('uid', $uid)
                ->where('goods_id', (int)$row['goods_id'])
                ->where('status', 1)
                ->where('create_time', '>=', $monthStart)
                ->count();
            $limit = (int)$row['exchange_limit'];
            $stock = (int)$row['stock'];
            $cost = (int)$row['cost_points'];
            $list[] = [
                'goods_id' => (int)$row['goods_id'],
                'type' => (string)$row['type'],
                'name' => (string)$row['name'],
                'cost_points' => $cost,
                'stock' => $stock,
                'exchange_limit' => $limit,
                'validity_days' => (int)$row['validity_days'],
                'monthly_used' => $used,
                'can_exchange' => $stock > 0 && $integral >= $cost && ($limit === 0 || $used < $limit),
                'reason' => $stock <= 0 ? '已兑完' : ($integral < $cost ? '积分不足' : (($limit > 0 && $used >= $limit) ? '本月已兑换' : '')),
            ];
        }
        return ['integral' => $integral, 'list' => $list];
    }

    /**
     * 兑换权益
     */
    public function exchange(int $uid, int $goodsId): array
    {
        return Db::transaction(function () use ($uid, $goodsId) {
            $goods = Db::name(self::GOODS)->where('goods_id', $goodsId)->where('status', 1)->lock(true)->find();
            if (!$goods) throw new ValidateException('权益不存在或已下架');
            if ((int)$goods['stock'] <= 0) throw new ValidateException('该权益已兑完');

            $limit = (int)$goods['exchange_limit'];
            $monthStart = date('Y-m-01 00:00:00');
            if ($limit > 0) {
                $used = (int)Db::name(self::EXCHANGE)
                    ->where('uid', $uid)
                    ->where('goods_id', $goodsId)
                    ->where('status', 1)
                    ->where('create_time', '>=', $monthStart)
                    ->count();
                if ($used >= $limit) throw new ValidateException('本月已兑换该权益');
            }

            $cost = (int)$goods['cost_points'];
            $user = Db::name('user')->where('uid', $uid)->field('uid,integral')->find();
            if (!$user) throw new ValidateException('用户不存在');
            if ((int)$user['integral'] < $cost) throw new ValidateException('积分不足');

            $affected = Db::name('user')->where('uid', $uid)->where('integral', '>=', $cost)
                ->dec('integral', $cost)->update();
            if (!$affected) throw new ValidateException('积分不足');

            $affectedStock = Db::name(self::GOODS)->where('goods_id', $goodsId)->where('stock', '>', 0)
                ->dec('stock', 1)->update();
            if (!$affectedStock) throw new ValidateException('该权益已兑完');

            $now = date('Y-m-d H:i:s');
            $exchangeId = (int)Db::name(self::EXCHANGE)->insertGetId([
                'uid' => $uid,
                'goods_id' => $goodsId,
                'type' => (string)$goods['type'],
                'points' => $cost,
                'status' => 0,
                'coupon_id' => 0,
                'right_expire_time' => null,
                'create_time' => $now,
                'update_time' => $now,
            ]);

            $couponId = 0;
            $rightExpire = null;
            $validityDays = max(1, (int)$goods['validity_days']);
            if ($goods['type'] === 'shipping_coupon') {
                $couponId = $this->issueShippingCoupon($uid, $goods, $exchangeId, $validityDays);
                Db::name(self::EXCHANGE)->where('exchange_id', $exchangeId)->update([
                    'coupon_id' => $couponId,
                    'status' => 1,
                    'update_time' => date('Y-m-d H:i:s'),
                ]);
            } elseif ($goods['type'] === 'sample_priority') {
                $rightExpire = date('Y-m-d H:i:s', time() + $validityDays * 86400);
                Db::name(self::EXCHANGE)->where('exchange_id', $exchangeId)->update([
                    'right_expire_time' => $rightExpire,
                    'status' => 1,
                    'update_time' => date('Y-m-d H:i:s'),
                ]);
            } else {
                throw new ValidateException('权益类型不支持');
            }

            $balance = (int)Db::name('user')->where('uid', $uid)->value('integral');
            app()->make(UserBillRepository::class)->decBill($uid, 'integral', 'sys_dec', [
                'link_id' => $exchangeId,
                'status' => 1,
                'title' => '积分兑换',
                'number' => $cost,
                'mark' => '积分兑换：' . $goods['name'],
                'balance' => $balance,
            ]);

            return [
                'exchange_id' => $exchangeId,
                'type' => (string)$goods['type'],
                'name' => (string)$goods['name'],
                'points' => $cost,
                'integral' => $balance,
                'coupon_id' => $couponId,
                'right_expire_time' => $rightExpire,
            ];
        });
    }

    /**
     * 兑换记录
     */
    public function records(int $uid, int $page, int $limit): array
    {
        $query = Db::name(self::EXCHANGE)->alias('e')
            ->join(self::GOODS . ' g', 'g.goods_id = e.goods_id', 'left')
            ->where('e.uid', $uid);
        $count = (clone $query)->count();
        $list = $query->field('e.*,g.name,g.validity_days')
            ->order('e.exchange_id desc')->page($page, $limit)->select()->toArray();
        foreach ($list as &$item) {
            $item['status_text'] = (int)$item['status'] === 1 ? '已发放' : ((int)$item['status'] === -1 ? '发放失败' : '待发放');
        }
        unset($item);
        return compact('count', 'list');
    }

    /**
     * 发 5 元无门槛平台券（type=10 / mer_id=0）
     */
    private function issueShippingCoupon(int $uid, array $goods, int $exchangeId, int $validityDays): int
    {
        $now = time();
        $couponPrice = 5.00;
        $couponId = (int)Db::name('store_coupon')->insertGetId([
            'mer_id' => 0,
            'is_timeout' => 0,
            'start_time' => date('Y-m-d H:i:s', $now),
            'end_time' => date('Y-m-d H:i:s', $now + $validityDays * 86400),
            'is_limited' => 1,
            'total_count' => 1,
            'remain_count' => 1,
            'send_type' => 0,
            'full_reduction' => 0,
            'title' => '积分兑换-' . $goods['name'] . '-' . $exchangeId,
            'coupon_price' => number_format($couponPrice, 2, '.', ''),
            'use_min_price' => 0,
            'coupon_type' => 0,
            'coupon_time' => $validityDays,
            'use_start_time' => null,
            'use_end_time' => null,
            'sort' => 1,
            'status' => 1,
            'type' => 10,
            'is_del' => 0,
            'create_time' => date('Y-m-d H:i:s', $now),
        ]);
        $coupon = StoreCoupon::find($couponId);
        if (!$coupon) throw new ValidateException('券创建失败');
        app()->make(StoreCouponRepository::class)->sendCoupon($coupon, $uid, 'send');
        return $couponId;
    }
}
