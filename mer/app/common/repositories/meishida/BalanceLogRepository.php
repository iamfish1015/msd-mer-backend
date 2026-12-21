<?php
// +----------------------------------------------------------------------
// | 每食达二开：预存 A 线 · 余额业务台账（A-T05 / A-P0-06 对账真源）
// | 表：eb_meishida_balance_log（uk_biz_key 幂等；DDL 草案见 backend/backup/d-20261213-prepaid-a-p0-3to7-ddl.sql）
// | 不变量 INV-1：任何余额变动必须在同一事务内完成「行锁 → 改 now_money → 写 eb_user_bill → 写本台账」。
// | 本仓储只负责第 4 步（write）与查询；不自行开事务，由调用方事务包裹。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\exception\ValidateException;
use think\facade\Db;
use think\facade\Log;

class BalanceLogRepository
{
    const TABLE = 'meishida_balance_log';

    /** biz_type：1充值 2赠送 3消费 4退款冻结 5退款回补 6退款成功(不动余额) 7充值退款扣减 8调增 9调减 */
    const TYPE_NAMES = [
        1 => '充值到账',
        2 => '赠送到账',
        3 => '消费扣款',
        4 => '退款冻结',
        5 => '退款回补',
        6 => '退款成功',
        7 => '充值退款扣减',
        8 => '余额调增',
        9 => '余额调减',
    ];

    const SOURCE_NAMES = [
        1 => '充值实付',
        2 => '赠送',
        3 => '消费',
        4 => '退款',
        5 => '调账',
    ];

    private static $tableExists = null;
    private static $checkedAt = 0;

    public function tableExists(): bool
    {
        // Swoole 常驻内存：缺表时 60s 内不重复探测，DDL 执行后无需重启即可自动恢复三写
        if (self::$tableExists === true) return true;
        if (self::$tableExists === false && (time() - self::$checkedAt) < 60) return false;
        self::$checkedAt = time();
        try {
            // 守卫修复（2026-12-13）：本环境 find() 对缺表不抛异常（返回 null）→ 用 SHOW TABLES 显式判表
            $table = (string)Db::name(self::TABLE)->getTable();
            self::$tableExists = !empty(Db::query('SHOW TABLES LIKE \'' . $table . '\''));
            if (!self::$tableExists) {
                Log::warning('[预存A线] 余额台账表未建，三写暂停（仅写 now_money + eb_user_bill）');
            }
        } catch (\Throwable $e) {
            self::$tableExists = false;
            Log::warning('[预存A线] 余额台账表探测异常：' . $e->getMessage());
        }
        return self::$tableExists;
    }

    /**
     * 写台账（必须在调用方事务内执行；uk_biz_key 重复由数据库拦截，抛异常回滚整笔资金事务）
     *
     * @param array $data 必填：uid / biz_key / biz_type / amount / balance_before / balance_after
     *                    选填：biz_no / link_type / link_id / bill_id / pm / source / channel / mer_id /
     *                          operator_type / operator_id / remark / status
     * @return int log_id
     */
    public function write(array $data): int
    {
        if (!$this->tableExists()) {
            // 资金链路不静默丢台账：缺表时整体回滚并给出明确运维提示（部署顺序要求先 DDL 后代码）
            throw new ValidateException('余额台账表未建，请先执行 DDL 草案后再试');
        }
        $uid = (int)($data['uid'] ?? 0);
        $bizKey = trim((string)($data['biz_key'] ?? ''));
        $bizType = (int)($data['biz_type'] ?? 0);
        $amount = $this->money($data['amount'] ?? '0');
        $before = $this->money($data['balance_before'] ?? '0');
        $after = $this->money($data['balance_after'] ?? '0');
        if ($uid <= 0) throw new ValidateException('台账写入缺少用户');
        if ($bizKey === '' || mb_strlen($bizKey) > 64) throw new ValidateException('台账幂等键非法');
        if (!isset(self::TYPE_NAMES[$bizType])) throw new ValidateException('台账业务类型非法');
        if (bccomp($amount, '0.00', 2) === -1) throw new ValidateException('台账金额不能为负');

        $pm = isset($data['pm']) ? (int)$data['pm'] : (in_array($bizType, [1, 2, 5, 8], true) ? 1 : 0);
        $exists = Db::name(self::TABLE)->where('biz_key', $bizKey)->value('log_id');
        if ($exists) {
            // 幂等键重复 = 同一业务已入账过；资金链路必须整体回滚，禁止二次入账（A-P0-06 验收②）
            throw new ValidateException('台账幂等键已存在，疑似重复入账：' . $bizKey);
        }
        $row = [
            'uid' => $uid,
            'biz_key' => $bizKey,
            'biz_type' => $bizType,
            'biz_no' => mb_substr((string)($data['biz_no'] ?? ''), 0, 64),
            'link_type' => mb_substr((string)($data['link_type'] ?? ''), 0, 16),
            'link_id' => mb_substr((string)($data['link_id'] ?? ''), 0, 64),
            'bill_id' => (int)($data['bill_id'] ?? 0),
            'pm' => $pm,
            'amount' => $amount,
            'balance_before' => $before,
            'balance_after' => $after,
            'source' => (int)($data['source'] ?? 1),
            'channel' => mb_substr((string)($data['channel'] ?? ''), 0, 16),
            'mer_id' => (int)($data['mer_id'] ?? 0),
            'operator_type' => mb_substr((string)($data['operator_type'] ?? 'system'), 0, 16),
            'operator_id' => (int)($data['operator_id'] ?? 0),
            'remark' => mb_substr((string)($data['remark'] ?? ''), 0, 255),
            'status' => (int)($data['status'] ?? 1),
            'create_time' => date('Y-m-d H:i:s'),
        ];
        try {
            return (int)Db::name(self::TABLE)->insertGetId($row);
        } catch (\Throwable $e) {
            // 唯一键冲突统一转成可读异常（并发兜底；正常情况下前一行 exists 判断已拦截）
            if (stripos($e->getMessage(), 'Duplicate') !== false || stripos($e->getMessage(), '1062') !== false) {
                throw new ValidateException('台账幂等键已存在，疑似重复入账：' . $bizKey);
            }
            throw $e;
        }
    }

    /**
     * C 端流水列表（A-API-05）
     * @param int $uid
     * @param array $filters biz_type / date_from / date_to
     * @param int $page
     * @param int $limit
     * @return array
     */
    public function listForUser(int $uid, array $filters, int $page, int $limit): array
    {
        if (!$this->tableExists()) return ['count' => 0, 'list' => []];
        $query = Db::name(self::TABLE)->where('uid', $uid);
        if (!empty($filters['biz_type'])) {
            $types = array_filter(array_map('intval', is_array($filters['biz_type'])
                ? $filters['biz_type'] : explode(',', (string)$filters['biz_type'])));
            if ($types) $query->whereIn('biz_type', $types);
        }
        if (!empty($filters['date_from'])) $query->where('create_time', '>=', (string)$filters['date_from'] . ' 00:00:00');
        if (!empty($filters['date_to'])) $query->where('create_time', '<=', (string)$filters['date_to'] . ' 23:59:59');
        $count = (int)$query->count();
        $list = $query->order('log_id DESC')->page($page, $limit)->select()->toArray();
        foreach ($list as &$row) $row = $this->format($row);
        return compact('count', 'list');
    }

    /** C 端流水详情（A-API-06）：只能查本人，附关联业务单摘要 */
    public function detailForUser(int $uid, int $logId): array
    {
        if (!$this->tableExists()) throw new ValidateException('流水不存在');
        $row = Db::name(self::TABLE)->where('uid', $uid)->where('log_id', $logId)->find();
        if (!$row) throw new ValidateException('流水不存在');
        $data = $this->format($row);
        $data['related'] = $this->relatedSummary($row);
        return $data;
    }

    /** 汇总某用户某类流水（入账取 pm=1、出账取 pm=0） */
    public function sumAmount(int $uid, array $bizTypes, int $pm): string
    {
        if (!$this->tableExists() || !$bizTypes) return '0.00';
        $sum = Db::name(self::TABLE)->where('uid', $uid)->where('status', 1)
            ->whereIn('biz_type', $bizTypes)->where('pm', $pm)->sum('amount');
        return bcadd((string)$sum, '0.00', 2);
    }

    /** 最近一笔（余额页展示） */
    public function lastLog(int $uid): ?array
    {
        if (!$this->tableExists()) return null;
        $row = Db::name(self::TABLE)->where('uid', $uid)->order('log_id DESC')->find();
        return $row ? $this->format($row) : null;
    }

    /**
     * 充值到账台账（A-P0-01 回调 / A-P0-04 充值下单）：biz_key=recharge:{recharge_id}
     */
    public function writeRecharge(int $uid, int $rechargeId, string $orderSn, string $amount,
                                  string $before, string $after, int $billId, string $channel = ''): int
    {
        return $this->write([
            'uid' => $uid,
            'biz_key' => 'recharge:' . $rechargeId,
            'biz_type' => 1,
            'biz_no' => $orderSn,
            'link_type' => 'recharge',
            'link_id' => (string)$rechargeId,
            'bill_id' => $billId,
            'pm' => 1,
            'amount' => $amount,
            'balance_before' => $before,
            'balance_after' => $after,
            'source' => 1,
            'channel' => $channel,
            'operator_type' => 'system',
            'remark' => '充值到账',
        ]);
    }

    /**
     * 余额消费台账（A-P0-02/A-P0-05 余额支付）：biz_key=order:{group_order_id}
     */
    public function writeConsume(int $uid, int $groupOrderId, string $orderSn, string $amount,
                                 string $before, string $after, int $billId, int $merId = 0): int
    {
        return $this->write([
            'uid' => $uid,
            'biz_key' => 'order:' . $groupOrderId,
            'biz_type' => 3,
            'biz_no' => $orderSn,
            'link_type' => 'order',
            'link_id' => (string)$groupOrderId,
            'bill_id' => $billId,
            'pm' => 0,
            'amount' => $amount,
            'balance_before' => $before,
            'balance_after' => $after,
            'source' => 3,
            'mer_id' => $merId,
            'operator_type' => 'user',
            'operator_id' => $uid,
            'remark' => '余额支付订单',
        ]);
    }

    /**
     * 充值退款扣减台账（A-P0-01 补遗退款链路）：biz_key=recharge_refund:{recharge_id}:{累计已退}
     */
    public function writeRechargeRefund(int $uid, int $rechargeId, string $orderSn, string $amount,
                                        string $before, string $after, int $billId, string $refundedTotal): int
    {
        return $this->write([
            'uid' => $uid,
            'biz_key' => 'recharge_refund:' . $rechargeId . ':' . $refundedTotal,
            'biz_type' => 7,
            'biz_no' => $orderSn,
            'link_type' => 'recharge_refund',
            'link_id' => (string)$rechargeId,
            'bill_id' => $billId,
            'pm' => 0,
            'amount' => $amount,
            'balance_before' => $before,
            'balance_after' => $after,
            'source' => 4,
            'operator_type' => 'admin',
            'remark' => '充值退款扣减余额',
        ]);
    }

    /**
     * 订单退款回补台账：biz_key=order_refund:{bill_id}（bill_id 唯一，天然幂等）
     */
    public function writeOrderRefund(int $uid, int $refundOrderId, string $refundSn, string $amount,
                                     string $before, string $after, int $billId): int
    {
        return $this->write([
            'uid' => $uid,
            'biz_key' => 'order_refund:' . $billId,
            'biz_type' => 5,
            'biz_no' => $refundSn,
            'link_type' => 'order_refund',
            'link_id' => (string)$refundOrderId,
            'bill_id' => $billId,
            'pm' => 1,
            'amount' => $amount,
            'balance_before' => $before,
            'balance_after' => $after,
            'source' => 4,
            'operator_type' => 'system',
            'remark' => '订单退款回补余额',
        ]);
    }

    /**
     * 后台人工调账台账：biz_key=adjust:{bill_id}
     */
    public function writeAdjust(int $uid, string $amount, string $before, string $after, int $billId,
                                bool $increase, int $adminId, string $reason): int
    {
        return $this->write([
            'uid' => $uid,
            'biz_key' => 'adjust:' . $billId,
            'biz_type' => $increase ? 8 : 9,
            'biz_no' => '',
            'link_type' => 'adjust',
            'link_id' => (string)$billId,
            'bill_id' => $billId,
            'pm' => $increase ? 1 : 0,
            'amount' => $amount,
            'balance_before' => $before,
            'balance_after' => $after,
            'source' => 5,
            'operator_type' => 'admin',
            'operator_id' => $adminId,
            'remark' => mb_substr($reason, 0, 200),
        ]);
    }

    /**
     * 佣金提现转余额台账（A-P0-02f 补遗链路）：biz_key=brokerage:{extract_id}
     */
    public function writeBrokerage(int $uid, int $extractId, string $amount, string $before, string $after, int $billId): int
    {
        return $this->write([
            'uid' => $uid,
            'biz_key' => 'brokerage:' . $extractId,
            'biz_type' => 8,
            'biz_no' => '',
            'link_type' => 'adjust',
            'link_id' => (string)$extractId,
            'bill_id' => $billId,
            'pm' => 1,
            'amount' => $amount,
            'balance_before' => $before,
            'balance_after' => $after,
            'source' => 5,
            'operator_type' => 'user',
            'operator_id' => $uid,
            'remark' => '佣金提现转入余额',
        ]);
    }

    /**
     * 预售尾款余额支付台账：biz_key=presell:{presell_order_id}
     */
    public function writePresellConsume(int $uid, int $presellOrderId, string $orderSn, string $amount,
                                        string $before, string $after, int $billId, int $merId = 0): int
    {
        return $this->write([
            'uid' => $uid,
            'biz_key' => 'presell:' . $presellOrderId,
            'biz_type' => 3,
            'biz_no' => $orderSn,
            'link_type' => 'presell',
            'link_id' => (string)$presellOrderId,
            'bill_id' => $billId,
            'pm' => 0,
            'amount' => $amount,
            'balance_before' => $before,
            'balance_after' => $after,
            'source' => 3,
            'mer_id' => $merId,
            'operator_type' => 'user',
            'operator_id' => $uid,
            'remark' => '余额支付预售尾款',
        ]);
    }

    /**
     * 平台配送费提现转入余额台账：biz_key=delivery_service:{withdraw_id}
     */
    public function writeDeliveryService(int $uid, int $withdrawId, string $amount,
                                         string $before, string $after, int $billId): int
    {
        return $this->write([
            'uid' => $uid,
            'biz_key' => 'delivery_service:' . $withdrawId,
            'biz_type' => 8,
            'biz_no' => '',
            'link_type' => 'adjust',
            'link_id' => (string)$withdrawId,
            'bill_id' => $billId,
            'pm' => 1,
            'amount' => $amount,
            'balance_before' => $before,
            'balance_after' => $after,
            'source' => 5,
            'operator_type' => 'admin',
            'operator_id' => 0,
            'remark' => '平台配送费提现转入余额',
        ]);
    }

    private function format(array $row): array
    {
        return [
            'log_id' => (int)$row['log_id'],
            'biz_type' => (int)$row['biz_type'],
            'type_name' => self::TYPE_NAMES[(int)$row['biz_type']] ?? '余额变动',
            'pm' => (int)$row['pm'],
            'pm_text' => (int)$row['pm'] === 1 ? '收入' : '支出',
            'amount' => (string)$row['amount'],
            'balance_before' => (string)$row['balance_before'],
            'balance_after' => (string)$row['balance_after'],
            'biz_no' => (string)$row['biz_no'],
            'link_type' => (string)$row['link_type'],
            'link_id' => (string)$row['link_id'],
            'source_text' => self::SOURCE_NAMES[(int)$row['source']] ?? '',
            'channel' => (string)$row['channel'],
            'remark' => (string)$row['remark'],
            'status' => (int)$row['status'],
            'create_time' => (string)$row['create_time'],
        ];
    }

    private function relatedSummary(array $row): array
    {
        $linkType = (string)$row['link_type'];
        $linkId = (string)$row['link_id'];
        try {
            if (($linkType === 'recharge' || $linkType === 'recharge_refund') && $linkId !== '') {
                $recharge = Db::name('user_recharge')->where('recharge_id', (int)$linkId)
                    ->field('recharge_id,order_id,price,give_price,refund_price,paid,status,audit_status,recharge_type,pay_time')->find();
                if ($recharge) {
                    return ['type' => 'recharge', 'title' => '充值单', 'data' => [
                        'recharge_id' => (int)$recharge['recharge_id'],
                        'order_id' => (string)$recharge['order_id'],
                        'price' => (string)$recharge['price'],
                        'give_price' => (string)$recharge['give_price'],
                        'refund_price' => (string)$recharge['refund_price'],
                        'paid' => (int)$recharge['paid'],
                        'pay_time' => (string)$recharge['pay_time'],
                    ]];
                }
            }
            if ($linkType === 'order' && $linkId !== '') {
                $order = Db::name('store_group_order')->where('group_order_id', (int)$linkId)
                    ->field('group_order_id,group_order_sn,pay_price,paid,pay_type,create_time')->find();
                if ($order) {
                    return ['type' => 'order', 'title' => '消费订单', 'data' => [
                        'order_id' => (int)$order['group_order_id'],
                        'order_sn' => (string)$order['group_order_sn'],
                        'pay_price' => (string)$order['pay_price'],
                        'paid' => (int)$order['paid'],
                        'pay_type' => (int)$order['pay_type'],
                        'create_time' => (string)$order['create_time'],
                    ]];
                }
            }
            if ($linkType === 'order_refund' && $linkId !== '') {
                $refund = Db::name('store_refund_order')->where('refund_order_id', (int)$linkId)
                    ->field('refund_order_id,refund_order_sn,refund_price,status,create_time')->find();
                if ($refund) {
                    return ['type' => 'order_refund', 'title' => '订单退款', 'data' => [
                        'refund_order_id' => (int)$refund['refund_order_id'],
                        'refund_order_sn' => (string)$refund['refund_order_sn'],
                        'refund_price' => (string)$refund['refund_price'],
                        'status' => (int)$refund['status'],
                        'create_time' => (string)$refund['create_time'],
                    ]];
                }
            }
            if ($linkType === 'presell' && $linkId !== '') {
                $presell = Db::name('presell_order')->where('presell_order_id', (int)$linkId)
                    ->field('presell_order_id,presell_order_sn,pay_price,paid,pay_type,create_time')->find();
                if ($presell) {
                    return ['type' => 'presell', 'title' => '预售尾款单', 'data' => [
                        'presell_order_id' => (int)$presell['presell_order_id'],
                        'presell_order_sn' => (string)$presell['presell_order_sn'],
                        'pay_price' => (string)$presell['pay_price'],
                        'paid' => (int)$presell['paid'],
                        'pay_type' => (int)$presell['pay_type'],
                        'create_time' => (string)$presell['create_time'],
                    ]];
                }
            }
            if ($linkType === 'adjust' && (int)$row['bill_id'] > 0) {
                $bill = Db::name('user_bill')->where('bill_id', (int)$row['bill_id'])
                    ->field('bill_id,title,number,pm,mark,create_time')->find();
                if ($bill) {
                    return ['type' => 'adjust', 'title' => '调账流水', 'data' => [
                        'bill_id' => (int)$bill['bill_id'],
                        'title' => (string)$bill['title'],
                        'number' => (string)$bill['number'],
                        'pm' => (int)$bill['pm'],
                        'mark' => (string)$bill['mark'],
                        'create_time' => (string)$bill['create_time'],
                    ]];
                }
            }
        } catch (\Throwable $e) {
            Log::warning('[预存A线] 流水关联单查询失败：' . $e->getMessage());
        }
        return [];
    }

    private function money($value): string
    {
        if (!is_numeric($value)) return '0.00';
        return bcadd((string)$value, '0.00', 2);
    }
}
