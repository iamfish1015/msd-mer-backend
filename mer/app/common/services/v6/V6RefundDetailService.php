<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · GAP-2 · 退款单详情（GET /v6/api/refund/detail?refund_id=）
// +----------------------------------------------------------------------
// | 数据源：复用已上线仓库 app\common\repositories\meishida\AfterSaleRepository::
// |         platformDetail()（与 /sys/meishida/after-sale/detail/:id 同源，不重写业务）
// |   eb_meishida_after_sale（工单主表）+ eb_store_order（订单摘要）
// |   + eb_store_refund_order（本地退款单进度）
// | 口径：
// |   1) status / refund_status / type 文案与 /v6/api/refund/list 同一码表（同源常量）。
// |   2) 金额两位小数字符串；缺数据 null + degraded（禁 0 兜底）。
// |   3) PII：platformDetail 返回的 buyer_name / buyer_phone 是**原文**（内部接口），
// |      本层统一脱敏：姓名只留姓、手机号 138****1234；凭证图 URL 原样返回。
// |   4) 处理记录 = 申请 / 审核 / 退款执行 三个真实节点（时间来自工单与退款单，不编造）。
// | 只读：只有 SELECT（复用仓库读方法），不写库、不写审计。
// +----------------------------------------------------------------------

namespace app\common\services\v6;

use app\common\repositories\meishida\AfterSaleRepository;
use think\exception\ValidateException;

class V6RefundDetailService
{
    /** 售后工单状态（与 V6RefundService::STATUS_TEXT 同源） */
    private function statusText(int $status): array
    {
        $map = V6RefundService::STATUS_TEXT;
        if (isset($map[$status])) {
            return [$map[$status], null];
        }
        return [null, 'refund.status.unknown'];
    }

    /**
     * @param int $afterSaleId eb_meishida_after_sale.id
     * @return array{found:bool,data:?array,degraded:array}
     */
    public function detail(int $afterSaleId): array
    {
        if ($afterSaleId <= 0) {
            return ['found' => false, 'data' => null, 'degraded' => []];
        }

        /** @var AfterSaleRepository $repo */
        $repo = app()->make(AfterSaleRepository::class);
        try {
            $row = $repo->platformDetail($afterSaleId);
        } catch (ValidateException $e) {
            return ['found' => false, 'data' => null, 'degraded' => []];
        } catch (\Throwable $e) {
            return ['found' => false, 'data' => null, 'degraded' => ['refund.detail.source.unavailable']];
        }
        if (!is_array($row) || !$row) {
            return ['found' => false, 'data' => null, 'degraded' => []];
        }

        $degraded = [];
        $status = (int)($row['status'] ?? 0);
        [$statusText, $statusDeg] = $this->statusText($status);
        if ($statusDeg !== null) {
            $degraded[] = $statusDeg;
        }

        $refundStatus = (int)($row['refund_status'] ?? 0);
        $refundStatusText = V6RefundService::REFUND_STATUS_TEXT[$refundStatus] ?? null;
        if ($refundStatusText === null) {
            $degraded[] = 'refund.refund_status.unknown';
        }

        $type = (int)($row['type'] ?? 0);
        $typeText = V6RefundService::TYPE_TEXT[$type] ?? null;
        if ($typeText === null) {
            $degraded[] = 'refund.type.unknown';
        }

        $afterSaleId = (int)($row['id'] ?? $afterSaleId);
        $refundOrderSn = trim((string)($row['refund_order_sn'] ?? ''));
        $ticketSn = $refundOrderSn !== '' ? $refundOrderSn : ('AS' . str_pad((string)$afterSaleId, 8, '0', STR_PAD_LEFT));
        $amount = V6Support::moneyOrNull($row['amount'] ?? null);
        $approved = V6Support::moneyOrNull($row['approved_amount'] ?? null);
        $images = V6Support::images($row['images'] ?? null);

        $order = [
            'order_id' => (int)($row['order_id'] ?? 0),
            'order_sn' => trim((string)($row['order_sn'] ?? '')) ?: null,
            'order_status' => isset($row['order_status']) ? (int)$row['order_status'] : null,
            'order_status_text' => isset($row['order_status'])
                ? (V6OrderService::STATUS_TEXT[(int)$row['order_status']] ?? null)
                : null,
            'order_pay_price' => V6Support::moneyOrNull($row['order_pay_price'] ?? null),
            'order_pay_type' => (int)($row['order_pay_type'] ?? 0),
            'order_num' => (int)($row['order_num'] ?? 0),
        ];
        if ($order['order_sn'] === null) {
            $degraded[] = 'refund.order.missing';
        }

        $refundOrder = null;
        if (!empty($row['refund_order']) && is_array($row['refund_order'])) {
            $ro = $row['refund_order'];
            $refundOrder = [
                'refund_order_id' => (int)($ro['refund_order_id'] ?? 0),
                'refund_order_sn' => (string)($ro['refund_order_sn'] ?? '') ?: null,
                'refund_price' => V6Support::moneyOrNull($ro['refund_price'] ?? null),
                'status' => (int)($ro['status'] ?? 0),
                'status_text' => (string)($ro['status_text'] ?? '') ?: null,
                'fail_message' => V6Pii::text($ro['fail_message'] ?? '', 200),
                'create_time' => (string)($ro['create_time'] ?? '') ?: null,
                'status_time' => (string)($ro['status_time'] ?? '') ?: null,
            ];
        } else {
            $degraded[] = 'refund.refund_order.missing';
        }

        // W2-3：退款登记凭证（线下/人工退款的一手证据；没有登记 → null，不编造）
        $register = null;
        $autoRefund = null;
        try {
            /** @var V6RefundRegisterService $regSvc */
            $regSvc = app()->make(V6RefundRegisterService::class);
            $register = $regSvc->latestForDetail($afterSaleId);
            /* 2026-12-19：自动退款（微信原路）判定 —— 与 register/confirm 同一判定源，避免页面与接口口径打架 */
            $autoRefund = $regSvc->autoRefundInfo($afterSaleId);
        } catch (\Throwable $e) {
            $degraded[] = 'refund.register.source.unavailable';
        }
        $registerPending = $register !== null && (int)($register['state'] ?? 0) === V6RefundRegisterService::STATE_REGISTERED;
        $canRegister = $status === AfterSaleRepository::ST_AGREE
            && in_array($refundStatus, [AfterSaleRepository::REFUND_NONE, AfterSaleRepository::REFUND_FAIL], true)
            && $autoRefund === null;
        /* 没有登记单只在「确实该人工登记」时才算缺失；自动退款的单本来就不需要登记，不报 degraded */
        if ($register === null && $canRegister) {
            $degraded[] = 'refund.register.missing';
        }

        $records = $this->records($row, $statusText, $refundStatusText, $refundOrder, $register);

        $data = [
            'after_sale_id' => $afterSaleId,
            'refund_id' => $afterSaleId,
            'ticket_sn' => $ticketSn,
            'refund_order_id' => (int)($row['refund_order_id'] ?? 0),
            'refund_order_sn' => $refundOrderSn !== '' ? $refundOrderSn : null,
            'mer_id' => (int)($row['mer_id'] ?? 0),
            'buyer_name' => V6Pii::name($row['buyer_name'] ?? ''),
            'buyer_phone' => V6Pii::phone($row['buyer_phone'] ?? ''),
            'type' => $type,
            'type_text' => $typeText,
            'qty' => (int)($row['qty'] ?? 0),
            'amount' => $amount,
            'approved_amount' => $approved,
            'reason' => trim((string)($row['reason'] ?? '')) ?: null,
            'merchant_reply' => V6Pii::text($row['merchant_reply'] ?? '', 200),
            'images' => $images,
            'image_count' => count($images),
            'status' => $status,
            'status_text' => $statusText,
            'refund_status' => $refundStatus,
            'refund_status_text' => $refundStatusText,
            'refund_fail_reason' => V6Pii::text($row['refund_fail_reason'] ?? '', 200),
            'refund_attempts' => (int)($row['refund_attempts'] ?? 0),
            'refund_time' => (string)($row['refund_time_text'] ?? '') ?: null,
            'create_time' => (string)($row['create_time_text'] ?? '') ?: null,
            'audit_time' => (string)($row['audit_time_text'] ?? '') ?: null,
            'can_decide' => $status === AfterSaleRepository::ST_WAIT,
            'can_retry' => (bool)($row['can_retry'] ?? false),
            'order' => $order,
            'refund_order' => $refundOrder,
            'register' => $register,
            /* 自动退款语义（前端据此显示「已通过微信原路退回，无需登记」，不渲染确认按钮） */
            'auto_refund' => $autoRefund,
            'auto_refunded' => $autoRefund !== null ? 1 : 0,
            'auto_refund_state' => $autoRefund['auto_refund_state'] ?? null,
            'auto_refund_text' => $autoRefund['next_action_text'] ?? null,
            'no_need_register' => $autoRefund !== null ? 1 : 0,
            'register_pending' => $registerPending ? 1 : 0,
            'can_register' => $canRegister ? 1 : 0,
            /* 只有「真有 state=1 待确认登记单」才能确认到账（原来只看 refund_status=1，会把微信自动退款单也放进来 → 点了 404） */
            'can_confirm_register' => ($status === AfterSaleRepository::ST_AGREE
                && $refundStatus === AfterSaleRepository::REFUND_PROCESSING
                && $registerPending) ? 1 : 0,
            'records' => $records,
            'pii_masked' => 1,
            'degraded' => array_values(array_unique($degraded)),
        ];

        return ['found' => true, 'data' => $data, 'degraded' => array_values(array_unique($degraded))];
    }

    /**
     * 处理记录（真实节点，不编造）：
     *   申请（create_time）→ 审核（audit_time + 结论）→ 退款执行（refund_time / 退款单状态）
     *
     * @return array<int,array{node:string,node_text:string,at:?string,text:?string}>
     */
    private function records(array $row, ?string $statusText, ?string $refundStatusText, ?array $refundOrder, ?array $register = null): array
    {
        $records = [];
        $createText = (string)($row['create_time_text'] ?? '');
        if ($createText !== '') {
            $records[] = [
                'node' => 'apply',
                'node_text' => '提交申请',
                'at' => $createText,
                'text' => '买家提交售后申请（' . ($statusText ?? '状态未知') . '）',
            ];
        }
        $auditText = (string)($row['audit_time_text'] ?? '');
        if ($auditText !== '') {
            $reply = trim((string)($row['merchant_reply'] ?? ''));
            $records[] = [
                'node' => 'audit',
                'node_text' => '平台审核',
                'at' => $auditText,
                'text' => '审核结论：' . ($statusText ?? '状态未知')
                    . ($reply !== '' ? '；备注：' . V6Pii::text($reply, 100) : ''),
            ];
        }
        // W2-3：退款登记节点（线下/人工打款：渠道 + 流水号 + 实退金额 + 凭证）
        if ($register !== null) {
            $text = '退款登记：' . (string)($register['channel_text'] ?? $register['channel'] ?? '渠道未知')
                . '，流水号 ' . (string)($register['trade_no'] ?? '')
                . '，实退 ¥' . (string)($register['real_amount'] ?? '')
                . '；凭证 ' . (int)($register['voucher_count'] ?? 0) . ' 张'
                . '（' . (string)($register['state_text'] ?? '') . '）';
            $records[] = [
                'node' => 'register',
                'node_text' => '退款登记',
                'at' => (string)($register['register_at'] ?? null),
                'text' => $text,
            ];
        }

        $refundText = (string)($row['refund_time_text'] ?? '');
        if ($refundText !== '' || $refundOrder !== null) {
            $text = '退款执行：' . ($refundStatusText ?? '状态未知');
            if ($refundOrder !== null) {
                if (!empty($refundOrder['refund_order_sn'])) {
                    $text .= '；退款单 ' . $refundOrder['refund_order_sn'];
                }
                if (!empty($refundOrder['status_text'])) {
                    $text .= '（' . $refundOrder['status_text'] . '）';
                }
                if (!empty($refundOrder['fail_message'])) {
                    $text .= '；失败原因：' . $refundOrder['fail_message'];
                }
            }
            $records[] = [
                'node' => 'refund',
                'node_text' => '退款执行',
                'at' => $refundText !== '' ? $refundText : (string)($refundOrder['status_time'] ?? null),
                'text' => $text,
            ];
        }
        return $records;
    }
}
