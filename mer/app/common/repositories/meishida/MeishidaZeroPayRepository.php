<?php
// +----------------------------------------------------------------------
// | 每食达：0 元单支付二次确认（P0-② 0 元单保护，2026-12-13）
// +----------------------------------------------------------------------
// | 背景：原 groupOrderPay 在 pay_price==0 时直接 paySuccess()（生产
// |   app/controller/api/store/order/StoreOrder.php:493），券后 0 元 / 拿样 /
// |   金币兑换叠加可造 0 元单并立即置已支付，无人工二次确认，存在刷单/白拿风险。
// |
// | 修复语义：
// |   1) 0 元单支付请求不再直接置已支付，先落「0 元支付确认单」（本表，唯一键
// |      group_order_id 幂等），订单保持未支付（买家可在订单列表看到待付款）；
// |   2) 平台后台确认（/sys/meishida/zero-pay/confirm）→ 走原 paySuccess()
// |      正式置已支付（库存/分润/事件与正常支付同源）；
// |   3) 平台后台拒绝 → 确认单置已拒绝 + 取消未支付订单；
// |   4) 历史已支付的 0 元单不受影响（本表只记录新发生的 0 元支付请求）。
// | 红线：不改变非 0 元单支付链路；不绕过 paySuccess 直接改订单 paid/status。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\repositories\store\order\StoreGroupOrderRepository;
use app\common\repositories\store\order\StoreOrderRepository;
use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Log;

class MeishidaZeroPayRepository
{
    const TABLE = 'meishida_zero_pay';

    const ST_WAIT = 0;       // 待确认
    const ST_CONFIRMED = 1;  // 已确认（已置支付成功）
    const ST_REFUSED = 2;    // 已拒绝（并取消订单）

    const STATUS_TEXT = [
        self::ST_WAIT => '待确认',
        self::ST_CONFIRMED => '已确认',
        self::ST_REFUSED => '已拒绝',
    ];

    /**
     * 创建（或幂等返回）0 元支付确认单
     * @param mixed $groupOrder StoreGroupOrder 模型/数组
     * @return array 确认单行 + created 标记
     */
    public function createPending($groupOrder): array
    {
        $gid = (int)($groupOrder['group_order_id'] ?? 0);
        if ($gid <= 0) throw new ValidateException('订单不存在');
        if ((int)($groupOrder['paid'] ?? 0) === 1) throw new ValidateException('订单已支付，无需重复支付');
        if (round((float)($groupOrder['pay_price'] ?? -1), 2) != 0.0) throw new ValidateException('该订单实付不为 0 元，不能走 0 元确认');
        if ((int)($groupOrder['is_del'] ?? 0) === 1) throw new ValidateException('订单已取消，请重新下单');

        $existing = Db::name(self::TABLE)->where('group_order_id', $gid)->find();
        if ($existing) {
            if ((int)$existing['status'] === self::ST_REFUSED) {
                throw new ValidateException('0 元订单已被平台拒绝，请重新下单或联系客服');
            }
            if ((int)$existing['status'] === self::ST_CONFIRMED) {
                // 已确认但订单仍未支付（异常态，例如确认后取消）：提示勿重复提交
                return $existing + ['created' => false];
            }
            return $existing + ['created' => false];
        }

        $uid = (int)($groupOrder['uid'] ?? 0);
        $merId = 0;
        try {
            $first = $groupOrder['orderList'][0] ?? null;
            if ($first) $merId = (int)($first['mer_id'] ?? 0);
        } catch (\Throwable $e) {
            $merId = 0;
        }
        if ($merId <= 0) {
            $merId = (int)Db::name('store_order')->where('group_order_id', $gid)->value('mer_id');
        }
        $now = date('Y-m-d H:i:s');
        try {
            $id = (int)Db::name(self::TABLE)->insertGetId([
                'group_order_id' => $gid,
                'group_order_sn' => (string)($groupOrder['group_order_sn'] ?? ''),
                'uid' => $uid,
                'mer_id' => $merId,
                'pay_price' => number_format((float)($groupOrder['pay_price'] ?? 0), 2, '.', ''),
                'status' => self::ST_WAIT,
                'remark' => '0 元订单待平台确认',
                'create_time' => $now,
                'update_time' => $now,
            ]);
        } catch (\Throwable $e) {
            // 并发点击撞唯一键：回读幂等
            $row = Db::name(self::TABLE)->where('group_order_id', $gid)->find();
            if ($row) return $row + ['created' => false];
            Log::error('[msd:zero-pay] create fail gid=' . $gid . ' err=' . $e->getMessage());
            throw new ValidateException('0 元支付确认单创建失败，请稍后重试');
        }
        Log::info('[msd:zero-pay] pending created id=' . $id . ' gid=' . $gid . ' uid=' . $uid
            . ' mer_id=' . $merId . ' pay_price=' . ($groupOrder['pay_price'] ?? ''));
        return Db::name(self::TABLE)->where('id', $id)->find() + ['created' => true];
    }

    /**
     * 平台确认：0 元单正式置支付成功（与原支付成功链路同源）
     */
    public function confirm(int $id, int $adminId, string $remark = ''): array
    {
        $remark = trim($remark);
        if (mb_strlen($remark) > 200) throw new ValidateException('备注不超过 200 字');
        $already = false;
        $groupOrderId = 0;
        $buyerUid = 0;
        Db::transaction(function () use ($id, $adminId, $remark, &$already, &$groupOrderId, &$buyerUid) {
            $row = Db::name(self::TABLE)->where('id', $id)->lock(true)->find();
            if (!$row) throw new ValidateException('0 元支付确认单不存在');
            $groupOrderId = (int)$row['group_order_id'];
            $buyerUid = (int)$row['uid'];
            if ((int)$row['status'] === self::ST_CONFIRMED) {
                $already = true;
                return;
            }
            if ((int)$row['status'] === self::ST_REFUSED) {
                throw new ValidateException('该确认单已拒绝，不能确认');
            }
            /** @var StoreGroupOrderRepository $groupRepo */
            $groupRepo = app()->make(StoreGroupOrderRepository::class);
            $groupOrder = $groupRepo->getWhere(['group_order_id' => $groupOrderId]);
            if (!$groupOrder) throw new ValidateException('订单不存在');
            if ((int)$groupOrder['is_del'] === 1) throw new ValidateException('订单已取消，不能确认');
            $now = date('Y-m-d H:i:s');
            if ((int)$groupOrder['paid'] === 1) {
                // 订单已通过其它路径置已支付：确认单只做闭环，不重复触发支付成功
                Db::name(self::TABLE)->where('id', $id)->update([
                    'status' => self::ST_CONFIRMED,
                    'confirm_admin_id' => $adminId,
                    'confirm_time' => $now,
                    'remark' => mb_strcut('订单已支付，确认单闭环' . ($remark !== '' ? '：' . $remark : ''), 0, 255, 'UTF-8'),
                    'update_time' => $now,
                ]);
                $already = true;
                return;
            }
            if (round((float)$groupOrder['pay_price'], 2) != 0.0) {
                throw new ValidateException('该订单实付不为 0 元，不能走 0 元确认');
            }
            // 正式置支付成功：库存/状态链/分润/事件与正常支付同源
            app()->make(StoreOrderRepository::class)->paySuccess($groupOrder);
            Db::name(self::TABLE)->where('id', $id)->update([
                'status' => self::ST_CONFIRMED,
                'confirm_admin_id' => $adminId,
                'confirm_time' => $now,
                'remark' => mb_strcut('平台确认 0 元订单' . ($remark !== '' ? '：' . $remark : ''), 0, 255, 'UTF-8'),
                'update_time' => $now,
            ]);
            Log::info('[msd:zero-pay] confirmed id=' . $id . ' gid=' . $groupOrderId
                . ' admin_id=' . $adminId . ' remark=' . $remark);
        });

        $detail = $this->detail($id);
        $detail['already_confirmed'] = $already;
        // 站内信通知买家（异常内吞，不影响确认结果）
        try {
            $orderSn = (string)($detail['group_order_sn'] ?? '');
            app()->make(\app\common\services\meishida\NoticeCenterService::class)->push(
                $buyerUid,
                'order',
                '0 元订单已确认',
                '您的 0 元订单' . ($orderSn !== '' ? '（' . $orderSn . '）' : '') . '已确认生效，可正常查看订单进度',
                '/pages/meishida-order/orders?tab=undeliver',
                0
            );
        } catch (\Throwable $e) {
            Log::warning('[msd:zero-pay] notice push fail id=' . $id . ' err=' . $e->getMessage());
        }
        return $detail;
    }

    /** 平台拒绝：确认单置拒绝 + 取消未支付订单 */
    public function refuse(int $id, int $adminId, string $remark): array
    {
        $remark = trim($remark);
        if ($remark === '') throw new ValidateException('请填写拒绝原因');
        if (mb_strlen($remark) > 200) throw new ValidateException('拒绝原因不超过 200 字');
        $already = false;
        $groupOrderId = 0;
        Db::transaction(function () use ($id, $adminId, $remark, &$already, &$groupOrderId) {
            $row = Db::name(self::TABLE)->where('id', $id)->lock(true)->find();
            if (!$row) throw new ValidateException('0 元支付确认单不存在');
            $groupOrderId = (int)$row['group_order_id'];
            if ((int)$row['status'] === self::ST_REFUSED) {
                $already = true;
                return;
            }
            if ((int)$row['status'] === self::ST_CONFIRMED) {
                throw new ValidateException('该确认单已确认，不能拒绝');
            }
            $now = date('Y-m-d H:i:s');
            Db::name(self::TABLE)->where('id', $id)->update([
                'status' => self::ST_REFUSED,
                'confirm_admin_id' => $adminId,
                'confirm_time' => $now,
                'remark' => mb_strcut('平台拒绝 0 元订单：' . $remark, 0, 255, 'UTF-8'),
                'update_time' => $now,
            ]);
            Log::info('[msd:zero-pay] refused id=' . $id . ' gid=' . $groupOrderId
                . ' admin_id=' . $adminId . ' remark=' . $remark);
        });
        // 关闭未支付订单（复用取消逻辑；失败只记日志，不改变拒绝结果）
        try {
            app()->make(StoreGroupOrderRepository::class)->cancel($groupOrderId, null);
        } catch (\Throwable $e) {
            Log::warning('[msd:zero-pay] cancel order fail gid=' . $groupOrderId . ' err=' . $e->getMessage());
        }
        $detail = $this->detail($id);
        $detail['already_refused'] = $already;
        return $detail;
    }

    /** 平台后台列表（status/keyword/日期筛选） */
    public function adminList(array $where, int $page, int $limit): array
    {
        $count = (int)$this->adminQuery($where)->count();
        $list = $this->adminQuery($where)->order('id DESC')->page($page, $limit)->select()->toArray();
        return ['count' => $count, 'list' => $this->decorate($list)];
    }

    /** 平台后台状态计数 */
    public function summary(): array
    {
        $rows = Db::name(self::TABLE)->field('status,COUNT(*) c')->group('status')->select()->toArray();
        $map = [self::ST_WAIT => 0, self::ST_CONFIRMED => 0, self::ST_REFUSED => 0, 'total' => 0];
        foreach ($rows as $r) {
            $map[(int)$r['status']] = (int)$r['c'];
            $map['total'] += (int)$r['c'];
        }
        return $map;
    }

    /** 单条 */
    public function detail(int $id): array
    {
        $row = Db::name(self::TABLE)->where('id', $id)->find();
        if (!$row) throw new ValidateException('0 元支付确认单不存在');
        $rows = $this->decorate([$row]);
        $detail = $rows[0];
        $order = Db::name('store_group_order')->where('group_order_id', (int)$row['group_order_id'])
            ->field('group_order_id,group_order_sn,uid,paid,pay_price,pay_type,is_del,create_time,pay_time')->find();
        $detail['group_order'] = $order ?: null;
        // 订单内商品摘要（后台确认前核对）
        $detail['products'] = Db::name('store_order_product')
            ->alias('p')->join('store_order o', 'o.order_id = p.order_id')
            ->where('o.group_order_id', (int)$row['group_order_id'])
            ->field('p.order_product_id,p.order_id,p.product_id,p.product_sku,p.product_num,p.product_price,p.total_price')
            ->limit(20)->select()->toArray();
        return $detail;
    }

    private function adminQuery(array $where)
    {
        $q = Db::name(self::TABLE);
        $status = $where['status'] ?? '';
        if ($status !== '' && $status !== null) $q->where('status', (int)$status);
        $keyword = trim((string)($where['keyword'] ?? ''));
        if ($keyword !== '') {
            $q->where(function ($qq) use ($keyword) {
                $qq->where('group_order_sn', 'like', '%' . $keyword . '%')
                    ->whereOr('group_order_id', (int)$keyword)
                    ->whereOr('uid', (int)$keyword);
            });
        }
        $startDate = trim((string)($where['start_date'] ?? ''));
        $endDate = trim((string)($where['end_date'] ?? ''));
        if ($startDate !== '') $q->where('create_time', '>=', $startDate . ' 00:00:00');
        if ($endDate !== '') $q->where('create_time', '<=', $endDate . ' 23:59:59');
        return $q;
    }

    private function decorate(array $list): array
    {
        if (!$list) return [];
        foreach ($list as &$r) {
            $st = (int)($r['status'] ?? self::ST_WAIT);
            $r['status_text'] = self::STATUS_TEXT[$st] ?? '未知';
            $r['create_time_text'] = !empty($r['create_time']) ? (string)$r['create_time'] : '';
            $r['confirm_time_text'] = !empty($r['confirm_time']) ? (string)$r['confirm_time'] : '';
            $r['can_confirm'] = ($st === self::ST_WAIT);
            $r['can_refuse'] = ($st === self::ST_WAIT);
        }
        unset($r);
        return $list;
    }
}
