<?php
// +----------------------------------------------------------------------
// | 每食达 · B2b 退款通知落本地 + 退款状态回写 / 分润冲销服务
// +----------------------------------------------------------------------
// | 背景（2026-12-13 全链路回归 P1）：B2b 真实退款成功后，retail_refund_notify
// | 只落日志，本地 eb_store_refund_order 0 行、订单仍 paid=1/待发货、分润未冲销，
// | 存在重复发货/对账风险。
// |
// | 本服务把退款通知按现有退款状态机语义落库（不新建表）：
// |   1) 定位本地订单：out_trade_no → eb_store_group_order.group_order_sn（常规支付）
// |      → eb_store_order.order_sn（普通商城单兜底）
// |   2) 幂等键：eb_store_refund_order.refund_order_sn = out_refund_no（唯一键，
// |      与余额台账 uk_biz_key 同范式；重复通知不重复落行/不重复冲销）
// |   3) 退款单 status=3（已退款）；订单全退时 status=-1（OrderStatus::ORDER_STATUS_REFUND）
// |      + eb_store_refund_status / eb_store_order_status 状态链
// |   4) 分润冲正复用 ProfitCalcRepository::reverse()（biz_key=o:/r: 幂等），
// |      佣金/销售提成复用各自 applyRefunds()（biz_key=cr: 等幂等）——重复回放冲销 0 次
// |   5) 金额校验：refund_amount ≤ 本地订单实付；refund_amount ≤ 通知 order_amount；
// |      累计退款 ≤ 实付；不一致拒绝（非 200 让微信重试）+ 告警
// |   6) 失败分支写 eb_meishida_pay_alert（agent-146 交付，表未部署时 ready() 静默降级；
// |      本服务额外做 class_exists + try/catch 双保险，见 recordAlert 的 TODO(告警落表)）
// |
// | 红线：不改支付回调的验签/解密逻辑；不改 eb_store_order.paid（已支付事实）；
// |       订单 status=-1 仅由「全额退款」正常驱动；不改动其它支付文件。
// +----------------------------------------------------------------------

namespace app\common\services\pay;

use app\common\repositories\meishida\MeishidaPayAlertRepository;
use app\common\repositories\meishida\ProfitCalcRepository;
use app\common\repositories\meishida\ProfitRefundReversalRepository;
use think\facade\Db;
use think\facade\Log;
use think\exception\ValidateException;

class B2bRefundService
{
    /** eb_store_refund_order.status：3=已退款（与 StoreRefundOrderRepository 常量一致） */
    const REFUND_STATUS_SUCCESS = 3;
    /** eb_store_refund_order.status：0=待审核（后台发起但微信尚未确认时的「退款中」） */
    const REFUND_STATUS_WAIT = 0;
    /** eb_store_refund_order.refund_type：1=仅退款 */
    const REFUND_TYPE_ONLY_PRICE = 1;

    /** 本地退款单状态文案（eb_store_refund_order.status） */
    const REFUND_STATUS_TEXT = [
        -2 => '已取消',
        -1 => '审核未通过/退款失败',
        0 => '退款中',
        1 => '待退货',
        2 => '待收货',
        3 => '已退款',
        4 => '平台介入',
    ];

    /** 微信系支付方式（StoreOrderRepository::PAY_TYPE：1=weixin 2=routine 3=h5 6=weixinQr 8=weixinBarCode） */
    const WECHAT_PAY_TYPES = [1, 2, 3, 6, 8];

    /** 累计退款金额比较容差（分） */
    const FEN_TOLERANCE = 0;

    /** 退款原因码 → 中文（退款单 refund_message 展示用） */
    const REASON_TEXT = [
        'REFUND_REASON_PRODUCT' => '产品问题',
        'REFUND_REASON_AFTER_SALE' => '售后问题',
        'REFUND_REASON_INTENTION' => '意愿问题',
        'REFUND_REASON_PRICE' => '价格问题',
        'REFUND_REASON_OTHER' => '其他',
        'REFUND_FROM_CS' => '客服退款',
        'REFUND_FROM_USER' => '用户申请',
        'REFUND_FROM_OTHER' => '其他渠道',
    ];

    // =====================================================================
    // 主入口：retail_refund_notify
    // =====================================================================

    /**
     * 处理退款通知（幂等）。返回处理摘要，供控制器记日志。
     *
     * 应答语义：
     *  - 可重试异常（金额不一致/落账失败）→ 抛 RuntimeException('[reason] 描述')，
     *    由 B2bNotice 落告警并返回非 200，让微信按策略重试（重放幂等）。
     *  - 不可恢复但无需重试（本地无此单 / 团购暂不支持 / REFUND_FAIL）→ 记告警 + 日志后返回，
     *    由 B2bNotice 应答 success（避免重试风暴）。
     *
     * @param array $notify 解密后的消息推送体
     * @return array{handled:bool,reason:string,out_refund_no:string,out_trade_no:string,refund_order_ids:int[],full_refund:bool[],already:bool}
     * @throws \RuntimeException 可重试的落账/校验失败（带 [reason_code] 前缀）
     */
    public function handleRefundNotify(array $notify): array
    {
        $outRefundNo = trim((string)($notify['out_refund_no'] ?? ''));
        $outTradeNo = trim((string)($notify['out_trade_no'] ?? ''));
        $refundStatus = strtoupper(trim((string)($notify['refund_status'] ?? '')));
        $refundFen = (int)($notify['refund_amount'] ?? 0);
        $notifyOrderFen = (int)($notify['order_amount'] ?? 0);
        $refundId = (string)($notify['refund_id'] ?? '');
        $wxRefundId = (string)($notify['wxpay_refund_id'] ?? '');
        $refundTime = (string)($notify['refund_time'] ?? '');
        $description = trim((string)($notify['description'] ?? ''));

        $summary = [
            'handled' => false, 'reason' => '', 'out_refund_no' => $outRefundNo,
            'out_trade_no' => $outTradeNo, 'refund_order_ids' => [], 'full_refund' => [], 'already' => false,
        ];

        Log::info('[msd:b2b refund] notify out_refund_no=' . $outRefundNo . ' out_trade_no=' . $outTradeNo
            . ' refund_status=' . $refundStatus . ' refund_fen=' . $refundFen
            . ' order_fen=' . $notifyOrderFen . ' refund_id=' . $refundId);

        if ($outRefundNo === '' || $outTradeNo === '') {
            throw new \RuntimeException('[refund_notify_invalid] 退款通知缺少 out_refund_no/out_trade_no');
        }
        if ($refundStatus !== 'REFUND_SUCC') {
            if ($refundStatus === 'REFUND_FAIL') {
                // 微信侧退款失败：本地不置已退款，退款单置 -1 + 告警供人工跟进（不重试）
                Log::warning('[msd:b2b refund] REFUND_FAIL out_refund_no=' . $outRefundNo
                    . ' out_trade_no=' . $outTradeNo);
                $this->markRefundFailedBySn($outRefundNo, '微信侧退款失败（refund_status=REFUND_FAIL）');
                $this->recordAlert('notify_refund_fail', 'refund_fail', $notify,
                    '微信侧退款失败 refund_status=REFUND_FAIL out_refund_no=' . $outRefundNo);
                $summary['reason'] = 'refund_fail';
                return $summary;
            }
            // 未知 refund_status：记录告警，应答 success（无法判定是否成功，避免误置）
            Log::warning('[msd:b2b refund] unknown refund_status=' . $refundStatus
                . ' out_refund_no=' . $outRefundNo);
            $this->recordAlert('notify_refund_fail', 'refund_status_unknown', $notify,
                '未知 refund_status=' . $refundStatus . ' out_refund_no=' . $outRefundNo);
            $summary['reason'] = 'refund_status_unknown';
            return $summary;
        }
        if ($refundFen < 1) {
            throw new \RuntimeException('[refund_amount_mismatch] 退款金额非法 refund_amount=' . $refundFen);
        }

        // ① 定位本地订单（组单 → 普通商城单 → 团购单）
        $local = $this->locateLocalOrder($outTradeNo);
        if (!$local['found']) {
            Log::warning('[msd:b2b refund] ORDER_NOT_FOUND out_trade_no=' . $outTradeNo
                . ' out_refund_no=' . $outRefundNo . ' refund_fen=' . $refundFen
                . ' action=ack_success_for_reconcile');
            $this->recordAlert('notify_refund_apply_fail', 'refund_order_missing', $notify,
                '本地订单不存在 out_trade_no=' . $outTradeNo . ' out_refund_no=' . $outRefundNo
                . ' refund_fen=' . $refundFen . ' action=ack_success_for_reconcile');
            $summary['reason'] = 'order_missing';
            return $summary;
        }
        if ($local['biz'] === 'groupbuy') {
            // 社区团购 B2b 退款状态机二期接入：先告警 + 应答 success（不误改团订单状态）
            Log::warning('[msd:b2b refund] GROUPBUY_REFUND_UNSUPPORTED out_trade_no=' . $outTradeNo
                . ' out_refund_no=' . $outRefundNo);
            $this->recordAlert('notify_refund_apply_fail', 'groupbuy_refund_unsupported', $notify,
                '社区团购 B2b 退款暂未接入本地状态机 out_trade_no=' . $outTradeNo);
            $summary['reason'] = 'groupbuy_unsupported';
            return $summary;
        }

        // ② 金额校验（fail-closed，拒绝后让微信重试 + 告警；重试仍失败则留待人工对账）
        $this->assertAmounts($local, $refundFen, $notifyOrderFen, $outRefundNo);

        // ③ 按子单分配退款金额（单子单=全额；多子单按实付比例分摊）
        $allocations = $this->allocate($local, $refundFen);
        $refundMessage = $this->refundMessage($notify, $description);
        $createdOrUpdated = [];
        $fullFlags = [];
        foreach ($allocations as $i => $alloc) {
            $order = $alloc['order'];
            $refundSn = count($allocations) > 1
                ? substr($outRefundNo, 0, 29) . '_' . ($i + 1)
                : $outRefundNo;
            [$refundOrderId, $already] = $this->ensureRefundOrder(
                $order, $refundSn, $alloc['fen'], $notify, $refundMessage, $refundId, $wxRefundId, $refundTime
            );
            if ($already) {
                $summary['already'] = true;
            }
            $full = $this->applyRefundState($local, $order, $refundOrderId, $refundSn, $alloc['fen']);
            $createdOrUpdated[] = $refundOrderId;
            $fullFlags[$refundOrderId] = $full;
        }

        // ④ 冲销分润/佣金（幂等：ProfitCalcRepository::reverse 依 biz_key o:/r: 去重）
        $this->reverseProfitAndCommission($allocations);

        // ⑤ 落账复核（关键：回查退款单/订单状态，未达成 → 抛 apply 类异常让微信重试）
        $this->verifyApplied($allocations, $fullFlags, $outRefundNo);

        // ⑤.1 1.0.285：退款到账通知（复核通过=钱真的到账后才发；异常内吞不阻断退款）
        //   买家 refund.done「退款已原路退回 ¥X」/ 商户 refund.merchant_closed|partial「退款已退回」
        $this->notifyRefundDone($allocations, $fullFlags, $createdOrUpdated, $outRefundNo);

        $summary['handled'] = true;
        $summary['reason'] = $summary['already'] ? 'idempotent_replay' : 'applied';
        $summary['refund_order_ids'] = $createdOrUpdated;
        $summary['full_refund'] = $fullFlags;
        Log::info('[msd:b2b refund] applied out_refund_no=' . $outRefundNo . ' out_trade_no=' . $outTradeNo
            . ' refund_ids=' . implode(',', $createdOrUpdated)
            . ' full=' . json_encode($fullFlags) . ' already=' . ($summary['already'] ? 1 : 0));
        return $summary;
    }

    // =====================================================================
    // 订单定位 / 金额校验 / 金额分摊
    // =====================================================================

    /**
     * 按支付单号定位本地订单（只读）
     * @return array{found:bool,biz:string,group_order:?array,orders:array,pay_fen:int,order_ids:int[]}
     */
    public function locateLocalOrder(string $outTradeNo): array
    {
        $outTradeNo = trim($outTradeNo);
        $empty = ['found' => false, 'biz' => 'unknown', 'group_order' => null, 'orders' => [], 'pay_fen' => 0, 'order_ids' => []];
        if ($outTradeNo === '') {
            return $empty;
        }
        try {
            // ① 常规支付：out_trade_no = eb_store_group_order.group_order_sn
            $group = Db::name('store_group_order')->where('group_order_sn', $outTradeNo)
                ->field('group_order_id,group_order_sn,uid,paid,pay_price,pay_type,is_del')
                ->find();
            if ($group) {
                $orders = Db::name('store_order')->where('group_order_id', (int)$group['group_order_id'])
                    ->order('order_id asc')->select()->toArray();
                $orders = array_values(array_filter($orders, function ($o) {
                    return (int)$o['is_del'] === 0;
                }));
                if (!$orders) {
                    return $empty;
                }
                return [
                    'found' => true,
                    'biz' => 'order',
                    'group_order' => $group,
                    'orders' => $orders,
                    'pay_fen' => (int)round(((float)$group['pay_price']) * 100),
                    'order_ids' => array_map(function ($o) { return (int)$o['order_id']; }, $orders),
                ];
            }
        } catch (\Throwable $e) {
            Log::error('[msd:b2b refund] 定位组单失败 sn=' . $outTradeNo . ' err=' . $e->getMessage());
            throw new \RuntimeException('[refund_apply_fail] 本地订单查询异常: ' . $e->getMessage());
        }
        try {
            // ② 普通商城单兜底：out_trade_no = eb_store_order.order_sn（无组单/合单/历史单）
            $order = Db::name('store_order')->where('order_sn', $outTradeNo)
                ->where('is_del', 0)->find();
            if ($order) {
                return [
                    'found' => true,
                    'biz' => 'store_order',
                    'group_order' => null,
                    'orders' => [$order],
                    'pay_fen' => (int)round(((float)$order['pay_price']) * 100),
                    'order_ids' => [(int)$order['order_id']],
                ];
            }
        } catch (\Throwable $e) {
            Log::error('[msd:b2b refund] 定位普通单失败 sn=' . $outTradeNo . ' err=' . $e->getMessage());
            throw new \RuntimeException('[refund_apply_fail] 本地订单查询异常: ' . $e->getMessage());
        }
        // ③ 社区团购单（二期状态机，先识别以便告警分类）
        try {
            $gb = Db::name('meishida_group_order')->where('order_sn', $outTradeNo)
                ->field('order_id,order_sn,uid,status,pay_amount,amount,is_del')->find();
            if ($gb) {
                $yuan = (float)$gb['pay_amount'];
                if ($yuan <= 0) $yuan = (float)$gb['amount'];
                return [
                    'found' => true,
                    'biz' => 'groupbuy',
                    'group_order' => null,
                    'orders' => [$gb],
                    'pay_fen' => (int)round($yuan * 100),
                    'order_ids' => [(int)$gb['order_id']],
                ];
            }
        } catch (\Throwable $e) {
            // 团购表未部署时忽略
        }
        return $empty;
    }

    /**
     * 金额校验：
     *  - 通知 order_amount 与本地实付一致（防通知串单）
     *  - refund_amount ≤ 本地实付（任务 A：退款金额 ≤ 订单金额）
     *  - 累计已退款 + 本次 ≤ 本地实付（防超退）
     * @throws \RuntimeException [refund_amount_mismatch]
     */
    private function assertAmounts(array $local, int $refundFen, int $notifyOrderFen, string $outRefundNo): void
    {
        $localFen = (int)$local['pay_fen'];
        if ($notifyOrderFen > 0 && $localFen > 0 && $notifyOrderFen !== $localFen) {
            Log::warning('[msd:b2b refund] AMOUNT_MISMATCH out_refund_no=' . $outRefundNo
                . ' local_fen=' . $localFen . ' notify_order_fen=' . $notifyOrderFen
                . ' biz=' . $local['biz']);
            throw new \RuntimeException('[refund_amount_mismatch] 通知订单金额与本地实付不一致 local_fen='
                . $localFen . ' notify_order_fen=' . $notifyOrderFen . ' out_refund_no=' . $outRefundNo);
        }
        if ($localFen > 0 && $refundFen > $localFen) {
            Log::warning('[msd:b2b refund] AMOUNT_MISMATCH out_refund_no=' . $outRefundNo
                . ' refund_fen=' . $refundFen . ' local_fen=' . $localFen);
            throw new \RuntimeException('[refund_amount_mismatch] 退款金额超过订单实付 refund_fen='
                . $refundFen . ' local_fen=' . $localFen . ' out_refund_no=' . $outRefundNo);
        }
        // 累计退款（排除本次退款单号，避免「后台先落待审核行 + 通知回写」被重复计数）
        $refundedFen = $this->refundedFen($local['order_ids'], $outRefundNo);
        if ($localFen > 0 && ($refundedFen + $refundFen) > ($localFen + self::FEN_TOLERANCE)) {
            Log::warning('[msd:b2b refund] OVER_REFUND out_refund_no=' . $outRefundNo
                . ' refunded_fen=' . $refundedFen . ' refund_fen=' . $refundFen . ' local_fen=' . $localFen);
            throw new \RuntimeException('[refund_amount_mismatch] 累计退款超过订单实付 refunded_fen='
                . $refundedFen . ' refund_fen=' . $refundFen . ' local_fen=' . $localFen
                . ' out_refund_no=' . $outRefundNo);
        }
    }

    /** 已成功退款金额（分，status=3 且 is_del=0；可排除指定退款单号） */
    private function refundedFen(array $orderIds, string $excludeRefundSn = ''): int
    {
        $orderIds = array_values(array_filter(array_map('intval', $orderIds)));
        if (!$orderIds) {
            return 0;
        }
        $query = Db::name('store_refund_order')->whereIn('order_id', $orderIds)
            ->where('status', self::REFUND_STATUS_SUCCESS)->where('is_del', 0);
        if ($excludeRefundSn !== '') {
            $query->where('refund_order_sn', '<>', $excludeRefundSn);
        }
        $sum = (float)$query->sum('refund_price');
        return (int)round($sum * 100);
    }

    /**
     * 退款金额按子单实付比例分摊（单子单=全额；尾差归最后一单）
     * @return array<int,array{order:array,fen:int}>
     */
    private function allocate(array $local, int $refundFen): array
    {
        $orders = $local['orders'];
        if (count($orders) === 1) {
            return [['order' => $orders[0], 'fen' => $refundFen]];
        }
        $totalFen = 0;
        $weights = [];
        foreach ($orders as $order) {
            $fen = (int)round(((float)$order['pay_price']) * 100);
            $weights[] = $fen;
            $totalFen += $fen;
        }
        if ($totalFen <= 0) {
            // 异常数据：全部记到首单
            return [['order' => $orders[0], 'fen' => $refundFen]];
        }
        $out = [];
        $assigned = 0;
        $count = count($orders);
        foreach ($orders as $i => $order) {
            $fen = $i === $count - 1
                ? $refundFen - $assigned
                : (int)floor($refundFen * $weights[$i] / $totalFen);
            $assigned += $fen;
            if ($fen > 0) {
                $out[] = ['order' => $order, 'fen' => $fen];
            }
        }
        return $out ?: [['order' => $orders[0], 'fen' => $refundFen]];
    }

    /** 退款原因文案（≤128 字节，eb_store_refund_order.refund_message 限制） */
    private function refundMessage(array $notify, string $description): string
    {
        if ($description !== '') {
            return mb_strcut($description, 0, 120, 'UTF-8');
        }
        $texts = [];
        foreach (['refund_reason', 'refund_from'] as $key) {
            $v = strtoupper(trim((string)($notify[$key] ?? '')));
            if ($v !== '' && isset(self::REASON_TEXT[$v])) {
                $texts[] = self::REASON_TEXT[$v];
            }
        }
        $msg = $texts ? implode('/', array_unique($texts)) : 'B2b退款';
        return mb_strcut($msg, 0, 120, 'UTF-8');
    }

    // =====================================================================
    // 退款单落库（幂等）
    // =====================================================================

    /**
     * 幂等落退款单：refund_order_sn = out_refund_no（唯一键）。
     * 已存在（含后台发起时的 status=0 行）→ 校验金额一致后置 3，不重复插入。
     * @return array{0:int,1:bool} [refund_order_id, 是否已存在]
     * @throws \RuntimeException
     */
    private function ensureRefundOrder(
        array $order,
        string $refundSn,
        int $refundFen,
        array $notify,
        string $refundMessage,
        string $refundId,
        string $wxRefundId,
        string $refundTime
    ): array {
        $now = date('Y-m-d H:i:s');
        $yuan = number_format($refundFen / 100, 2, '.', '');
        $exists = Db::name('store_refund_order')->where('refund_order_sn', $refundSn)->find();
        if ($exists) {
            if ((int)$exists['order_id'] !== (int)$order['order_id']) {
                throw new \RuntimeException('[refund_order_mismatch] 退款单号已绑定其它订单 sn=' . $refundSn
                    . ' local_order_id=' . (int)$exists['order_id'] . ' notify_order_id=' . (int)$order['order_id']);
            }
            if (abs((float)$exists['refund_price'] - (float)$yuan) > 0.001) {
                throw new \RuntimeException('[refund_amount_mismatch] 本地退款单金额与通知不一致 sn=' . $refundSn
                    . ' local_yuan=' . $exists['refund_price'] . ' notify_yuan=' . $yuan);
            }
            $update = [];
            if ((int)$exists['status'] !== self::REFUND_STATUS_SUCCESS) {
                $update = [
                    'status' => self::REFUND_STATUS_SUCCESS,
                    'status_time' => $now,
                    'mark' => mb_strcut('B2b退款通知回写(原状态' . (int)$exists['status'] . ')', 0, 200, 'UTF-8'),
                ];
            }
            $mark = 'refund_id=' . $refundId . ' wxpay_refund_id=' . $wxRefundId
                . ' notify_refund_time=' . $refundTime . ' notify_time=' . $now;
            // 幂等：已是已退款态时只在首次回写退款渠道号，不重复 update（重复通知零写库）
            if ((int)$exists['status'] !== self::REFUND_STATUS_SUCCESS) {
                $update['admin_mark'] = mb_strcut($mark, 0, 255, 'UTF-8');
                Db::name('store_refund_order')->where('refund_order_id', (int)$exists['refund_order_id'])->update($update);
            }
            return [(int)$exists['refund_order_id'], true];
        }
        try {
            $id = Db::name('store_refund_order')->insertGetId([
                'refund_order_sn' => $refundSn,
                'order_id' => (int)$order['order_id'],
                'uid' => (int)$order['uid'],
                'mer_id' => (int)$order['mer_id'],
                'refund_type' => self::REFUND_TYPE_ONLY_PRICE,
                'refund_message' => $refundMessage,
                'refund_price' => $yuan,
                'refund_num' => 0,
                'status' => self::REFUND_STATUS_SUCCESS,
                'status_time' => $now,
                'create_time' => $now,
                'admin_id' => 0,
                'user_type' => 2,
                'mark' => mb_strcut('B2b退款通知落库 out_trade_no=' . (string)($notify['out_trade_no'] ?? ''), 0, 200, 'UTF-8'),
                'admin_mark' => mb_strcut('refund_id=' . $refundId . ' wxpay_refund_id=' . $wxRefundId
                    . ' notify_refund_time=' . $refundTime . ' notify_time=' . $now, 0, 255, 'UTF-8'),
            ]);
            return [(int)$id, false];
        } catch (\Throwable $e) {
            // 并发插入撞唯一键：重新读取（幂等）
            $row = Db::name('store_refund_order')->where('refund_order_sn', $refundSn)->find();
            if ($row && (int)$row['order_id'] === (int)$order['order_id']) {
                return [(int)$row['refund_order_id'], true];
            }
            Log::error('[msd:b2b refund] 退款单落库失败 sn=' . $refundSn . ' order_id=' . (int)$order['order_id']
                . ' err=' . $e->getMessage());
            throw new \RuntimeException('[refund_apply_fail] 本地退款单落库失败 sn=' . $refundSn . ' err=' . $e->getMessage());
        }
    }

    // =====================================================================
    // 订单/退款单状态回写
    // =====================================================================

    /**
     * 回写退款单状态链、订单退款状态、商品退款标记（幂等）
     * @return bool 该子单是否已全额退款
     */
    private function applyRefundState(array $local, array $order, int $refundOrderId, string $refundSn, int $refundFen): bool
    {
        $now = date('Y-m-d H:i:s');
        $orderId = (int)$order['order_id'];
        $orderPayFen = (int)round(((float)$order['pay_price']) * 100);
        $refundedFen = $this->refundedFen([$orderId]);
        $full = $orderPayFen > 0 && $refundedFen >= $orderPayFen;
        if ($orderPayFen <= 0) {
            $full = false;
        }

        // ① 退款商品明细（退款单详情展示用）：幂等，仅首次写入
        $hasProduct = (int)Db::name('store_refund_product')->where('refund_order_id', $refundOrderId)->count();
        if ($hasProduct === 0) {
            $products = Db::name('store_order_product')->where('order_id', $orderId)->select()->toArray();
            $sumLine = 0.0;
            foreach ($products as $p) {
                $sumLine += (float)$p['total_price'];
            }
            foreach ($products as $p) {
                $share = $sumLine > 0
                    ? round($refundFen / 100 * (float)$p['total_price'] / $sumLine, 2)
                    : 0;
                Db::name('store_refund_product')->insert([
                    'refund_order_id' => $refundOrderId,
                    'order_product_id' => (int)$p['order_product_id'],
                    'refund_price' => $share,
                    'refund_num' => $full ? (int)$p['product_num'] : 0,
                    'create_time' => $now,
                ]);
            }
            // ② 订单商品退款标记（0未退款 1退款中 2部分退款 3全退）
            foreach ($products as $p) {
                $isRefund = $full ? 3 : 2;
                if ((int)$p['is_refund'] !== $isRefund) {
                    Db::name('store_order_product')->where('order_product_id', (int)$p['order_product_id'])
                        ->update(['is_refund' => $isRefund]);
                }
            }
        }

        // ③ 退款单状态链（eb_store_refund_status，幂等：同一退款单同一 change_type 只写一次）
        $hasRefundLog = (int)Db::name('store_refund_status')->where('refund_order_id', $refundOrderId)
            ->where('change_type', 'refund_price')->count();
        if ($hasRefundLog === 0) {
            Db::name('store_refund_status')->insert([
                'refund_order_id' => $refundOrderId,
                'change_type' => 'refund_price',
                'change_message' => 'B2b退款通知：退款成功' . ($full ? '（全额）' : '（部分）'),
                'change_time' => $now,
            ]);
        }

        // ④ 订单日志：退款单维度（type=refund）幂等
        $hasOrderRefundLog = (int)Db::name('store_order_status')->where('order_id', $refundOrderId)
            ->where('type', 'refund')->where('change_type', 'refund_price')->count();
        if ($hasOrderRefundLog === 0) {
            Db::name('store_order_status')->insert([
                'order_id' => $refundOrderId,
                'order_sn' => $refundSn,
                'type' => 'refund',
                'change_type' => 'refund_price',
                'change_message' => '退款成功（B2b退款通知）',
                'nickname' => '系统',
                'uid' => 0,
                'user_type' => 0,
                'change_time' => $now,
            ]);
        }

        // ⑤ 全额退款：订单 status=-1（已退款）；不动 paid（已支付事实）
        if ($full) {
            Db::name('store_order')->where('order_id', $orderId)->where('status', '<>', -1)
                ->update(['status' => -1]);
            $hasAllRefundLog = (int)Db::name('store_order_status')->where('order_id', $orderId)
                ->where('type', 'order')->where('change_type', 'refund_all')->count();
            if ($hasAllRefundLog === 0) {
                Db::name('store_order_status')->insert([
                    'order_id' => $orderId,
                    'order_sn' => (string)$order['order_sn'],
                    'type' => 'order',
                    'change_type' => 'refund_all',
                    'change_message' => '订单已全部退款（B2b退款通知）',
                    'nickname' => '系统',
                    'uid' => 0,
                    'user_type' => 0,
                    'change_time' => $now,
                ]);
            }
            // 组单维度：全部子单都退款后补一条组单日志（无独立退款字段，仅留痕）
            if (!empty($local['group_order'])) {
                $groupOrderId = (int)$local['group_order']['group_order_id'];
                $unrefunded = (int)Db::name('store_order')->where('group_order_id', $groupOrderId)
                    ->where('is_del', 0)->where('status', '<>', -1)->count();
                if ($unrefunded === 0) {
                    $hasGroupLog = (int)Db::name('store_order_status')->where('order_id', $groupOrderId)
                        ->where('type', 'order')->where('change_type', 'refund_all')->count();
                    if ($hasGroupLog === 0) {
                        Db::name('store_order_status')->insert([
                            'order_id' => $groupOrderId,
                            'order_sn' => (string)$local['group_order']['group_order_sn'],
                            'type' => 'order',
                            'change_type' => 'refund_all',
                            'change_message' => '组单已全部退款（B2b退款通知）',
                            'nickname' => '系统',
                            'uid' => 0,
                            'user_type' => 0,
                            'change_time' => $now,
                        ]);
                    }
                }
            }
        }
        // ⑥ 售后单退款状态联动（售后审核同意发起的退款：通知回写成功 → 售后 refund_status=2 已退款）
        $this->syncAfterSaleRefundStatus($refundSn, \app\common\repositories\meishida\AfterSaleRepository::REFUND_DONE);

        return $full;
    }

    // =====================================================================
    // 分润 / 佣金冲销（复用现有幂等冲正范式）
    // =====================================================================

    /**
     * 冲销分润与佣金：
     *  - 利润快照：ProfitCalcRepository::reverse()（未结算 status 1→3；已结算生成 r:订单ID 负项；
     *    依 biz_key 幂等，重复回放不重复冲销）——与 msd:profit-refund 命令同一套逻辑
     *  - 订单佣金快照：MeishidaOrderCommissionRepository::applyRefunds（biz_key=cr: 幂等）
     *  - 商户销售员提成：StaffCommissionRepository::applyRefunds（幂等）
     * 分润冲销失败会抛 apply 类异常让微信重试；佣金/提成属旁路，失败只记日志（不阻断退款落账）。
     */
    private function reverseProfitAndCommission(array $allocations): void
    {
        try {
            $reversed = $this->reverseProfit();
            Log::info('[msd:b2b refund] profit reverse result=' . json_encode($reversed, JSON_UNESCAPED_UNICODE));
        } catch (\Throwable $e) {
            Log::error('[msd:b2b refund] 分润冲销失败 err=' . $e->getMessage());
            throw new \RuntimeException('[refund_apply_fail] 分润冲销失败: ' . $e->getMessage());
        }
        // 订单佣金快照（A4 退款扣回）：表/类未部署时静默跳过（类存在性守卫）
        try {
            $cls = \app\common\repositories\meishida\MeishidaOrderCommissionRepository::class;
            if (class_exists($cls)) {
                $res = app()->make($cls)->applyRefunds(20);
                Log::info('[msd:b2b refund] commission refund result=' . json_encode($res, JSON_UNESCAPED_UNICODE));
            }
        } catch (\Throwable $e) {
            Log::error('[msd:b2b refund] 订单佣金退款扣回失败（旁路，不阻断退款落账） err=' . $e->getMessage());
        }
        // 商户销售员提成冲回：同上
        try {
            $cls = \app\common\repositories\meishida\StaffCommissionRepository::class;
            if (class_exists($cls)) {
                $res = app()->make($cls)->applyRefunds(['limit' => 20]);
                Log::info('[msd:b2b refund] staff commission refund result=' . json_encode($res, JSON_UNESCAPED_UNICODE));
            }
        } catch (\Throwable $e) {
            Log::error('[msd:b2b refund] 销售员提成冲回失败（旁路，不阻断退款落账） err=' . $e->getMessage());
        }
    }

    /** 分润冲正（复用 msd:profit-refund 命令同一方法） */
    private function reverseProfit(): array
    {
        /** @var ProfitCalcRepository $repo */
        $repo = app()->make(ProfitCalcRepository::class);
        $out = $repo->reverse(20);
        // 两线快照（calc_version='lines'）：旧整单冲正已跳过，这里补跑按 distribute_json.items 的逐行等比例回冲（幂等）
        try {
            /** @var ProfitRefundReversalRepository $rev */
            $rev = app()->make(ProfitRefundReversalRepository::class);
            if ($rev->enabled()) {
                $out['lines'] = $rev->scan(20, ProfitRefundReversalRepository::SRC_CRON);
            }
        } catch (\Throwable $e) {
            Log::error('[msd:b2b refund] 两线快照回冲失败 err=' . $e->getMessage());
        }
        return $out;
    }

    // =====================================================================
    // 落账复核
    // =====================================================================

    /**
     * 回查退款单/订单/分润终态；未达成 → 抛 apply 类异常（B2bNotice 返回 500 让微信重试）
     * @throws \RuntimeException
     */
    private function verifyApplied(array $allocations, array $fullFlags, string $outRefundNo): void
    {
        foreach ($allocations as $i => $alloc) {
            $order = $alloc['order'];
            $refundSn = count($allocations) > 1
                ? substr($outRefundNo, 0, 29) . '_' . ($i + 1)
                : $outRefundNo;
            $row = Db::name('store_refund_order')->where('refund_order_sn', $refundSn)->find();
            if (!$row || (int)$row['status'] !== self::REFUND_STATUS_SUCCESS) {
                throw new \RuntimeException('[refund_apply_fail] 退款单未达已退款状态 sn=' . $refundSn
                    . ' status=' . ($row ? (int)$row['status'] : 'null'));
            }
            $refundOrderId = (int)$row['refund_order_id'];
            $full = !empty($fullFlags[$refundOrderId]);
            if ($full) {
                $status = (int)Db::name('store_order')->where('order_id', (int)$order['order_id'])->value('status');
                if ($status !== -1) {
                    throw new \RuntimeException('[refund_apply_fail] 全额退款后订单未置已退款 order_id='
                        . (int)$order['order_id'] . ' status=' . $status);
                }
                // 分润快照存在时必须已冲正（status=3）或已生成负项（biz_key=r:订单ID）
                try {
                    $profile = Db::name('meishida_order_profit')
                        ->where('order_id', (int)$order['order_id'])->where('biz_key', 'o:' . (int)$order['order_id'])->find();
                    if ($profile) {
                        $reverseRow = Db::name('meishida_order_profit')
                            ->where('biz_key', 'r:' . (int)$order['order_id'])->find();
                        $reversed = ((int)$profile['status'] === 3) || !empty($reverseRow);
                        if (!$reversed) {
                            throw new \RuntimeException('[refund_apply_fail] 分润快照未冲正 order_id='
                                . (int)$order['order_id'] . ' profit_id=' . (int)$profile['id']
                                . ' status=' . (int)$profile['status']);
                        }
                    }
                } catch (\RuntimeException $e) {
                    throw $e;
                } catch (\Throwable $e) {
                    // 分润表/表结构异常不改变落账结论，记日志（告警由外层兜底）
                    Log::error('[msd:b2b refund] 分润终态复核异常 order_id=' . (int)$order['order_id'] . ' err=' . $e->getMessage());
                }
            }
        }
    }

    // =====================================================================
    // 告警（复用 agent-146 支付告警仓库；表未部署时静默降级）
    // =====================================================================

    /**
     * 退款链路失败告警落表（eb_meishida_pay_alert）
     *
     * TODO(告警落表)：依赖 agent-146 的 DDL backend/install/msd_pay_monitor_20261213.sql
     *   （eb_meishida_pay_alert + _log）。生产未执行 DDL 前 MeishidaPayAlertRepository::ready()=false，
     *   写入自动跳过（只留结构化日志），不影响退款主链路；DDL 执行后同一代码即落表，无需再改。
     */
    public function recordAlert(string $alertType, string $reason, array $notify, string $errmsg, bool $escalate = true): void
    {
        $outTradeNo = (string)($notify['out_trade_no'] ?? '');
        $biz = $this->guessBiz($outTradeNo);
        try {
            if (!class_exists(MeishidaPayAlertRepository::class)) {
                Log::warning('[msd:b2b refund] alert skip(no repository) type=' . $alertType
                    . ' reason=' . $reason . ' sn=' . $outTradeNo . ' msg=' . $errmsg);
                return;
            }
            /** @var MeishidaPayAlertRepository $repo */
            $repo = app()->make(MeishidaPayAlertRepository::class);
            $repo->recordFailure([
                'alert_type' => $alertType,
                'reason' => $reason,
                'out_trade_no' => $outTradeNo,
                'biz_type' => $biz,
                'event' => 'retail_refund_notify',
                'pay_status' => (string)($notify['refund_status'] ?? ''),
                'errmsg' => mb_substr($errmsg, 0, 480, 'UTF-8'),
                'raw' => (string)json_encode($notify, JSON_UNESCAPED_UNICODE),
                'request_ip' => '',
                'escalate' => $escalate,
            ]);
        } catch (\Throwable $e) {
            Log::error('[msd:b2b refund] alert record fail type=' . $alertType . ' reason=' . $reason
                . ' sn=' . $outTradeNo . ' err=' . $e->getMessage());
        }
    }

    /** 单号前缀推断业务类型（与 MeishidaPayAlertRepository::guessBiz 同口径；避免跨类强依赖） */
    private function guessBiz(string $outTradeNo): string
    {
        if ($outTradeNo === '') return 'unknown';
        if (str_starts_with($outTradeNo, 'GB')) return 'groupbuy';
        if (str_starts_with($outTradeNo, 'wxo')) return 'order';
        return 'unknown';
    }

    // =====================================================================
    // 后台 / 售后审核「发起退款」统一入口
    // ---------------------------------------------------------------------
    // 背景（2026-12-13 P0-①）：售后「同意退款」原来只改 eb_meishida_after_sale.status=2，
    // 不生成退款单、不调微信退款，形成「买家看到已同意却收不到钱」的断链。
    // 本入口把原 B2bRefund 控制器里的可信退款流程（金额校验 / 幂等 / 本地先落单 /
    // 调 B2bPayService::refund / 失败告警）下沉到服务层，后台手工退款与售后审核共用，
    // 保证「同一笔订单的所有退款发起」只有一套金额与幂等校验。
    // =====================================================================

    /**
     * 发起 B2b 退款（后台手工 / 售后审核同意共用）
     *
     * @param array $p {
     *   order_id?:int, order_sn?:string,
     *   refund_amount:string 元（最多 2 位小数）,
     *   reason:string 必填 ≤120 字,
     *   refund_reason?:int 微信原因码 0-5（默认 5=其他）,
     *   request_id?:string 幂等键（同一业务单重复提交必须同值）,
     *   admin_id?:int, user_type?:int 1用户 2平台 3商户 4客服,
     *   source?:string admin|aftersale（仅日志/单据备注用途）
     * }
     * @return array{ok:bool,msg:string,data:array}
     */
    public function initiateRefund(array $p): array
    {
        $orderId = (int)($p['order_id'] ?? 0);
        $orderSn = trim((string)($p['order_sn'] ?? ''));
        $amountRaw = trim((string)($p['refund_amount'] ?? ''));
        $reason = trim((string)($p['reason'] ?? ''));
        $reasonCode = (int)($p['refund_reason'] ?? 5);
        $requestId = trim((string)($p['request_id'] ?? ''));
        $adminId = (int)($p['admin_id'] ?? 0);
        $userType = (int)($p['user_type'] ?? 2);
        $source = (string)($p['source'] ?? 'admin');
        if (!in_array($userType, [1, 2, 3, 4], true)) $userType = 2;

        if ($orderId <= 0 && $orderSn === '') {
            return $this->refundFail('缺少订单号（order_id 或 order_sn）');
        }
        if ($reason === '') {
            return $this->refundFail('退款原因必填');
        }
        if (mb_strlen($reason, 'UTF-8') > 120) {
            return $this->refundFail('退款原因不能超过 120 字');
        }
        if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/', $amountRaw)) {
            return $this->refundFail('退款金额格式不正确（单位：元，最多 2 位小数）');
        }
        $amountFen = (int)round(((float)$amountRaw) * 100);
        if ($amountFen < 1) {
            return $this->refundFail('退款金额必须大于 0');
        }
        if ($reasonCode < 0 || $reasonCode > 5) $reasonCode = 5;
        if ($requestId !== '' && mb_strlen($requestId, 'UTF-8') > 64) {
            return $this->refundFail('request_id 不能超过 64 位');
        }

        // ① 订单与可退金额校验
        $order = $orderId > 0
            ? Db::name('store_order')->where('order_id', $orderId)->find()
            : Db::name('store_order')->where('order_sn', $orderSn)->find();
        if (!$order) {
            return $this->refundFail('订单不存在');
        }
        $check = $this->validateOrderForRefund($order, $amountFen);
        if (!$check['ok']) {
            return $this->refundFail($check['msg']);
        }
        $group = $check['group'];
        $outTradeNo = $check['out_trade_no'];
        $outRefundNo = $this->buildOutRefundNo($requestId, (int)$order['order_id'], $amountFen);

        // ② 幂等：同一 out_refund_no 已存在 → 直接返回既有结果（不重复调用微信退款）
        $existing = Db::name('store_refund_order')->where('refund_order_sn', $outRefundNo)->find();
        if ($existing) {
            return $this->existingRefundResult($existing);
        }
        // 无 request_id 时，2 分钟内同订单同金额已有退款单 → 判定重复点击，拒绝（防连点重复退）
        if ($requestId === '') {
            $dup = Db::name('store_refund_order')->where('order_id', (int)$order['order_id'])
                ->where('refund_price', number_format($amountFen / 100, 2, '.', ''))
                ->whereIn('status', [0, 1, 2, 3])
                ->where('is_del', 0)
                ->where('create_time', '>=', date('Y-m-d H:i:s', time() - 120))
                ->find();
            if ($dup) {
                return $this->refundFail('2 分钟内同金额退款已受理（单号 ' . $dup['refund_order_sn'] . '），请勿重复提交');
            }
        }

        // ③ 本地先落退款单（status=0 退款中）+ 商品退款中标记；微信受理后由通知回写终态
        $refundOrderId = 0;
        $markTail = $source === 'aftersale' ? '售后审核同意发起' : '后台发起';
        try {
            Db::transaction(function () use (&$refundOrderId, $order, $outRefundNo, $amountFen, $reason, $adminId, $userType, $markTail) {
                // 行锁订单，避免并发双退（可退金额在锁内复查）
                $locked = Db::name('store_order')->where('order_id', (int)$order['order_id'])->lock(true)->find();
                if (!$locked) {
                    throw new ValidateException('订单不存在');
                }
                $refundedFen = $this->orderRefundedFen((int)$order['order_id']);
                $payFen = (int)round(((float)$locked['pay_price']) * 100);
                if (($refundedFen + $amountFen) > $payFen) {
                    throw new ValidateException('退款金额超过可退金额（已退 ' . number_format($refundedFen / 100, 2)
                        . ' 元，实付 ' . number_format($payFen / 100, 2) . ' 元）');
                }
                $now = date('Y-m-d H:i:s');
                $refundOrderId = (int)Db::name('store_refund_order')->insertGetId([
                    'refund_order_sn' => $outRefundNo,
                    'order_id' => (int)$order['order_id'],
                    'uid' => (int)$order['uid'],
                    'mer_id' => (int)$order['mer_id'],
                    'refund_type' => 1,
                    'refund_message' => mb_strcut($reason, 0, 120, 'UTF-8'),
                    'refund_price' => number_format($amountFen / 100, 2, '.', ''),
                    'refund_num' => 0,
                    'status' => 0,
                    'status_time' => $now,
                    'create_time' => $now,
                    'admin_id' => $adminId,
                    'user_type' => $userType,
                    'mark' => mb_strcut('B2b' . $markTail . '退款（微信受理中）', 0, 200, 'UTF-8'),
                ]);
                // 商品「退款中」标记（与用户申请退款同语义：is_refund=1）
                Db::name('store_order_product')->where('order_id', (int)$order['order_id'])
                    ->where('is_refund', 0)->update(['is_refund' => 1]);
                Db::name('store_refund_status')->insert([
                    'refund_order_id' => $refundOrderId,
                    'change_type' => 'refund_create',
                    'change_message' => 'B2b' . $markTail . '退款申请，退款原因：' . mb_substr($reason, 0, 120),
                    'change_time' => $now,
                ]);
            });
        } catch (\Throwable $e) {
            Log::error('[msd:b2b refund] 本地退款单落库失败 order_id=' . (int)$order['order_id']
                . ' source=' . $source . ' err=' . $e->getMessage());
            return $this->refundFail($e instanceof ValidateException ? $e->getMessage() : '退款单创建失败：' . $e->getMessage());
        }

        // ④ 调微信 B2b 退款（网络调用放事务外，避免长事务锁）
        try {
            $res = app()->make(B2bPayService::class)->refund([
                'out_trade_no' => $outTradeNo,
                'out_refund_no' => $outRefundNo,
                'refund_amount' => $amountFen,
                'refund_from' => 1, // 1 人工客服退款
                'refund_reason' => $reasonCode,
                'description' => mb_strcut($reason, 0, 120, 'UTF-8'),
            ]);
        } catch (\Throwable $e) {
            $this->markRefundFailed($refundOrderId, $outRefundNo, '微信退款接口异常：' . $e->getMessage());
            Log::error('[msd:b2b refund] 微信退款异常 order_id=' . (int)$order['order_id']
                . ' out_refund_no=' . $outRefundNo . ' source=' . $source . ' err=' . $e->getMessage());
            $this->recordAdminAlert($outTradeNo, $outRefundNo, 'refund_api_exception', $e->getMessage());
            return $this->refundFail('微信退款接口异常：' . $e->getMessage(), [
                'refund_order_id' => $refundOrderId,
                'out_refund_no' => $outRefundNo,
                'refund_order_sn' => $outRefundNo,
                'status' => -1,
            ]);
        }
        if (empty($res['ok'])) {
            $errmsg = 'errcode=' . (int)($res['errcode'] ?? -1) . ' errmsg=' . (string)($res['errmsg'] ?? '');
            $hint = (int)($res['errcode'] ?? 0) === 9403201
                ? '（微信侧无此 B2b 支付订单，可能不是 B2b 支付/单号不匹配）'
                : '';
            $this->markRefundFailed($refundOrderId, $outRefundNo, '微信退款失败：' . $errmsg);
            Log::warning('[msd:b2b refund] 微信退款失败 order_id=' . (int)$order['order_id']
                . ' out_refund_no=' . $outRefundNo . ' source=' . $source . ' ' . $errmsg);
            $this->recordAdminAlert($outTradeNo, $outRefundNo, 'refund_api_fail', $errmsg);
            return $this->refundFail('微信退款失败：' . $errmsg . $hint, [
                'refund_order_id' => $refundOrderId,
                'out_refund_no' => $outRefundNo,
                'refund_order_sn' => $outRefundNo,
                'status' => -1,
            ]);
        }

        $refundId = (string)($res['data']['refund_id'] ?? '');
        $now = date('Y-m-d H:i:s');
        Db::name('store_refund_order')->where('refund_order_id', $refundOrderId)->update([
            'mark' => mb_strcut('B2b' . $markTail . '退款已受理，等待微信退款通知回写终态', 0, 200, 'UTF-8'),
            'admin_mark' => mb_strcut('refund_id=' . $refundId . ' accepted_at=' . $now, 0, 255, 'UTF-8'),
        ]);
        Db::name('store_refund_status')->insert([
            'refund_order_id' => $refundOrderId,
            'change_type' => 'refund_accept',
            'change_message' => '微信已受理退款（refund_id=' . $refundId . '），等待退款结果通知',
            'change_time' => $now,
        ]);
        Log::info('[msd:b2b refund] accepted order_id=' . (int)$order['order_id']
            . ' out_refund_no=' . $outRefundNo . ' refund_id=' . $refundId
            . ' amount_fen=' . $amountFen . ' admin_id=' . $adminId . ' source=' . $source);

        return [
            'ok' => true,
            'msg' => '退款申请已受理，微信退款到账后将自动置为已退款',
            'data' => [
                'order_id' => (int)$order['order_id'],
                'order_sn' => (string)$order['order_sn'],
                'out_trade_no' => $outTradeNo,
                'out_refund_no' => $outRefundNo,
                'refund_order_id' => $refundOrderId,
                'refund_id' => $refundId,
                'refund_amount' => number_format($amountFen / 100, 2, '.', ''),
                'status' => 0,
                'status_text' => '退款中',
                'group_order_id' => $group ? (int)$group['group_order_id'] : 0,
            ],
        ];
    }

    /**
     * 退款表单数据（后台二次确认/默认金额用；金额单位元）
     */
    public function formData(array $order): array
    {
        $orderId = (int)$order['order_id'];
        $payFen = (int)round(((float)$order['pay_price']) * 100);
        $refundedFen = $this->orderRefundedFen($orderId);
        $group = null;
        if ((int)$order['group_order_id'] > 0) {
            $group = Db::name('store_group_order')->where('group_order_id', (int)$order['group_order_id'])->find();
        }
        $outTradeNo = $group ? (string)$group['group_order_sn'] : (string)$order['order_sn'];
        $ready = true;
        try {
            /** @var B2bPayService $pay */
            $pay = app()->make(B2bPayService::class);
            $ready = $pay->mchid() !== '' && $pay->appid() !== '';
        } catch (\Throwable $e) {
            $ready = false;
        }
        $blockReason = '';
        if ((int)$order['paid'] !== 1) {
            $blockReason = '订单未支付';
        } elseif ((int)$order['is_del'] === 1) {
            $blockReason = '订单已取消/删除';
        } elseif ((int)$order['status'] === -1) {
            $blockReason = '订单已全额退款';
        } elseif (!in_array((int)$order['pay_type'], self::WECHAT_PAY_TYPES, true)) {
            $blockReason = '非微信系支付订单，不能走 B2b 退款';
        } elseif ($payFen - $refundedFen < 1) {
            $blockReason = '无可退金额';
        }
        return [
            'order_id' => $orderId,
            'order_sn' => (string)$order['order_sn'],
            'group_order_id' => (int)$order['group_order_id'],
            'group_order_sn' => $group ? (string)$group['group_order_sn'] : '',
            'out_trade_no' => $outTradeNo,
            'pay_price' => number_format($payFen / 100, 2, '.', ''),
            'refunded_price' => number_format($refundedFen / 100, 2, '.', ''),
            'refundable_price' => number_format(max(0, $payFen - $refundedFen) / 100, 2, '.', ''),
            'pay_type' => (int)$order['pay_type'],
            'paid' => (int)$order['paid'],
            'status' => (int)$order['status'],
            'is_del' => (int)$order['is_del'],
            'b2b_ready' => $ready,
            'can_refund' => $blockReason === '',
            'block_reason' => $blockReason,
            'refund_amount_unit' => 'yuan',
        ];
    }

    /**
     * 校验订单与退款金额
     * @return array{ok:bool,msg:string,group:?array,out_trade_no:string}
     */
    private function validateOrderForRefund(array $order, int $amountFen): array
    {
        $fail = function (string $msg) {
            return ['ok' => false, 'msg' => $msg, 'group' => null, 'out_trade_no' => ''];
        };
        if ((int)$order['is_del'] === 1) {
            return $fail('订单已取消/删除，不能退款');
        }
        if ((int)$order['paid'] !== 1) {
            return $fail('订单未支付，不能退款');
        }
        if ((int)$order['status'] === -1) {
            return $fail('订单已全额退款');
        }
        if (!in_array((int)$order['pay_type'], self::WECHAT_PAY_TYPES, true)) {
            return $fail('非微信系支付订单，不能走 B2b 退款');
        }
        $group = null;
        if ((int)$order['group_order_id'] > 0) {
            $group = Db::name('store_group_order')->where('group_order_id', (int)$order['group_order_id'])->find();
            if (!$group) {
                return $fail('组单不存在，无法定位微信支付单号');
            }
            if ((int)$group['paid'] !== 1) {
                return $fail('组单未支付，不能退款');
            }
            if ((int)$group['is_del'] === 1) {
                return $fail('组单已取消，不能退款');
            }
        }
        $refundedFen = $this->orderRefundedFen((int)$order['order_id']);
        $payFen = (int)round(((float)$order['pay_price']) * 100);
        if ($payFen - $refundedFen < 1) {
            return $fail('该订单无可退金额（已全额退款）');
        }
        if ($amountFen > ($payFen - $refundedFen)) {
            return $fail('退款金额超过可退金额：可退 ' . number_format(($payFen - $refundedFen) / 100, 2, '.', '') . ' 元');
        }
        // B2b 退款要求 160 天内；本系统按支付时间兜底校验（微信侧仍会再校验）
        $payTime = (string)($order['pay_time'] ?? '');
        if ($payTime !== '' && strtotime($payTime) < time() - 160 * 86400) {
            return $fail('支付已超过 160 天，B2b 退款接口不再受理');
        }
        return [
            'ok' => true,
            'msg' => '',
            'group' => $group,
            'out_trade_no' => $group ? (string)$group['group_order_sn'] : (string)$order['order_sn'],
        ];
    }

    /** 已占用退款金额（状态 0/1/2/3，含处理中；分） */
    public function orderRefundedFen(int $orderId): int
    {
        $sum = (float)Db::name('store_refund_order')->where('order_id', $orderId)
            ->whereIn('status', [0, 1, 2, 3])->where('is_del', 0)->sum('refund_price');
        return (int)round($sum * 100);
    }

    /** out_refund_no 派生（幂等键） */
    private function buildOutRefundNo(string $requestId, int $orderId, int $amountFen): string
    {
        if ($requestId !== '') {
            // request_id → 确定性 23 位单号（同一 request_id 重试不重复退款）
            return 'B2B' . strtoupper(substr(sha1($requestId), 0, 20));
        }
        // 无幂等键：订单+时间戳+随机数（<=32 位）
        return 'B2B' . $orderId . date('YmdHis') . random_int(1000, 9999);
    }

    /** 既有退款单 → 幂等返回 */
    private function existingRefundResult(array $refund): array
    {
        $status = (int)$refund['status'];
        $statusText = self::REFUND_STATUS_TEXT[$status] ?? '未知状态';
        if ($status === -1) {
            return $this->refundFail('该退款单已失败：' . (string)($refund['fail_message'] ?: $refund['mark'])
                . '（单号 ' . $refund['refund_order_sn'] . '）', [
                    'refund_order_id' => (int)$refund['refund_order_id'],
                    'out_refund_no' => (string)$refund['refund_order_sn'],
                    'status' => $status,
                    'status_text' => $statusText,
                ]);
        }
        return [
            'ok' => true,
            'msg' => '退款单已存在（幂等命中）：' . $statusText,
            'data' => [
                'order_id' => (int)$refund['order_id'],
                'refund_order_id' => (int)$refund['refund_order_id'],
                'out_refund_no' => (string)$refund['refund_order_sn'],
                'refund_amount' => (string)$refund['refund_price'],
                'status' => $status,
                'status_text' => $statusText,
            ],
        ];
    }

    /** 微信退款接口失败：本地退款单置 -1 + 失败原因（保留记录供对账/重试） */
    public function markRefundFailed(int $refundOrderId, string $refundSn, string $failMessage): void
    {
        try {
            $now = date('Y-m-d H:i:s');
            Db::name('store_refund_order')->where('refund_order_id', $refundOrderId)->update([
                'status' => -1,
                'status_time' => $now,
                'fail_message' => mb_strcut($failMessage, 0, 200, 'UTF-8'),
                'mark' => mb_strcut('B2b退款失败：' . $failMessage, 0, 200, 'UTF-8'),
            ]);
            Db::name('store_refund_status')->insert([
                'refund_order_id' => $refundOrderId,
                'change_type' => 'refund_fail',
                'change_message' => mb_strcut('B2b退款失败：' . $failMessage, 0, 256, 'UTF-8'),
                'change_time' => $now,
            ]);
        } catch (\Throwable $e) {
            Log::error('[msd:b2b refund] 标记退款失败异常 refund_order_id=' . $refundOrderId
                . ' err=' . $e->getMessage());
        }
        // 售后单联动：退款失败 → refund_status=-1（后台可重试）
        $this->syncAfterSaleRefundStatus($refundSn, -1, $failMessage);
    }

    /** 按退款单号标记失败（退款通知 REFUND_FAIL 分支用） */
    private function markRefundFailedBySn(string $refundSn, string $failMessage): void
    {
        if ($refundSn === '') return;
        try {
            $row = Db::name('store_refund_order')->where('refund_order_sn', $refundSn)->find();
            if (!$row) return;
            if ((int)$row['status'] === self::REFUND_STATUS_SUCCESS) return;
            $this->markRefundFailed((int)$row['refund_order_id'], $refundSn, $failMessage);
        } catch (\Throwable $e) {
            Log::error('[msd:b2b refund] 标记退款失败异常 sn=' . $refundSn . ' err=' . $e->getMessage());
        }
    }

    /**
     * 1.0.285：退款到账通知（站内信；走统一派发 NoticeDispatchService，不新建表）
     *  - 买家：refund.done「退款已原路退回 ¥X」
     *  - 商户：refund.merchant_closed「退款已退回，订单已关闭」/ refund.merchant_partial「部分退款」
     * 触发点：handleRefundNotify 的落账复核（verifyApplied）通过之后 → 钱真的到了才通知。
     * 幂等：事件 dedupe_tpl 以 biz_id=退款单号 为键，微信重复通知不会重复发。
     * 异常一律内吞：通知失败绝不阻断退款落账/应答（否则微信会重试退款通知）。
     */
    private function notifyRefundDone(array $allocations, array $fullFlags, array $createdOrUpdated, string $outRefundNo): void
    {
        if (!$allocations) return;
        foreach ($allocations as $i => $alloc) {
            $order = is_array($alloc['order'] ?? null) ? $alloc['order'] : [];
            if (!$order) continue;
            $fen = (int)($alloc['fen'] ?? 0);
            if ($fen < 1) continue;
            $refundOrderId = (int)($createdOrUpdated[$i] ?? 0);
            $ctx = [
                'order_id' => (int)($order['order_id'] ?? 0),
                'order_sn' => (string)($order['order_sn'] ?? ''),
                'amount' => number_format($fen / 100, 2, '.', ''),
                'uid' => (int)($order['uid'] ?? 0),
                'mer_id' => (int)($order['mer_id'] ?? 0),
                'order_mer_id' => (int)($order['mer_id'] ?? 0),
                'refund_order_id' => $refundOrderId,
                'refund_sn' => $outRefundNo,
            ];
            $biz = ['type' => 'refund', 'id' => $refundOrderId];
            // 买家：退款已原路退回
            try {
                \app\common\services\meishida\NoticeDispatchService::fire('refund.done', $ctx, $biz);
            } catch (\Throwable $e) {
                Log::warning('[msd:b2b refund] notify refund.done fail refund_order_id=' . $refundOrderId . ' err=' . $e->getMessage());
            }
            // 商户：款项已退回买家（全额退款 → 订单已关闭；部分退款 → 订单继续履约）
            $full = !empty($fullFlags[$refundOrderId]);
            try {
                \app\common\services\meishida\NoticeDispatchService::fire(
                    $full ? 'refund.merchant_closed' : 'refund.merchant_partial',
                    $ctx,
                    $biz
                );
            } catch (\Throwable $e) {
                Log::warning('[msd:b2b refund] notify refund merchant fail refund_order_id=' . $refundOrderId . ' err=' . $e->getMessage());
            }
        }
    }

    /**
     * 售后单退款状态联动（按退款单号回写 eb_meishida_after_sale.refund_status）
     *  - 3 已退款 / -1 退款失败；表未做本次 DDL 时静默跳过（不影响退款主链路）
     */
    private function syncAfterSaleRefundStatus(string $refundSn, int $status, string $failMessage = ''): void
    {
        if ($refundSn === '') return;
        try {
            $update = [
                'refund_status' => $status,
                'refund_time' => date('Y-m-d H:i:s'),
            ];
            if ($status === -1) {
                $update['refund_fail_reason'] = mb_substr($failMessage, 0, 250, 'UTF-8');
            }
            $affected = Db::name('meishida_after_sale')
                ->where('refund_order_sn', $refundSn)
                ->where('status', 2)
                ->update($update);
            if ($affected > 0) {
                Log::info('[msd:b2b refund] aftersale refund status sync sn=' . $refundSn
                    . ' refund_status=' . $status);
            }
        } catch (\Throwable $e) {
            Log::warning('[msd:b2b refund] aftersale sync skip sn=' . $refundSn
                . ' err=' . $e->getMessage());
        }
    }

    /** 退款失败结构化返回（不抛异常，调用方决定如何呈现） */
    private function refundFail(string $msg, array $data = []): array
    {
        if ($data) {
            $data['ok'] = false;
            $data['msg'] = $msg;
            return ['ok' => false, 'msg' => $msg, 'data' => $data];
        }
        return ['ok' => false, 'msg' => $msg, 'data' => []];
    }

    /** 后台退款接口失败告警（复用支付告警表；表未部署时静默跳过） */
    private function recordAdminAlert(string $outTradeNo, string $outRefundNo, string $reason, string $errmsg): void
    {
        try {
            $this->recordAlert('notify_refund_fail', $reason, [
                'out_trade_no' => $outTradeNo,
                'refund_status' => 'ADMIN_REFUND_API_FAIL',
                'out_refund_no' => $outRefundNo,
            ], 'B2b退款失败 out_refund_no=' . $outRefundNo . ' ' . $errmsg, false);
        } catch (\Throwable $e) {
            Log::error('[msd:b2b refund] 告警写入失败 ' . $e->getMessage());
        }
    }
}
