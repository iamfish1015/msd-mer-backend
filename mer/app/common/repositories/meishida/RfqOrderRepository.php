<?php
// +----------------------------------------------------------------------
// | 每食达二开：撮合订单仓库（RFQ 转订单，D-410；D-395 遗留②闭环）
// | 为什么独立成表：RFQ 是通用采购需求，无商品 SKU，不能塞进 eb_store_order
// |   （订单行强依赖 product_id/cart_info/库存扣减），用旁路撮合订单承接更干净。
// | 状态机：1 待买家确认 → 2 待支付 →（支付通道开通后）3 已关闭/完成
// | 金额：报价单价 × 数量 + 报价运费；报价即可供量不足需求量时拒绝转单。
// +----------------------------------------------------------------------

namespace app\common\repositories\meishida;

use think\facade\Db;
use think\exception\ValidateException;

class RfqOrderRepository
{
    const TABLE = 'meishida_rfq_order';
    const RFQ = 'meishida_rfq';
    const QUOTE = 'meishida_rfq_quote';
    const STAFF = 'meishida_merchant_staff';
    const LOG = 'meishida_rfq_order_log';
    const RECEIPT = 'meishida_rfq_order_receipt';

    const ST_WAIT_CONFIRM = 1; // 待买家确认
    const ST_WAIT_PAY = 2;     // 待支付/待签约
    const ST_CLOSED = 3;       // 已关闭
    const ST_PERFORMING = 4;   // 履约中
    const ST_DONE = 5;         // 已完成

    // 线下收款（方案 A：货款线下/对公转账，平台只收服务费）：pay_status 语义
    const PAY_WAIT = 0;              // 待付款
    const PAY_DEPOSIT = 1;           // 已收定金（历史口径，本流程不再写入）
    const PAY_PAID = 2;              // 已收款（付清）
    const PAY_PENDING_CONFIRM = 3;   // 待确认收款（买家已提交转账凭证）

    // L-18 第一阶段只做登记，不接真实支付
    const PAY_METHODS = [
        'offline_bank' => '对公转账',
        'wechat' => '微信',
        'alipay' => '支付宝',
        'cash' => '现金',
        'other' => '其他',
    ];

    /** 选商后生成撮合订单（买家，幂等：同需求只允许一单） */
    public function toOrder(int $uid, int $rfqId): array
    {
        $rfq = Db::name(self::RFQ)->where('rfq_id', $rfqId)->where('is_del', 0)->find();
        if (!$rfq) throw new ValidateException('需求单不存在');
        if ((int)$rfq['user_id'] !== $uid) throw new ValidateException('无权操作');
        $exists = Db::name(self::TABLE)->where('rfq_id', $rfqId)->where('is_del', 0)->find();
        if ($exists) return $this->format($exists);
        if ((int)$rfq['status'] !== 4) throw new ValidateException('请先选定品牌报价');
        $quoteId = (int)$rfq['selected_quote_id'];
        if ($quoteId <= 0) throw new ValidateException('未找到选中报价');
        $quote = Db::name(self::QUOTE)->where('quote_id', $quoteId)->where('rfq_id', $rfqId)->find();
        if (!$quote) throw new ValidateException('报价不存在');

        $qty = (float)$rfq['qty'];
        $supply = (float)$quote['supply_qty'];
        if ($supply > 0 && $supply < $qty) throw new ValidateException('品牌可供量不足需求数量，请与品牌沟通');
        $unitPrice = (float)$quote['unit_price'];
        $freight = (float)$quote['freight'];
        if ($unitPrice <= 0) throw new ValidateException('报价单价异常');
        $amount = round($unitPrice * $qty + $freight, 2);

        $now = time();
        $id = Db::transaction(function () use ($rfqId, $quoteId, $uid, $rfq, $quote, $unitPrice, $freight, $amount, $now) {
            $id = Db::name(self::TABLE)->insertGetId([
                'rfq_id' => $rfqId,
                'quote_id' => $quoteId,
                'buyer_uid' => $uid,
                'mer_id' => (int)$quote['mer_id'],
                'title' => (string)$rfq['title'],
                'spec_desc' => (string)($rfq['spec_desc'] ?? ''),
                'qty' => $rfq['qty'],
                'unit' => (string)$rfq['unit'],
                'unit_price' => $unitPrice,
                'freight' => $freight,
                'amount' => $amount,
                'status' => self::ST_WAIT_CONFIRM,
                'create_time' => $now,
            ]);
            Db::name(self::RFQ)->where('rfq_id', $rfqId)->update(['status' => 5, 'update_time' => $now]);
            return (int)$id;
        });
        return $this->format(Db::name(self::TABLE)->where('id', $id)->find());
    }

    /** 订单详情（买家本人 / 该商家员工可看；按撮合订单 id 查询） */
    public function detail(int $uid, int $orderId): ?array
    {
        $order = Db::name(self::TABLE)->where('id', $orderId)->where('is_del', 0)->find();
        if (!$order) return null;
        $isBuyer = (int)$order['buyer_uid'] === $uid;
        if (!$isBuyer) {
            $merId = $this->supplierMerIdOrZero($uid);
            if ($merId <= 0 || $merId !== (int)$order['mer_id']) throw new ValidateException('无权查看该订单');
        }
        $row = $this->format($order);
        if ($isBuyer) {
            unset($row['mer_id'], $row['buyer_uid']);
        } else {
            unset($row['buyer_uid'], $row['is_del']);
        }
        $receipt = $this->receiptRow($orderId);
        $row['receipt'] = $receipt ? $this->formatReceipt($receipt) : null;
        return $row;
    }

    /** 买家确认金额（1→2 待支付） */
    public function confirm(int $uid, int $orderId): array
    {
        $order = Db::name(self::TABLE)->where('id', $orderId)->where('is_del', 0)->find();
        if (!$order) throw new ValidateException('订单不存在');
        if ((int)$order['buyer_uid'] !== $uid) throw new ValidateException('无权操作');
        if ((int)$order['status'] === self::ST_WAIT_PAY) return $this->format($order);
        if ((int)$order['status'] !== self::ST_WAIT_CONFIRM) throw new ValidateException('当前状态不可确认');
        $now = time();
        Db::name(self::TABLE)->where('id', $orderId)->update(['status' => self::ST_WAIT_PAY, 'confirm_time' => $now]);
        return $this->format(Db::name(self::TABLE)->where('id', $orderId)->find());
    }

    /** 我的撮合订单（买家列表） */
    public function mine(int $uid, int $page, int $limit): array
    {
        $q = Db::name(self::TABLE)->where('buyer_uid', $uid)->where('is_del', 0);
        $count = $q->count();
        $list = Db::name(self::TABLE)->where('buyer_uid', $uid)->where('is_del', 0)
            ->order('id DESC')->page($page, $limit)->select()->toArray();
        foreach ($list as &$row) {
            $row = $this->format($row);
            unset($row['buyer_uid'], $row['is_del']);
        }
        unset($row);
        return ['count' => $count, 'list' => $list];
    }

    // ---------------- L-18 合同/定金/履约登记（不接真实支付） ----------------

    /** 合同/定金/付款方式登记（买家、供应商员工；平台可代登记） */
    public function contract(int $uid, int $orderId, array $data, bool $asPlatform = false): array
    {
        $order = $this->loadOrder($orderId);
        $role = $this->actorRole($order, $uid, $asPlatform);
        if ((int)$order['status'] === self::ST_CLOSED) throw new ValidateException('订单已关闭，不可登记合同');
        if ((int)$order['status'] === self::ST_WAIT_CONFIRM) throw new ValidateException('请先由买家确认金额');

        $contractNo = trim((string)($data['contract_no'] ?? ''));
        if (mb_strlen($contractNo) > 32) throw new ValidateException('合同号最多 32 个字符');
        $contractStatus = (int)($data['contract_status'] ?? 0);
        if (!in_array($contractStatus, [0, 1, 2], true)) throw new ValidateException('合同状态不合法');
        $deposit = round((float)($data['deposit_amount'] ?? 0), 2);
        if ($deposit < 0) throw new ValidateException('定金金额不能为负');
        $depositStatus = (int)($data['deposit_status'] ?? 0);
        if (!in_array($depositStatus, [0, 1, 2], true)) throw new ValidateException('定金状态不合法');
        $payMethod = (string)($data['pay_method'] ?? '');
        if ($payMethod !== '' && !isset(self::PAY_METHODS[$payMethod])) throw new ValidateException('付款方式不合法');
        $payStatus = (int)($data['pay_status'] ?? 0);
        if (!in_array($payStatus, [0, 1, 2], true)) throw new ValidateException('付款状态不合法');
        if ($payStatus === 2 && $depositStatus === 0) $depositStatus = 1; // 付清默认定金已收
        $remark = trim((string)($data['remark'] ?? ''));
        if (mb_strlen($remark) > 255) $remark = mb_substr($remark, 0, 255);

        $now = time();
        $before = '合同号:' . ((string)$order['contract_no'] !== '' ? $order['contract_no'] : '未登记')
            . ' 定金:' . $this->depositText((int)$order['deposit_status'])
            . ' 付款:' . $this->payStatusText((int)$order['pay_status']);
        $after = '合同号:' . ($contractNo !== '' ? $contractNo : '未登记')
            . ' 定金:' . $this->depositText($depositStatus)
            . ' 付款:' . $this->payStatusText($payStatus);
        $contractTime = (int)$order['contract_time'] > 0 ? (int)$order['contract_time'] : ($contractNo !== '' ? $now : 0);

        Db::transaction(function () use ($orderId, $contractNo, $contractStatus, $deposit, $depositStatus, $payMethod, $payStatus, $now, $contractTime, $uid, $role, $before, $after, $remark) {
            Db::name(self::TABLE)->where('id', $orderId)->update([
                'contract_no' => $contractNo,
                'contract_status' => $contractStatus,
                'deposit_amount' => $deposit,
                'deposit_status' => $depositStatus,
                'pay_method' => $payMethod,
                'pay_status' => $payStatus,
                'contract_time' => $contractTime,
                'update_time' => $now,
            ]);
            $this->writeLog($orderId, 'contract', $before, $after, $uid, $role, $remark);
        });
        return $this->format($this->loadOrder($orderId));
    }

    /** 履约状态推进（供应商：备货/发货/异常；买家：收货/完成/异常；平台可代操作） */
    public function perform(int $uid, int $orderId, int $performStatus, string $remark = '', bool $asPlatform = false): array
    {
        $order = $this->loadOrder($orderId);
        $role = $this->actorRole($order, $uid, $asPlatform);
        if ((int)$order['status'] === self::ST_CLOSED) throw new ValidateException('订单已关闭');
        if ((int)$order['status'] === self::ST_WAIT_CONFIRM) throw new ValidateException('请先由买家确认金额');
        if (!in_array($performStatus, [0, 1, 2, 3, 4, 5], true)) throw new ValidateException('履约状态不合法');
        if ($role === 'supplier' && !in_array($performStatus, [1, 2, 5], true)) throw new ValidateException('供应商可操作：备货/发货/异常');
        if ($role === 'buyer' && !in_array($performStatus, [3, 4, 5], true)) throw new ValidateException('买家可操作：收货/完成/异常');
        $remark = trim($remark);
        if ($performStatus === 5 && $remark === '') throw new ValidateException('异常状态请填写说明');
        if (mb_strlen($remark) > 255) $remark = mb_substr($remark, 0, 255);

        $status = (int)$order['status'];
        if ($performStatus === 4) $status = self::ST_DONE;
        elseif (in_array($performStatus, [1, 2, 3, 5], true)) $status = self::ST_PERFORMING;

        $now = time();
        Db::transaction(function () use ($orderId, $performStatus, $status, $now, $uid, $role, $order, $remark) {
            Db::name(self::TABLE)->where('id', $orderId)->update([
                'perform_status' => $performStatus,
                'status' => $status,
                'update_time' => $now,
            ]);
            $this->writeLog($orderId, 'perform', $this->performText((int)$order['perform_status']), $this->performText($performStatus), $uid, $role, $remark);
        });
        return $this->format($this->loadOrder($orderId));
    }

    // ---------------- 线下收款确认（方案 A：货款线下/对公，平台只收服务费） ----------------

    /**
     * 买家提交线下转账凭证：待付款 → 待确认收款
     * 幂等：重复提交只覆盖同一条待确认记录，不产生多条；已收款直接返回现状。
     */
    public function payApply(int $uid, int $orderId, array $data): array
    {
        $order = $this->loadOrder($orderId);
        if ((int)$order['buyer_uid'] !== $uid) throw new ValidateException('无权操作');
        $status = (int)$order['status'];
        if ($status === self::ST_CLOSED) throw new ValidateException('订单已关闭，不可提交收款凭证');
        if ($status === self::ST_WAIT_CONFIRM) throw new ValidateException('请先由买家确认金额');
        $payStatus = (int)$order['pay_status'];
        $receipt = $this->receiptRow($orderId);
        if ($payStatus === self::PAY_PAID) {
            return ['order' => $this->format($order), 'receipt' => $receipt ? $this->formatReceipt($receipt) : null, 'idempotent' => true];
        }
        if (!in_array($payStatus, [self::PAY_WAIT, self::PAY_PENDING_CONFIRM], true)) {
            throw new ValidateException('当前付款状态不可提交转账凭证');
        }
        $input = $this->receiptInput($data, (float)$order['amount']);
        $now = time();
        $before = $this->payStatusText($payStatus);
        Db::transaction(function () use ($orderId, $order, $input, $now, $uid, $before) {
            $exists = $this->receiptRow($orderId);
            $row = [
                'order_id' => $orderId,
                'rfq_id' => (int)$order['rfq_id'],
                'buyer_uid' => (int)$order['buyer_uid'],
                'mer_id' => (int)$order['mer_id'],
                'amount' => $input['amount'],
                'pay_method' => $input['pay_method'],
                'voucher_no' => $input['voucher_no'],
                'voucher_url' => $input['voucher_url'],
                'paid_time' => $input['paid_time'],
                'status' => 0,
                'apply_uid' => $uid,
                'apply_time' => $now,
                'remark' => $input['remark'],
                'update_time' => $now,
            ];
            if ($exists) {
                Db::name(self::RECEIPT)->where('receipt_id', (int)$exists['receipt_id'])->update($row);
            } else {
                $row['create_time'] = $now;
                Db::name(self::RECEIPT)->insert($row);
            }
            Db::name(self::TABLE)->where('id', $orderId)->update([
                'pay_status' => self::PAY_PENDING_CONFIRM,
                'pay_method' => $input['pay_method'],
                'update_time' => $now,
            ]);
            $this->writeLog($orderId, 'pay_apply', $before, '待确认收款', $uid, 'buyer', $input['remark']);
        });
        $fresh = $this->receiptRow($orderId);
        return ['order' => $this->format($this->loadOrder($orderId)), 'receipt' => $fresh ? $this->formatReceipt($fresh) : null];
    }

    /**
     * 卖家/平台确认线下收款：待付款|待确认收款 → 已收款（待发货）
     * 权限：仅该单卖家员工或平台；买家不可确认。
     * 幂等：已收款后重复确认直接返回现状（不重复写日志/通知）。
     */
    public function confirmReceipt(int $uid, int $orderId, array $data, bool $asPlatform = false): array
    {
        $order = $this->loadOrder($orderId);
        $role = $this->actorRole($order, $uid, $asPlatform);
        if ($role === 'buyer') throw new ValidateException('买家不可确认收款，请由卖家或平台操作');
        $status = (int)$order['status'];
        if ($status === self::ST_CLOSED) throw new ValidateException('订单已关闭，不可确认收款');
        if ($status === self::ST_WAIT_CONFIRM) throw new ValidateException('请先由买家确认金额');
        $payStatus = (int)$order['pay_status'];
        $receipt = $this->receiptRow($orderId);
        if ($payStatus === self::PAY_PAID) {
            return ['order' => $this->format($order), 'receipt' => $receipt ? $this->formatReceipt($receipt) : null, 'idempotent' => true];
        }
        if (!in_array($payStatus, [self::PAY_WAIT, self::PAY_PENDING_CONFIRM], true)) {
            throw new ValidateException('当前付款状态不可确认收款');
        }
        // 金额默认取买家提交额，未提交则取订单金额；必须与订单应收金额一致（P0 只支持全款确认，定金/尾款走既有合同登记）
        $defaultAmount = $receipt ? (float)$receipt['amount'] : (float)$order['amount'];
        $input = $this->receiptInput($data, (float)$order['amount'], $defaultAmount);
        $operatorName = $this->operatorName($uid, $asPlatform);
        $now = time();
        $before = $this->payStatusText($payStatus);
        $rfqId = (int)$order['rfq_id'];
        $buyerUid = (int)$order['buyer_uid'];
        $title = (string)$order['title'];
        $amountText = number_format((float)$order['amount'], 2, '.', '');
        Db::transaction(function () use ($orderId, $order, $input, $now, $uid, $role, $operatorName, $before) {
            $exists = $this->receiptRow($orderId);
            $row = [
                'order_id' => $orderId,
                'rfq_id' => (int)$order['rfq_id'],
                'buyer_uid' => (int)$order['buyer_uid'],
                'mer_id' => (int)$order['mer_id'],
                'amount' => $input['amount'],
                'pay_method' => $input['pay_method'],
                'voucher_no' => $input['voucher_no'],
                'voucher_url' => $input['voucher_url'],
                'paid_time' => $input['paid_time'],
                'status' => 1,
                'confirm_uid' => $uid,
                'confirm_role' => $role,
                'confirm_name' => $operatorName,
                'confirm_time' => $now,
                'remark' => $input['remark'],
                'update_time' => $now,
            ];
            if ($exists) {
                Db::name(self::RECEIPT)->where('receipt_id', (int)$exists['receipt_id'])->update($row);
            } else {
                $row['apply_uid'] = $uid;
                $row['apply_time'] = $now;
                $row['create_time'] = $now;
                Db::name(self::RECEIPT)->insert($row);
            }
            $orderUpdate = [
                'pay_status' => self::PAY_PAID,
                'pay_method' => $input['pay_method'],
                'update_time' => $now,
            ];
            if ((float)$order['deposit_amount'] > 0) $orderUpdate['deposit_status'] = 1;
            if ((int)$order['status'] === self::ST_WAIT_PAY) {
                $orderUpdate['status'] = self::ST_PERFORMING;
                $orderUpdate['perform_status'] = 0; // 已收款 → 待发货
            }
            Db::name(self::TABLE)->where('id', $orderId)->update($orderUpdate);
            $this->writeLog($orderId, 'pay_confirm', $before, '已收款·待发货', $uid, $role, $input['remark']);
        });
        // 通知买家「卖家已确认收款」（失败不影响主流程）
        try {
            (new NoticeRepository())->add(
                $buyerUid,
                'rfq_pay',
                '卖家已确认收款',
                '订单「' . $title . '」卖家已确认收到货款 ¥' . $amountText . '，将尽快安排备货发货。',
                '/pages/meishida-publish/rfq-detail?id=' . $rfqId
            );
        } catch (\Throwable $e) {
            \think\facade\Log::error('rfq pay confirm notice failed: ' . $e->getMessage());
        }
        $fresh = $this->receiptRow($orderId);
        return ['order' => $this->format($this->loadOrder($orderId)), 'receipt' => $fresh ? $this->formatReceipt($fresh) : null];
    }

    /** 收款记录（买家本人 / 该商家员工可看） */
    public function receipt(int $uid, int $orderId): array
    {
        $order = $this->loadOrder($orderId);
        $this->actorRole($order, $uid, false);
        $row = $this->receiptRow($orderId);
        return ['order' => $this->format($order), 'receipt' => $row ? $this->formatReceipt($row) : null];
    }

    /** 校验线下收款入参（金额必须等于订单应收金额；凭证/时间/备注做长度与合法性校验） */
    private function receiptInput(array $data, float $orderAmount, ?float $defaultAmount = null): array
    {
        $amount = round((float)($data['amount'] ?? ($defaultAmount ?? $orderAmount)), 2);
        if ($amount <= 0) throw new ValidateException('请填写收款金额');
        if (abs($amount - round($orderAmount, 2)) > 0.01) {
            throw new ValidateException('收款金额需与订单应收金额一致（¥' . number_format($orderAmount, 2, '.', '') . '）');
        }
        $payMethod = trim((string)($data['pay_method'] ?? ''));
        if ($payMethod === '') $payMethod = 'offline_bank';
        if (!isset(self::PAY_METHODS[$payMethod])) throw new ValidateException('收款方式不合法');
        $voucherNo = trim((string)($data['voucher_no'] ?? ''));
        if (mb_strlen($voucherNo) > 64) throw new ValidateException('凭证号最多 64 个字符');
        $voucherUrl = trim((string)($data['voucher_url'] ?? ''));
        if (mb_strlen($voucherUrl) > 500) throw new ValidateException('凭证图片地址最多 500 个字符');
        $paidTime = (int)($data['paid_time'] ?? 0);
        if ($paidTime <= 0) $paidTime = time();
        if ($paidTime > time() + 300) throw new ValidateException('付款时间不能晚于当前时间');
        $remark = trim((string)($data['remark'] ?? ''));
        if (mb_strlen($remark) > 255) $remark = mb_substr($remark, 0, 255);
        return [
            'amount' => $amount,
            'pay_method' => $payMethod,
            'voucher_no' => $voucherNo,
            'voucher_url' => $voucherUrl,
            'paid_time' => $paidTime,
            'remark' => $remark,
        ];
    }

    private function receiptRow(int $orderId): ?array
    {
        $row = Db::name(self::RECEIPT)->where('order_id', $orderId)->find();
        return $row ?: null;
    }

    private function formatReceipt(array $row): array
    {
        $row['amount'] = number_format((float)$row['amount'], 2, '.', '');
        $row['pay_method_text'] = self::PAY_METHODS[(string)($row['pay_method'] ?? '')] ?? '';
        $row['status_text'] = [0 => '待确认', 1 => '已确认', 2 => '已驳回'][(int)$row['status']] ?? '未知';
        $row['confirm_role_text'] = ['supplier' => '卖家', 'platform' => '平台'][(string)($row['confirm_role'] ?? '')] ?? '';
        $row['paid_time_text'] = (int)$row['paid_time'] > 0 ? date('Y-m-d H:i', (int)$row['paid_time']) : '';
        $row['apply_time_text'] = (int)$row['apply_time'] > 0 ? date('Y-m-d H:i', (int)$row['apply_time']) : '';
        $row['confirm_time_text'] = (int)$row['confirm_time'] > 0 ? date('Y-m-d H:i', (int)$row['confirm_time']) : '';
        unset($row['apply_uid'], $row['confirm_uid'], $row['buyer_uid'], $row['mer_id']);
        return $row;
    }

    /** 操作人名称（平台取后台管理员，卖家取用户昵称；失败不阻断） */
    private function operatorName(int $uid, bool $asPlatform): string
    {
        try {
            if ($asPlatform) {
                $name = (string)Db::name('system_admin')->where('admin_id', $uid)->value('real_name');
                if ($name === '') $name = (string)Db::name('system_admin')->where('admin_id', $uid)->value('account');
            } else {
                $name = (string)Db::name('user')->where('uid', $uid)->value('nickname');
            }
            return mb_substr(trim($name), 0, 64);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** 合同/履约日志（买家本人 / 该商家员工） */
    public function logs(int $uid, int $orderId): array
    {
        $order = $this->loadOrder($orderId);
        $this->actorRole($order, $uid, false);
        $rows = Db::name(self::LOG)->where('order_id', $orderId)->order('log_id DESC')->limit(100)->select()->toArray();
        foreach ($rows as &$r) {
            $r['create_time_text'] = $r['create_time'] ? date('Y-m-d H:i', (int)$r['create_time']) : '';
            $r['operator_role_text'] = ['buyer' => '买家', 'supplier' => '供应商', 'platform' => '平台'][$r['operator_role']] ?? $r['operator_role'];
        }
        unset($r);
        return $rows;
    }

    private function loadOrder(int $orderId): array
    {
        $order = Db::name(self::TABLE)->where('id', $orderId)->where('is_del', 0)->find();
        if (!$order) throw new ValidateException('订单不存在');
        return $order;
    }

    /** 判定操作者角色：platform 直通；否则买家本人 / 该商家员工 */
    private function actorRole(array $order, int $uid, bool $asPlatform): string
    {
        if ($asPlatform) return 'platform';
        if ((int)$order['buyer_uid'] === $uid) return 'buyer';
        $merId = $this->supplierMerIdOrZero($uid);
        if ($merId > 0 && $merId === (int)$order['mer_id']) return 'supplier';
        throw new ValidateException('无权操作该订单');
    }

    /**
     * 供应商侧身份 → 归属店（scope-batch2，2026-12-20）
     *
     * 原实现 `value('mer_id')`（无 order by，取物理首行 = id 最小绑定），
     * 一账号多店时（uid18 = mer43 店主 + mer46 员工）可能取到 mer46：
     * 撮合订单详情/合同登记/履约推进/收货/日志 的「是否本店供应商」判定随之出错，
     * 属「按 uid 猜店」。现统一委托 MerchantProductRepository::resolveMerchantScope()。
     * 契约保持：无绑定 → 0（调用方统一回「无权操作/查看该订单」，不泄露订单存在性）；
     * 真歧义原样抛出 400，绝不静默挑一家店。
     * 归属强校验不变：调用方仍要求 mer_id === order.mer_id。
     */
    private function supplierMerIdOrZero(int $uid): int
    {
        try {
            return app()->make(MerchantProductRepository::class)->resolveMerchantScope($uid);
        } catch (ValidateException $e) {
            if (mb_strpos($e->getMessage(), 'MERCHANT_AMBIGUOUS') !== false) {
                throw $e;
            }
            return 0;
        }
    }

    private function writeLog(int $orderId, string $action, string $from, string $to, int $uid, string $role, string $remark): void
    {
        Db::name(self::LOG)->insert([
            'order_id' => $orderId,
            'action' => $action,
            'from_status' => $from,
            'to_status' => $to,
            'operator_uid' => $uid,
            'operator_role' => $role,
            'remark' => $remark,
            'create_time' => time(),
        ]);
    }

    private function depositText(int $v): string
    {
        return [0 => '未收', 1 => '已收', 2 => '已退'][$v] ?? '未知';
    }

    private function payStatusText(int $v): string
    {
        return [0 => '未付', 1 => '已付定金', 2 => '已付清', 3 => '待确认收款'][$v] ?? '未知';
    }

    private function performText(int $v): string
    {
        return [0 => '待履约', 1 => '备货中', 2 => '已发货', 3 => '已收货', 4 => '已完成', 5 => '异常'][$v] ?? '未知';
    }

    private function format(array $row): array
    {
        $status = (int)$row['status'];
        $payStatus = (int)($row['pay_status'] ?? 0);
        $performStatus = (int)($row['perform_status'] ?? 0);
        // 状态机（方案 A 线下收款）：待买家确认 → 待付款 → 待确认收款 → 已收款·待发货 → 履约中/已完成
        if ($status === self::ST_WAIT_PAY) {
            $text = $payStatus === self::PAY_PENDING_CONFIRM ? '待确认收款'
                : ($payStatus === self::PAY_DEPOSIT ? '已收定金·待付尾款' : '待付款');
        } elseif ($status === self::ST_PERFORMING && $performStatus === 0) {
            $text = $payStatus === self::PAY_PAID ? '已收款·待发货' : '履约中';
        } else {
            $text = [
                self::ST_WAIT_CONFIRM => '待买家确认',
                self::ST_WAIT_PAY => '待付款',
                self::ST_CLOSED => '已关闭',
                self::ST_PERFORMING => '履约中',
                self::ST_DONE => '已完成',
            ][$status] ?? '未知';
        }
        $row['status_text'] = $text;
        $row['create_time_text'] = $row['create_time'] ? date('Y-m-d H:i', (int)$row['create_time']) : '';
        $row['amount'] = number_format((float)$row['amount'], 2, '.', '');
        $row['deposit_amount'] = number_format((float)($row['deposit_amount'] ?? 0), 2, '.', '');
        $row['contract_status_text'] = [0 => '未登记', 1 => '已登记', 2 => '双方确认'][(int)($row['contract_status'] ?? 0)] ?? '未知';
        $row['deposit_status_text'] = $this->depositText((int)($row['deposit_status'] ?? 0));
        $row['pay_method_text'] = self::PAY_METHODS[(string)($row['pay_method'] ?? '')] ?? '';
        $row['pay_status_text'] = $this->payStatusText($payStatus);
        $row['perform_status_text'] = $this->performText((int)($row['perform_status'] ?? 0));
        $row['contract_time_text'] = !empty($row['contract_time']) ? date('Y-m-d H:i', (int)$row['contract_time']) : '';
        $row['pay_methods'] = self::PAY_METHODS;
        return $row;
    }
}
