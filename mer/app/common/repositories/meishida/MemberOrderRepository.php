<?php
// +----------------------------------------------------------------------
// | 每食达二开：采购会员订单 + 权益发放记录（方案 B · 运营可查）
// | 表：eb_meishida_member_order / eb_meishida_member_benefit_log
// | 口径：
// |   1) 0 元方案开通即写订单（pay_status=1 生效），有效期以订单 end_time 为准；
// |   2) 权益发放逐条落 benefit_log，后台可查；status=1 已发放 / 0 待发放 / 2 已失效；
// |   3) 本仓库不接真实支付：非 0 元方案仅落「待支付」订单能力预留，当前 join 端只允许 0 元。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;

class MemberOrderRepository
{
    const ORDER = 'meishida_member_order';
    const LOG = 'meishida_member_benefit_log';

    /**
     * 创建会员订单（0 元即时生效）
     * $data: uid, member_type, target_id, plan_id, plan_name, price, duration_days, start_time, end_time, pay_type, pay_status, remark
     */
    public function createOrder(array $data): array
    {
        $now = date('Y-m-d H:i:s');
        $order = [
            'order_no' => $this->genOrderNo(),
            'uid' => (int)($data['uid'] ?? 0),
            'member_type' => (string)($data['member_type'] ?? 'buyer'),
            'target_id' => (int)($data['target_id'] ?? 0),
            'plan_id' => (int)($data['plan_id'] ?? 0),
            'plan_name' => (string)($data['plan_name'] ?? ''),
            'price' => number_format((float)($data['price'] ?? 0), 2, '.', ''),
            'duration_days' => (int)($data['duration_days'] ?? 30),
            'pay_type' => (string)($data['pay_type'] ?? 'free'),
            'pay_status' => (int)($data['pay_status'] ?? 1),
            'status' => (int)($data['status'] ?? 1),
            'start_time' => $data['start_time'] ?? $now,
            'end_time' => $data['end_time'] ?? $now,
            'remark' => (string)($data['remark'] ?? ''),
            'create_time' => $now,
            'update_time' => $now,
        ];
        for ($i = 0; $i < 3; $i++) {
            try {
                $order['order_id'] = (int)Db::name(self::ORDER)->insertGetId($order);
                return $order;
            } catch (\Throwable $e) {
                // 订单号冲突重试
                $order['order_no'] = $this->genOrderNo();
            }
        }
        throw new ValidateException('会员订单创建失败，请重试');
    }

    /** 当前生效会员订单（end_time 未过期 + 已支付/已生效） */
    public function activeOrder(int $uid, string $memberType = 'buyer', int $targetId = 0): ?array
    {
        $query = Db::name(self::ORDER)->where('uid', $uid)
            ->where('member_type', $memberType)
            ->where('status', 1)->where('pay_status', 1)
            ->where('end_time', '>', date('Y-m-d H:i:s'));
        if ($targetId > 0) $query->where('target_id', $targetId);
        $row = $query->order('order_id desc')->find();
        return $row ?: null;
    }

    /** 该用户（按类型+对象）最后一笔订单（不限是否过期，用于展示续期信息/历史） */
    public function lastOrder(int $uid, string $memberType = 'buyer', int $targetId = 0): ?array
    {
        $query = Db::name(self::ORDER)->where('uid', $uid)->where('member_type', $memberType);
        if ($targetId > 0) $query->where('target_id', $targetId);
        $row = $query->order('order_id desc')->find();
        return $row ?: null;
    }

    public function writeLog(array $data): array
    {
        $now = date('Y-m-d H:i:s');
        $log = [
            'uid' => (int)($data['uid'] ?? 0),
            'member_type' => (string)($data['member_type'] ?? 'buyer'),
            'source' => (string)($data['source'] ?? 'member'),
            'benefit_type' => (string)($data['benefit_type'] ?? ''),
            'benefit_name' => (string)($data['benefit_name'] ?? ''),
            'amount' => number_format((float)($data['amount'] ?? 0), 2, '.', ''),
            'value' => (string)($data['value'] ?? ''),
            'period' => (string)($data['period'] ?? ''),
            'status' => (int)($data['status'] ?? 1),
            'expire_time' => $data['expire_time'] ?? null,
            'remark' => (string)($data['remark'] ?? ''),
            'order_id' => (int)($data['order_id'] ?? 0),
            'create_time' => $now,
        ];
        $log['log_id'] = (int)Db::name(self::LOG)->insertGetId($log);
        return $log;
    }

    /** 后台：会员订单列表 */
    public function adminOrders(array $where, int $page = 1, int $limit = 20): array
    {
        $query = Db::name(self::ORDER)->alias('o')
            ->leftJoin('user u', 'u.uid = o.uid');
        if (!empty($where['member_type'])) $query->where('o.member_type', (string)$where['member_type']);
        if (isset($where['pay_status']) && $where['pay_status'] !== '' && $where['pay_status'] !== null) {
            $query->where('o.pay_status', (int)$where['pay_status']);
        }
        if (!empty($where['keyword'])) {
            $keyword = addslashes((string)$where['keyword']);
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('o.order_no', "%{$keyword}%")
                    ->whereOr('o.plan_name', 'like', "%{$keyword}%")
                    ->whereOr('u.nickname', 'like', "%{$keyword}%")
                    ->whereOr('u.phone', 'like', "%{$keyword}%");
            });
        }
        if (!empty($where['uid'])) $query->where('o.uid', (int)$where['uid']);
        if (!empty($where['date'])) {
            $range = is_array($where['date']) ? $where['date'] : explode(' - ', (string)$where['date']);
            if (!empty($range[0])) $query->where('o.create_time', '>=', trim($range[0]) . ' 00:00:00');
            if (!empty($range[1])) $query->where('o.create_time', '<=', trim($range[1]) . ' 23:59:59');
        }
        $count = (clone $query)->count();
        $rows = $query->field('o.*,u.nickname,u.phone')
            ->order('o.order_id desc')
            ->page(max(1, $page), max(1, $limit))->select()->toArray();
        foreach ($rows as &$row) {
            $row = $this->formatOrder($row);
        }
        unset($row);
        return ['count' => $count, 'list' => $rows];
    }

    /** 后台：权益发放记录列表 */
    public function adminBenefitLogs(array $where, int $page = 1, int $limit = 20): array
    {
        $query = Db::name(self::LOG)->alias('l')
            ->leftJoin('user u', 'u.uid = l.uid');
        if (!empty($where['member_type'])) $query->where('l.member_type', (string)$where['member_type']);
        if (!empty($where['source'])) $query->where('l.source', (string)$where['source']);
        if (!empty($where['benefit_type'])) $query->where('l.benefit_type', (string)$where['benefit_type']);
        if (!empty($where['uid'])) $query->where('l.uid', (int)$where['uid']);
        if (!empty($where['period'])) $query->where('l.period', (string)$where['period']);
        if (!empty($where['keyword'])) {
            $keyword = addslashes((string)$where['keyword']);
            $query->where(function ($q) use ($keyword) {
                $q->whereLike('l.benefit_name', "%{$keyword}%")
                    ->whereOr('u.nickname', 'like', "%{$keyword}%")
                    ->whereOr('u.phone', 'like', "%{$keyword}%");
            });
        }
        $count = (clone $query)->count();
        $rows = $query->field('l.*,u.nickname,u.phone')
            ->order('l.log_id desc')
            ->page(max(1, $page), max(1, $limit))->select()->toArray();
        foreach ($rows as &$row) {
            $row = $this->formatLog($row);
        }
        unset($row);
        return ['count' => $count, 'list' => $rows];
    }

    /** 用户自己的权益发放记录（C 端 benefits 接口用） */
    public function userBenefitLogs(int $uid, int $limit = 50): array
    {
        $rows = Db::name(self::LOG)->where('uid', $uid)->order('log_id desc')->limit($limit)->select()->toArray();
        $list = [];
        foreach ($rows as $row) $list[] = $this->formatLog($row);
        // 兼容旧表 member_rights_log 的历史记录（join / monthly_coupon）
        try {
            $legacy = Db::name('meishida_member_rights_log')->where('target_id', $uid)
                ->whereIn('type', ['buyer'])->order('log_id desc')->limit(20)->select()->toArray();
            $nameMap = ['join' => '开通会员', 'monthly_coupon' => '每月平台券'];
            foreach ($legacy as $row) {
                $list[] = [
                    'log_id' => 'legacy-' . $row['log_id'],
                    'uid' => $uid,
                    'member_type' => 'buyer',
                    'source' => 'legacy',
                    'source_text' => '历史记录',
                    'benefit_type' => (string)$row['right_type'],
                    'benefit_name' => $nameMap[$row['right_type']] ?? (string)$row['right_type'],
                    'amount' => (string)$row['value'],
                    'period' => (string)$row['period'],
                    'status' => (int)$row['status'],
                    'status_text' => (int)$row['status'] === 1 ? '已发放' : '未发放',
                    'expire_time' => $row['expire_time'] ?? '',
                    'remark' => '',
                    'order_id' => 0,
                    'create_time' => $row['create_time'] ?? '',
                ];
            }
        } catch (\Throwable $e) {
            // 旧表不存在时忽略
        }
        usort($list, fn($a, $b) => strcmp((string)$b['create_time'], (string)$a['create_time']));
        return array_slice($list, 0, $limit);
    }

    private function formatOrder(array $row): array
    {
        $createTs = strtotime((string)($row['create_time'] ?? '')) ?: 0;
        $statusMap = [0 => '待支付', 1 => '已生效', 2 => '已关闭', 3 => '已退款'];
        return [
            'order_id' => (int)$row['order_id'],
            'order_no' => (string)$row['order_no'],
            'uid' => (int)$row['uid'],
            'nickname' => (string)($row['nickname'] ?? ''),
            'phone' => (string)($row['phone'] ?? ''),
            'member_type' => (string)$row['member_type'],
            'member_type_text' => $row['member_type'] === 'merchant' ? '商家会员' : '采购会员',
            'target_id' => (int)$row['target_id'],
            'plan_id' => (int)$row['plan_id'],
            'plan_name' => (string)$row['plan_name'],
            'price' => (string)$row['price'],
            'duration_days' => (int)$row['duration_days'],
            'pay_type' => (string)$row['pay_type'],
            'pay_type_text' => $row['pay_type'] === 'free' ? '0 元开通' : (string)$row['pay_type'],
            'pay_status' => (int)$row['pay_status'],
            'pay_status_text' => $statusMap[(int)$row['pay_status']] ?? '未知',
            'status' => (int)$row['status'],
            'status_text' => (int)$row['status'] === 1 ? '生效中' : '已停用',
            'start_time' => (string)($row['start_time'] ?? ''),
            'end_time' => (string)($row['end_time'] ?? ''),
            'remark' => (string)($row['remark'] ?? ''),
            'create_time' => (string)($row['create_time'] ?? ''),
            'create_ts' => $createTs,
        ];
    }

    private function formatLog(array $row): array
    {
        $statusMap = [0 => '待发放', 1 => '已发放', 2 => '已失效'];
        $sourceMap = ['member' => '采购会员', 'level' => '等级权益', 'system' => '系统', 'legacy' => '历史记录'];
        return [
            'log_id' => (int)$row['log_id'],
            'uid' => (int)$row['uid'],
            'nickname' => (string)($row['nickname'] ?? ''),
            'phone' => (string)($row['phone'] ?? ''),
            'member_type' => (string)$row['member_type'],
            'member_type_text' => $row['member_type'] === 'merchant' ? '商家会员' : '采购会员',
            'source' => (string)$row['source'],
            'source_text' => $sourceMap[(string)$row['source']] ?? (string)$row['source'],
            'benefit_type' => (string)$row['benefit_type'],
            'benefit_name' => (string)$row['benefit_name'],
            'amount' => (string)$row['amount'],
            'period' => (string)$row['period'],
            'status' => (int)$row['status'],
            'status_text' => $statusMap[(int)$row['status']] ?? '未知',
            'expire_time' => (string)($row['expire_time'] ?? ''),
            'remark' => (string)($row['remark'] ?? ''),
            'order_id' => (int)($row['order_id'] ?? 0),
            'create_time' => (string)($row['create_time'] ?? ''),
        ];
    }

    private function genOrderNo(): string
    {
        return 'MSD' . date('YmdHis') . str_pad((string)random_int(0, 9999), 4, '0', STR_PAD_LEFT);
    }
}
