<?php
// +----------------------------------------------------------------------
// | 每食达二开：G6 佣金月结 + 防刷（D-518）
// | 口径：
// |   1) 一级 3%，基数 = 订单实付 - 运费；确认收货所在月结算；
// |   2) 仅 paid=1、status in (2,3)、无售后/退款的订单；
// |   3) 自购、同手机号、同 openid、同收货手机号 → 排除（status=2 + reason）；
// |   4) 月结幂等：order_id 唯一；--dry-run 不写库；
// |   5) 入账直接加 eb_user.brokerage_price + 佣金流水（status=1），不依赖原生解冻任务。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use app\common\repositories\user\UserBillRepository;
use think\exception\ValidateException;
use think\facade\Db;

class MeishidaBrokerageRepository
{
    const SETTLE = 'meishida_brokerage_settle';
    const RATE = 0.03;

    /**
     * 月结
     * @return array 汇总 + 明细预览
     */
    public function settle(string $month, bool $dryRun = false): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) throw new ValidateException('月份格式应为 YYYY-MM');
        $start = $month . '-01 00:00:00';
        $end = date('Y-m-t 23:59:59', strtotime($start));
        $batchNo = 'MSD' . str_replace('-', '', $month) . '-' . date('YmdHis');

        $orderIds = Db::name('store_order_status')
            ->where('change_type', 'take')
            ->whereBetween('change_time', [$start, $end])
            ->group('order_id')->column('order_id');
        if (!$orderIds) {
            return ['month' => $month, 'batch_no' => $batchNo, 'scanned' => 0, 'settled' => 0,
                'excluded' => 0, 'skipped' => 0, 'amount' => '0.00', 'dry_run' => $dryRun, 'rows' => []];
        }

        $takeTimes = Db::name('store_order_status')
            ->where('change_type', 'take')->whereBetween('change_time', [$start, $end])
            ->whereIn('order_id', $orderIds)
            ->group('order_id')->field('order_id,MIN(change_time) take_time')
            ->select()->toArray();
        $takeMap = array_column($takeTimes, 'take_time', 'order_id');

        $orders = Db::name('store_order')->whereIn('order_id', $orderIds)
            ->where('paid', 1)->where('is_del', 0)->whereIn('status', [2, 3])
            ->field('order_id,order_sn,uid,mer_id,pay_price,total_postage,user_phone,status,pay_time')
            ->order('order_id asc')->select()->toArray();
        if (!$orders) {
            return ['month' => $month, 'batch_no' => $batchNo, 'scanned' => 0, 'settled' => 0,
                'excluded' => 0, 'skipped' => 0, 'amount' => '0.00', 'dry_run' => $dryRun, 'rows' => []];
        }

        $binds = Db::name('meishida_invite_bind')->whereIn('uid', array_column($orders, 'uid'))
            ->field('uid,staff_uid,mer_id')->select()->toArray();
        $bindMap = array_column($binds, null, 'uid');

        $settled = 0;
        $excluded = 0;
        $skipped = 0;
        $amount = '0.00';
        $rows = [];
        foreach ($orders as $order) {
            $uid = (int)$order['uid'];
            $orderId = (int)$order['order_id'];
            $bind = $bindMap[$uid] ?? null;
            if (!$bind) { $skipped++; continue; }
            if (Db::name(self::SETTLE)->where('order_id', $orderId)->find()) { $skipped++; continue; }

            $staffUid = (int)$bind['staff_uid'];
            $base = bcsub((string)$order['pay_price'], (string)$order['total_postage'], 2);
            if (bccomp($base, '0', 2) < 0) $base = '0.00';
            $reason = $this->excludeReason($order, $uid, $staffUid);
            $commission = $reason === '' ? bcmul($base, (string)self::RATE, 2) : '0.00';
            $takeTime = $takeMap[$orderId] ?? null;
            $row = [
                'batch_no' => $batchNo,
                'order_id' => $orderId,
                'order_sn' => (string)$order['order_sn'],
                'uid' => $uid,
                'spread_uid' => $staffUid,
                'staff_uid' => $staffUid,
                'mer_id' => (int)$bind['mer_id'],
                'base_amount' => $base,
                'rate' => self::RATE,
                'commission' => $commission,
                'status' => $reason === '' ? 1 : 2,
                'reason' => $reason,
                'settle_month' => $month,
                'take_time' => $takeTime,
                'settle_time' => date('Y-m-d H:i:s'),
                'create_time' => date('Y-m-d H:i:s'),
                'update_time' => date('Y-m-d H:i:s'),
            ];
            $rows[] = $row;
            if ($reason === '') {
                $settled++;
                $amount = bcadd($amount, $commission, 2);
            } else {
                $excluded++;
            }
            if (!$dryRun) $this->writeRow($row);
        }

        return [
            'month' => $month,
            'batch_no' => $batchNo,
            'scanned' => count($orders),
            'settled' => $settled,
            'excluded' => $excluded,
            'skipped' => $skipped,
            'amount' => $amount,
            'dry_run' => $dryRun,
            'rows' => $rows,
        ];
    }

    /**
     * 佣金汇总（D-519 看板复用）
     */
    public function summary(int $staffUid = 0, int $merId = 0, string $month = ''): array
    {
        $base = Db::name(self::SETTLE);
        if ($staffUid > 0) $base->where('staff_uid', $staffUid);
        if ($merId > 0) $base->where('mer_id', $merId);
        if ($month !== '') $base->where('settle_month', $month);

        $settled = (clone $base)->where('status', 1);
        $commission = (string)$settled->sum('commission');
        $settledCount = (clone $base)->where('status', 1)->count();
        $excludedCount = (clone $base)->where('status', 2)->count();
        $pending = (clone $base)->where('status', 0)->sum('commission');

        $available = 0;
        if ($staffUid > 0) {
            $available = (string)Db::name('user')->where('uid', $staffUid)->value('brokerage_price');
        }

        return [
            'month' => $month,
            'staff_uid' => $staffUid,
            'mer_id' => $merId,
            'commission_total' => $commission ?: '0.00',
            'pending_total' => $pending ?: '0.00',
            'available' => $available ?: '0.00',
            'settled_count' => $settledCount,
            'excluded_count' => $excludedCount,
        ];
    }

    /**
     * 看板：邀请/首购/佣金汇总 + 商家/业务员排行（D-519）
     */
    public function dashboard(int $staffUid = 0, int $merId = 0, string $month = ''): array
    {
        $bindBase = Db::name('meishida_invite_bind');
        $settleBase = Db::name(self::SETTLE);
        if ($staffUid > 0) {
            $bindBase->where('staff_uid', $staffUid);
            $settleBase->where('staff_uid', $staffUid);
        }
        if ($merId > 0) {
            $bindBase->where('mer_id', $merId);
            $settleBase->where('mer_id', $merId);
        }
        if ($month !== '') {
            $bindBase->whereBetween('bind_time', [$month . '-01 00:00:00', date('Y-m-t 23:59:59', strtotime($month . '-01'))]);
            $settleBase->where('settle_month', $month);
        }

        $inviteCount = (clone $bindBase)->count();
        $firstCount = (clone $bindBase)->where('reward_status', 1)->count();
        $settledCount = (clone $settleBase)->where('status', 1)->count();
        $excludedCount = (clone $settleBase)->where('status', 2)->count();
        $commission = $this->money((clone $settleBase)->where('status', 1)->sum('commission'));
        $pending = $this->money((clone $settleBase)->where('status', 0)->sum('commission'));
        $available = $staffUid > 0 ? $this->money(Db::name('user')->where('uid', $staffUid)->value('brokerage_price')) : '0.00';

        $months = Db::name(self::SETTLE)->where('status', 1)
            ->when($staffUid > 0, function ($q) use ($staffUid) { $q->where('staff_uid', $staffUid); })
            ->when($merId > 0, function ($q) use ($merId) { $q->where('mer_id', $merId); })
            ->group('settle_month')->field('settle_month month,SUM(commission) commission')
            ->order('settle_month desc')->limit(6)->select()->toArray();
        foreach ($months as &$row) {
            $row['commission'] = $this->money($row['commission']);
        }
        unset($row);

        $byMerchant = [];
        $byStaff = [];
        if ($staffUid === 0) {
            $merIds = array_values(array_unique(array_filter(array_map('intval',
                Db::name('meishida_invite_bind')->when($merId > 0, function ($q) use ($merId) { $q->where('mer_id', $merId); })
                    ->group('mer_id')->column('mer_id')))));
            foreach ($merIds as $id) {
                $m = Db::name('merchant')->where('mer_id', $id)->value('mer_name');
                $byMerchant[] = [
                    'mer_id' => $id,
                    'mer_name' => $m ?: ('商家#' . $id),
                    'invite_count' => (int)Db::name('meishida_invite_bind')->where('mer_id', $id)->count(),
                    'first_count' => (int)Db::name('meishida_invite_bind')->where('mer_id', $id)->where('reward_status', 1)->count(),
                    'commission' => $this->money(Db::name(self::SETTLE)->where('mer_id', $id)->where('status', 1)->sum('commission')),
                ];
            }
            usort($byMerchant, function ($a, $b) { return bccomp($b['commission'], $a['commission'], 2); });

            $staffIds = array_values(array_unique(array_filter(array_map('intval',
                Db::name('meishida_invite_bind')->when($merId > 0, function ($q) use ($merId) { $q->where('mer_id', $merId); })
                    ->group('staff_uid')->column('staff_uid')))));
            foreach ($staffIds as $id) {
                $u = Db::name('user')->where('uid', $id)->value('nickname');
                $byStaff[] = [
                    'staff_uid' => $id,
                    'staff_name' => $u ?: ('用户#' . $id),
                    'invite_count' => (int)Db::name('meishida_invite_bind')->where('staff_uid', $id)->count(),
                    'first_count' => (int)Db::name('meishida_invite_bind')->where('staff_uid', $id)->where('reward_status', 1)->count(),
                    'commission' => $this->money(Db::name(self::SETTLE)->where('staff_uid', $id)->where('status', 1)->sum('commission')),
                ];
            }
            usort($byStaff, function ($a, $b) { return bccomp($b['commission'], $a['commission'], 2); });
        }

        return [
            'scope' => ['staff_uid' => $staffUid, 'mer_id' => $merId, 'month' => $month],
            'invite_count' => $inviteCount,
            'first_count' => $firstCount,
            'first_rate' => $inviteCount > 0 ? round($firstCount * 100 / $inviteCount, 2) : 0,
            'settled_count' => $settledCount,
            'excluded_count' => $excludedCount,
            'commission_total' => $commission ?: '0.00',
            'pending_total' => $pending ?: '0.00',
            'available' => $available ?: '0.00',
            'months' => $months,
            'by_merchant' => $byMerchant,
            'by_staff' => $byStaff,
        ];
    }

    /**
     * 结算明细（D-519 看板/页面复用）
     */
    public function records(array $where, int $page, int $limit): array
    {
        $query = Db::name(self::SETTLE)->alias('s')
            ->leftJoin('user u', 'u.uid = s.uid')
            ->leftJoin('user t', 't.uid = s.staff_uid');
        if (!empty($where['staff_uid'])) $query->where('s.staff_uid', (int)$where['staff_uid']);
        if (!empty($where['mer_id'])) $query->where('s.mer_id', (int)$where['mer_id']);
        if (!empty($where['settle_month'])) $query->where('s.settle_month', (string)$where['settle_month']);
        if (isset($where['status']) && $where['status'] !== '') $query->where('s.status', (int)$where['status']);
        $count = (clone $query)->count();
        $list = $query->field('s.*,u.nickname,t.nickname staff_name')
            ->order('s.settle_id desc')->page($page, $limit)->select()->toArray();
        return compact('count', 'list');
    }

    private function money($value): string
    {
        return bcadd((string)($value ?? '0'), '0', 2);
    }

    /**
     * 排除原因（空字符串=可结算）
     */
    private function excludeReason(array $order, int $uid, int $staffUid): string
    {
        if ($uid === $staffUid) return '自购';

        $refund = Db::name('store_refund_order')->where('order_id', (int)$order['order_id'])
            ->where('is_del', 0)->whereIn('status', [0, 1, 2])->count();
        if ($refund > 0) return '有售后';
        $prodRefund = Db::name('store_order_product')->where('order_id', (int)$order['order_id'])
            ->where('is_refund', 1)->count();
        if ($prodRefund > 0) return '有售后';

        $buyer = Db::name('user')->where('uid', $uid)->field('uid,phone,wechat_user_id')->find();
        $staff = Db::name('user')->where('uid', $staffUid)->field('uid,phone,wechat_user_id')->find();
        if (!$buyer || !$staff) return '用户不存在';

        $buyerPhone = trim((string)($buyer['phone'] ?? ''));
        $staffPhone = trim((string)($staff['phone'] ?? ''));
        $receiverPhone = trim((string)($order['user_phone'] ?? ''));
        if ($staffPhone !== '' && ($staffPhone === $buyerPhone || $staffPhone === $receiverPhone)) return '同手机号';

        $buyerOpenid = $this->openidOf((int)($buyer['wechat_user_id'] ?? 0));
        $staffOpenid = $this->openidOf((int)($staff['wechat_user_id'] ?? 0));
        if ($buyerOpenid !== '' && $staffOpenid !== '' && $buyerOpenid === $staffOpenid) return '同openid';

        return '';
    }

    private function openidOf(int $wechatUserId): string
    {
        if ($wechatUserId <= 0) return '';
        $row = Db::name('wechat_user')->where('wechat_user_id', $wechatUserId)
            ->field('openid,routine_openid,unionid')->find();
        if (!$row) return '';
        foreach (['openid', 'routine_openid', 'unionid'] as $k) {
            $v = trim((string)($row[$k] ?? ''));
            if ($v !== '') return $v;
        }
        return '';
    }

    /**
     * 写结算行 + 入账（订单唯一键防重复）
     */
    private function writeRow(array $row): void
    {
        Db::transaction(function () use ($row) {
            if (Db::name(self::SETTLE)->where('order_id', (int)$row['order_id'])->find()) return;
            Db::name(self::SETTLE)->insert($row);
            if ((int)$row['status'] !== 1 || bccomp((string)$row['commission'], '0', 2) <= 0) return;

            $staffUid = (int)$row['staff_uid'];
            $user = Db::name('user')->where('uid', $staffUid)->lock(true)->find();
            if (!$user) return;
            $balance = bcadd((string)$user['brokerage_price'], (string)$row['commission'], 2);
            Db::name('user')->where('uid', $staffUid)->update(['brokerage_price' => $balance]);
            app()->make(UserBillRepository::class)->incBill($staffUid, 'brokerage', 'order_one', [
                'link_id' => (int)$row['order_id'],
                'status' => 1,
                'title' => '获得推广佣金',
                'number' => $row['commission'],
                'mark' => '订单' . $row['order_sn'] . '月结佣金',
                'balance' => $balance,
            ]);
        });
    }
}
