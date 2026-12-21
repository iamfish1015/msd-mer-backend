<?php
// +----------------------------------------------------------------------
// | 每食达 · B2b 支付/退款消息推送回调
// +----------------------------------------------------------------------
// | 路由：ANY /api/notice/pay/b2b（route/api/notLogin.php）
// | 来源：小程序【消息推送】配置（开发-开发管理-消息推送），不是微信支付 v3 商户回调；
// |      验签/解密规则见官方 https://developers.weixin.qq.com/miniprogram/dev/framework/server-ability/message-push.html
// |      - GET  ：配置 URL 时验签并原样返回 echostr
// |      - POST ：安全模式验 msg_signature + AES 解密；明文模式验 signature
// |  - Event=retail_pay_notify / pay_status=ORDER_PAY_SUCC → 复用现有事件
// |      event('pay_success_'.$attach, ...)（attach=order/groupbuy/...）
// |  - Event=retail_refund_notify → B2bRefundService 落本地退款单/订单退款状态/分润冲销
// |      （幂等键 refund_order_sn=out_refund_no；REFUND_SUCC 落库，REFUND_FAIL/未知单告警后应答 success）
// |  幂等：订单置已支付由现有监听器（GroupBuyRepository::markPaid / StoreOrderRepository::paySuccess）
// |        基于「状态条件更新」保证；本控制器不直接改库。
// |  应答：成功回复 success（官方推荐）；业务处理异常返回非 200 让微信按策略重试，避免丢单。
// |  告警（2026-12-13 支付监控批）：验签/解析/处理/落账任一失败 → 落 eb_meishida_pay_alert(+_log)
// |        + 结构化 error 日志；同一 out_trade_no 连续失败≥3 次 → 待人工补单；后续成功自动闭环。
// |        处理完成后必须复核本地订单已置已支付，避免「钱收了、单没付」静默发生。
// +----------------------------------------------------------------------

namespace app\controller\api;

use app\common\repositories\meishida\MeishidaPayAlertRepository;
use app\common\services\pay\B2bPayService;
use app\common\services\pay\B2bRefundService;
use app\common\services\pay\MeishidaPayRecoveryService;
use crmeb\basic\BaseController;
use think\facade\Log;

class B2bNotice extends BaseController
{
    /** 落账类异常标记（写库失败/订单缺失/已取消后支付）→ notify_apply_fail */
    private const APPLY_REASONS = ['apply_fail', 'order_missing', 'paid_after_cancel'];

    /** 退款落账类异常标记 → notify_refund_apply_fail（退款通知已到但本地未落账） */
    private const REFUND_APPLY_REASONS = [
        'refund_apply_fail', 'refund_order_missing', 'refund_amount_mismatch', 'refund_order_mismatch',
    ];

    /**
     * 小程序消息推送入口（支付通知 + 退款通知共用同一 URL）
     */
    public function notify(
        B2bPayService $service,
        B2bRefundService $refundService,
        MeishidaPayAlertRepository $alertRepo,
        MeishidaPayRecoveryService $recovery
    )
    {
        if ($this->request->isGet()) {
            return $this->verifyUrl($service);
        }
        $rawBody = (string)$this->request->getContent();
        $query = $this->request->get();
        $ip = (string)$this->request->ip();
        Log::info('[msd:b2b notify] raw=' . mb_substr($rawBody, 0, 1500) . ' query=' . json_encode($query, JSON_UNESCAPED_UNICODE));

        try {
            $notify = $service->decodeNotify($rawBody, $query);
        } catch (\Throwable $e) {
            // 验签/解密失败：非 200 让微信重试；落告警（无单号，按类型+小时聚合，不升级待补单）
            $alertRepo->recordFailure([
                'alert_type' => 'notify_verify_fail',
                'reason' => $this->classifyDecodeReason($e->getMessage()),
                'errmsg' => $e->getMessage(),
                'raw' => $rawBody,
                'request_ip' => $ip,
                'escalate' => false,
            ]);
            Log::warning('[msd:b2b notify] verify fail: ' . $e->getMessage());
            return response('', 403);
        }

        $event = (string)($notify['Event'] ?? '');
        $orderSn = (string)($notify['out_trade_no'] ?? '');
        try {
            if ($event === 'retail_pay_notify') {
                $this->handlePayNotify($notify, $service, $alertRepo, $recovery);
            } elseif ($event === 'retail_refund_notify') {
                // 二期（2026-12-13）：退款通知落本地退款单 + 订单退款状态 + 分润冲销（幂等）
                $result = $refundService->handleRefundNotify($notify);
                Log::info('[msd:b2b refund notify] handled=' . json_encode($result, JSON_UNESCAPED_UNICODE)
                    . ' raw=' . mb_substr(json_encode($notify, JSON_UNESCAPED_UNICODE), 0, 800));
            } else {
                // 消息推送 URL 是全小程序共用的，其它事件（订阅消息、客服等）也可能到达：忽略并应答成功
                Log::info('[msd:b2b notify] ignore event=' . $event);
            }
        } catch (\Throwable $e) {
            // 字段校验/分发异常/落账失败：落告警并返回非 200 让微信按策略重试
            $meta = $this->classifyHandleReason($e->getMessage());
            $alertRepo->recordFailure([
                'alert_type' => $meta['type'],
                'reason' => $meta['reason'],
                'out_trade_no' => $orderSn,
                'event' => $event,
                'pay_status' => (string)($notify['pay_status'] ?? $notify['refund_status'] ?? ''),
                'errmsg' => $e->getMessage(),
                'raw' => $rawBody,
                'request_ip' => $ip,
            ]);
            Log::error('[msd:b2b notify] handle fail event=' . $event . ' sn=' . $orderSn . ' err=' . $e->getMessage());
            return response('', 500);
        }

        // 官方推荐应答 success（空串亦可）；明文应答，不加密
        return response('success');
    }

    /** URL 配置验证：验签通过后原样返回 echostr */
    private function verifyUrl(B2bPayService $service)
    {
        $query = $this->request->get();
        if (!$service->verifyUrl($query)) {
            Log::warning('[msd:b2b notify] url verify fail query=' . json_encode($query, JSON_UNESCAPED_UNICODE));
            return response('', 403);
        }
        return response((string)($query['echostr'] ?? ''));
    }

    /**
     * 支付结果通知处理
     * @param array $notify 解密后的消息推送体
     */
    private function handlePayNotify(
        array $notify,
        B2bPayService $service,
        MeishidaPayAlertRepository $alertRepo,
        MeishidaPayRecoveryService $recovery
    ): void
    {
        $payStatus = (string)($notify['pay_status'] ?? '');
        $orderSn = (string)($notify['out_trade_no'] ?? '');
        $attach = (string)($notify['attach'] ?? '');
        $mchid = (string)($notify['mchid'] ?? '');
        $appid = (string)($notify['appid'] ?? '');

        // 防伪造/防串号：商户号、小程序 AppID 必须与配置一致
        if ($mchid !== '' && $mchid !== $service->mchid()) {
            throw new \RuntimeException('[mchid_mismatch] mchid mismatch: ' . $mchid);
        }
        if ($appid !== '' && $service->appid() !== '' && $appid !== $service->appid()) {
            throw new \RuntimeException('[appid_mismatch] appid mismatch: ' . $appid);
        }
        if ($orderSn === '') {
            throw new \RuntimeException('[order_sn_missing] out_trade_no empty');
        }
        if ($payStatus === 'ORDER_CLOSE') {
            Log::info('[msd:b2b notify] order closed sn=' . $orderSn);
            return;
        }
        if ($payStatus !== 'ORDER_PAY_SUCC') {
            Log::info('[msd:b2b notify] pay_status=' . $payStatus . ' sn=' . $orderSn . ' ignored');
            return;
        }
        if ($attach === '' || !preg_match('/^[a-z0-9_]{1,32}$/', $attach)) {
            // 兜底：attach 仅支付完成才原样返回；正常链路后端一定传了 attach。
            // 若极端情况缺失，按单号前缀推断业务类型（团购单 GB 前缀 / 商城单 wxo 前缀），避免钱到账订单不置已支付。
            if (str_starts_with($orderSn, 'GB')) {
                $attach = 'groupbuy';
            } elseif (str_starts_with($orderSn, 'wxo')) {
                $attach = 'order';
            }
            Log::warning('[msd:b2b notify] attach missing/invalid, fallback attach=' . $attach . ' sn=' . $orderSn);
            if (!preg_match('/^[a-z0-9_]{1,32}$/', $attach)) {
                throw new \RuntimeException('[attach_invalid] attach invalid and cannot infer: ' . $orderSn);
            }
        }

        // 兼容现有监听器字段：OrderPaySuccessListen 读 data.transaction_id；
        // GroupBuyRepository::markPaid 读 data.transaction_id。B2b 通知字段为 wxpay_transaction_id。
        $data = $notify;
        $data['transaction_id'] = (string)($notify['wxpay_transaction_id'] ?? '');
        $data['pay_channel'] = 'b2b';
        if (isset($data['amount']['order_amount'])) {
            $data['total_fee'] = (int)$data['amount']['order_amount'];
        }

        Log::info('[msd:b2b notify] pay success dispatch attach=' . $attach . ' sn=' . $orderSn
            . ' order_id=' . (string)($notify['order_id'] ?? '') . ' amount=' . json_encode($notify['amount'] ?? []));

        event('pay_success_' . $attach, [
            'order_sn' => $orderSn,
            'data' => $data,
            'is_combine' => 0,
        ]);

        // 落账复核（关键风控）：事件监听内部可能吞异常，必须回查本地订单是否已置已支付。
        // 未落账 → 抛 apply 类异常，由外层 catch 记告警 + 返回 500 让微信重试，避免静默丢单。
        $verify = $recovery->verifyLocalPaid($orderSn);
        if ($verify['found'] && $verify['paid'] && !$verify['cancelled']) {
            $alertRepo->markRecovered($orderSn);
            Log::info('[msd:b2b notify] verified paid sn=' . $orderSn . ' biz=' . $verify['biz']);
            return;
        }
        if ($verify['found'] && $verify['paid'] && $verify['cancelled']) {
            throw new \RuntimeException('[paid_after_cancel] 微信已支付但本地订单已取消，需人工退款/补单：' . $orderSn);
        }
        if (!$verify['found']) {
            throw new \RuntimeException('[order_missing] 本地订单不存在：' . $orderSn);
        }
        throw new \RuntimeException('[apply_fail] 支付通知已到达但本地未置已支付：' . $orderSn);
    }

    /** 验签/解密失败原因码归类（看板按原因分类用） */
    private function classifyDecodeReason(string $msg): string
    {
        if (str_contains($msg, 'msg_signature')) return 'msg_signature_fail';
        if (str_contains($msg, 'signature')) return 'signature_fail';
        if (str_contains($msg, 'EncodingAESKey') || str_contains($msg, '解密') || str_contains($msg, 'Encrypt')) {
            return 'aes_decrypt_fail';
        }
        if (str_contains($msg, 'appid')) return 'appid_tail_mismatch';
        if (str_contains($msg, 'Token')) return 'token_missing';
        if (str_contains($msg, 'JSON') || str_contains($msg, 'XML')) return 'json_invalid';
        return 'unknown';
    }

    /**
     * 处理异常归类：抛错点用 '[reason_code] 描述' 标记原因，这里映射为看板分类
     * @return array{type:string,reason:string}
     */
    private function classifyHandleReason(string $msg): array
    {
        $msg = trim($msg);
        if (preg_match('/^\[([a-z_]+)\]/', $msg, $m)) {
            $reason = $m[1];
            if (in_array($reason, self::REFUND_APPLY_REASONS, true)) {
                return ['type' => 'notify_refund_apply_fail', 'reason' => $reason];
            }
            if (str_starts_with($reason, 'refund_')) {
                return ['type' => 'notify_refund_fail', 'reason' => $reason];
            }
            return [
                'type' => in_array($reason, self::APPLY_REASONS, true) ? 'notify_apply_fail' : 'notify_handle_fail',
                'reason' => $reason,
            ];
        }
        return ['type' => 'notify_handle_fail', 'reason' => 'handler_exception'];
    }
}
