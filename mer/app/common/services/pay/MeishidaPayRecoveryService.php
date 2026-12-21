<?php
// +----------------------------------------------------------------------
// | 每食达：支付补单回放 / 微信支付状态复核服务
// +----------------------------------------------------------------------
// | 用途（3 个真实调用点）：
// |  1) msd:order-auto-cancel：超时取消前二次查单，若微信已支付 → 不取消 + 补单
// |  2) 后台支付监控看板「重查补单」按钮（/sys/meishida/pay-monitor/requery/:id）
// |  3) B2bNotice：回调分发后本地落账复核（apply_fail / paid_after_cancel 判定）
// |
// | 安全：只读查询微信侧状态 + 复用既有 pay_success_* 事件做幂等补单；
// |       不直接改订单表、不碰资金；查询失败一律 fail-safe（不取消、报告警）。
// +----------------------------------------------------------------------

namespace app\common\services\pay;

use app\common\repositories\meishida\MeishidaPayAlertRepository;
use crmeb\services\wechat\Payment;
use think\facade\Db;
use think\facade\Log;

class MeishidaPayRecoveryService
{
    /** B2b getorder 订单不存在错误码 */
    const B2B_ERR_ORDER_NOT_EXIST = 9403201;

    /** 微信系支付方式下标（StoreOrderRepository::PAY_TYPE：1=weixin 2=routine 3=h5 6=weixinQr 8=weixinBarCode） */
    const WECHAT_PAY_TYPES = [1, 2, 3, 6, 8];

    // =====================================================================
    // 本地状态复核
    // =====================================================================

    /**
     * 复核本地订单支付状态（同时识别商城组单与社区团购团订单）
     * @return array{found:bool,biz:string,paid:bool,cancelled:bool,raw:array}
     */
    public function verifyLocalPaid(string $outTradeNo): array
    {
        $outTradeNo = trim($outTradeNo);
        $out = ['found' => false, 'biz' => 'unknown', 'paid' => false, 'cancelled' => false, 'raw' => []];
        if ($outTradeNo === '') {
            return $out;
        }
        try {
            $g = Db::name('store_group_order')->where('group_order_sn', $outTradeNo)
                ->field('group_order_id,group_order_sn,uid,paid,is_del,pay_type,pay_time')
                ->find();
            if ($g) {
                return [
                    'found' => true,
                    'biz' => 'order',
                    'paid' => (int)$g['paid'] === 1,
                    'cancelled' => (int)$g['is_del'] === 1,
                    'raw' => $g,
                ];
            }
        } catch (\Throwable $e) {
            Log::warning('[msd:pay-recovery] verify store_group_order fail sn=' . $outTradeNo . ' ' . $e->getMessage());
        }
        try {
            $o = Db::name('meishida_group_order')->where('order_sn', $outTradeNo)
                ->field('order_id,order_sn,uid,status,is_del,pay_time')
                ->find();
            if ($o) {
                $status = (int)$o['status'];
                return [
                    'found' => true,
                    'biz' => 'groupbuy',
                    'paid' => in_array($status, [1, 4], true), // 1已支付 4已提货
                    'cancelled' => (int)$o['is_del'] === 1 || $status === 3, // 3已取消
                    'raw' => $o,
                ];
            }
        } catch (\Throwable $e) {
            // 社区团购表未部署时忽略
        }
        return $out;
    }

    // =====================================================================
    // 微信侧状态查询（B2b getorder / V3 orderquery，均只读；查询失败一律 fail-safe）
    // =====================================================================

    /** B2b 查询能力是否具备（mchid + appkey 已配置即可查询，不强依赖 switch） */
    private function b2bQueryReady(): bool
    {
        try {
            $cfg = systemConfigNoCache(['pay_b2b_mchid', 'pay_b2b_appkey']);
            return trim((string)($cfg['pay_b2b_mchid'] ?? '')) !== ''
                && trim((string)($cfg['pay_b2b_appkey'] ?? '')) !== '';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 统一空状态结构 */
    private function emptyState(string $errmsg = ''): array
    {
        return [
            'state' => 'error',
            'source' => 'none',
            'pay_status' => '',
            'data' => [],
            'errcode' => 0,
            'err_code' => '',
            'errmsg' => $errmsg,
        ];
    }

    /** B2b pay_status → 统一状态 */
    private function mapB2bStatus(string $bizStatus): string
    {
        if (in_array($bizStatus, ['ORDER_PAY_SUCC', 'ORDER_REFUND_PROCESSING', 'ORDER_REFUND'], true)) {
            return 'paid';
        }
        if ($bizStatus === 'ORDER_CLOSE') {
            return 'close';
        }
        return 'unpaid'; // ORDER_INIT / ORDER_PRE_PAY
    }

    /**
     * B2b getorder 查单（渠道判定为 b2b 的订单专用）
     * 9403201 数据不存在 = B2b 侧无此单 → not_found：
     *   B2b 时代的自营单只能经 B2b 收款，无单即未支付（可安全取消）。
     * 其他错误码/网络异常 → error（fail-safe 不取消）。
     * @return array{state:string,source:string,pay_status:string,data:array,errcode:int,err_code:string,errmsg:string}
     */
    public function paidStateB2b(string $outTradeNo): array
    {
        $out = $this->emptyState();
        $outTradeNo = trim($outTradeNo);
        if ($outTradeNo === '') {
            $out['errmsg'] = '单号为空';
            return $out;
        }
        $out['source'] = 'b2b';
        if (!$this->b2bQueryReady()) {
            $out['errmsg'] = 'B2b 查询配置缺失（mchid/appkey）';
            return $out;
        }
        try {
            $res = app()->make(B2bPayService::class)->queryOrder($outTradeNo);
        } catch (\Throwable $e) {
            $out['errmsg'] = $e->getMessage();
            return $out; // fail-safe
        }
        $data = is_array($res['data'] ?? null) ? $res['data'] : [];
        $bizStatus = (string)($data['pay_status'] ?? '');
        $out['errcode'] = (int)($res['errcode'] ?? 0);
        if (!empty($res['ok']) && $bizStatus !== '') {
            $out['pay_status'] = $bizStatus;
            $out['data'] = $data;
            $out['state'] = $this->mapB2bStatus($bizStatus);
            return $out;
        }
        if ($out['errcode'] === self::B2B_ERR_ORDER_NOT_EXIST) {
            $out['state'] = 'not_found';
            $out['errmsg'] = (string)($res['errmsg'] ?? 'B2b 数据不存在');
            return $out;
        }
        $out['errmsg'] = (string)($res['errmsg'] ?? 'B2b 查询失败');
        return $out; // fail-safe
    }

    /**
     * V3 orderquery 查单（渠道判定为 jsapi/未知的订单使用）
     * 显式识别 ORDERNOTEXIST：微信侧无此单 = 未支付（可安全取消）；
     * 其他错误码（如 SYSTEMERROR）视为查询失败 → fail-safe 不取消。
     * @return array{state:string,source:string,pay_status:string,data:array,errcode:int,err_code:string,errmsg:string}
     */
    public function paidStateV3(string $outTradeNo): array
    {
        $out = $this->emptyState();
        $out['source'] = 'v3';
        $outTradeNo = trim($outTradeNo);
        if ($outTradeNo === '') {
            $out['errmsg'] = '单号为空';
            return $out;
        }
        try {
            $v3 = $this->v3QueryOrder($outTradeNo);
        } catch (\Throwable $e) {
            $out['errmsg'] = $e->getMessage();
            return $out; // fail-safe
        }
        // V3 支付（生产小程序）返回微信 V3 接口结构；非 V3 模式回退 V2 结构分类
        $c = self::isV3ApiResult($v3) ? self::classifyV3ApiResult($v3) : self::classifyV3Result($v3);
        $out['state'] = $c['state'];
        $out['data'] = $c['pay_info'];
        $out['err_code'] = $c['err_code'];
        $out['errmsg'] = $c['errmsg'];
        return $out;
    }

    /**
     * 判断查单返回是否为微信 V3 接口结构（含 trade_state 或 V3 错误码 code）
     */
    public static function isV3ApiResult(array $v3): bool
    {
        return array_key_exists('trade_state', $v3) || array_key_exists('code', $v3);
    }

    /**
     * 纯函数：微信 V3 查单返回 → 统一状态（可独立单测，无 IO）
     *
     * V3 成功：{"trade_state":"SUCCESS|NOTPAY|CLOSED|REVOKED|PAYERROR|USERPAYING", ...}
     * V3 失败：{"code":"ORDER_NOT_EXIST|...","message":"..."}
     * 口径：
     *   - SUCCESS → paid
     *   - NOTPAY/CLOSED/REVOKED/PAYERROR → unpaid（确定未支付，可安全关单）
     *   - USERPAYING → error（用户支付中，fail-safe 下轮再查）
     *   - ORDER_NOT_EXIST → not_found（微信侧无此单=未支付，可安全关单）
     *   - 其他 → error（fail-safe 不取消）
     *
     * @param array $v3 微信 V3 查单返回
     * @return array{state:string,pay_info:array,err_code:string,errmsg:string}
     */
    public static function classifyV3ApiResult(array $v3): array
    {
        $payInfo = $v3;
        $code = strtoupper((string)($v3['code'] ?? ''));
        $msg = (string)($v3['message'] ?? ($v3['errmsg'] ?? ''));
        $tradeState = strtoupper((string)($v3['trade_state'] ?? ''));
        if ($tradeState === 'SUCCESS') {
            return ['state' => 'paid', 'pay_info' => $payInfo, 'err_code' => $code, 'errmsg' => ''];
        }
        if (in_array($code, ['ORDER_NOT_EXIST', 'ORDERNOTEXIST'], true)) {
            return ['state' => 'not_found', 'pay_info' => $payInfo, 'err_code' => $code,
                'errmsg' => $msg !== '' ? $msg : '微信侧无此单'];
        }
        if (in_array($tradeState, ['NOTPAY', 'CLOSED', 'REVOKED', 'PAYERROR'], true)) {
            return ['state' => 'unpaid', 'pay_info' => $payInfo, 'err_code' => $code,
                'errmsg' => $msg !== '' ? $msg : ('trade_state=' . $tradeState)];
        }
        if ($tradeState === 'USERPAYING') {
            return ['state' => 'error', 'pay_info' => $payInfo, 'err_code' => $code,
                'errmsg' => '用户支付中（USERPAYING），下轮再查'];
        }
        return ['state' => 'error', 'pay_info' => $payInfo, 'err_code' => $code,
            'errmsg' => $msg !== '' ? $msg : ($tradeState !== '' ? '未知 trade_state=' . $tradeState : 'V3 查单失败')];
    }

    /**
     * 纯函数：V3 queryOrder 返回 → 统一状态（可独立单测，无 IO）
     *
     * CRMEB Payment::queryOrder 只在 return_code!=SUCCESS 时抛异常；
     * result_code=FAIL 时 paid=0 且 payInfo.err_code 为具体原因（如 ORDERNOTEXIST / SYSTEMERROR）。
     *
     * @param array $v3 Payment::queryOrder 返回（paid/out_trade_no/payInfo）
     * @return array{state:string,pay_info:array,err_code:string,errmsg:string}
     *   state: paid / unpaid / not_found（ORDERNOTEXIST，等同未支付）/ error（其他错误，fail-safe）
     */
    public static function classifyV3Result(array $v3): array
    {
        $payInfo = is_array($v3['payInfo'] ?? null) ? $v3['payInfo'] : [];
        $resultCode = (string)($payInfo['result_code'] ?? '');
        $errCode = (string)($payInfo['err_code'] ?? ($payInfo['errCode'] ?? ''));
        $errMsg = (string)($payInfo['err_code_des'] ?? ($payInfo['return_msg'] ?? ''));
        if (!empty($v3['paid'])) {
            return ['state' => 'paid', 'pay_info' => $payInfo, 'err_code' => $errCode, 'errmsg' => ''];
        }
        if (strtoupper($errCode) === 'ORDERNOTEXIST') {
            return ['state' => 'not_found', 'pay_info' => $payInfo, 'err_code' => $errCode,
                'errmsg' => '微信侧无此单(ORDERNOTEXIST)'];
        }
        if ($resultCode === 'SUCCESS') {
            // 非预期：result_code=SUCCESS 但 paid=0，按未支付处理
            return ['state' => 'unpaid', 'pay_info' => $payInfo, 'err_code' => $errCode,
                'errmsg' => 'result_code=SUCCESS 但未标记已支付'];
        }
        return ['state' => 'error', 'pay_info' => $payInfo, 'err_code' => $errCode,
            'errmsg' => $errMsg !== '' ? $errMsg : 'V3 查单失败'];
    }

    /**
     * 自动查单（后台手动重查/补单用）：B2b 已配置先查 B2b；
     * B2b 无此单（9403201）再 V3 兜底（含 ORDERNOTEXIST 显式识别）。
     * @param int $payType 本地 pay_type（0=自动探测）；非微信系才跳过 V3 兜底
     */
    public function paidState(string $outTradeNo, int $payType = 0): array
    {
        $outTradeNo = trim($outTradeNo);
        $out = $this->emptyState();
        if ($outTradeNo === '') {
            $out['errmsg'] = '单号为空';
            return $out;
        }
        if ($payType <= 0) {
            $local = $this->verifyLocalPaid($outTradeNo);
            $payType = (int)($local['raw']['pay_type'] ?? 2);
        }
        if ($this->b2bQueryReady()) {
            $b2b = $this->paidStateB2b($outTradeNo);
            if ($b2b['state'] !== 'not_found') {
                return $b2b;
            }
            if (in_array($payType, self::WECHAT_PAY_TYPES, true)) {
                return $this->paidStateV3($outTradeNo);
            }
            return $b2b;
        }
        if (in_array($payType, self::WECHAT_PAY_TYPES, true)) {
            return $this->paidStateV3($outTradeNo);
        }
        $out['state'] = 'not_found';
        $out['errmsg'] = 'B2b 查询未配置且非微信系支付方式';
        return $out;
    }

    /**
     * 微信侧查单（只读）
     *
     * 生产为小程序 V3 支付（pay_routine_type=1）：旧实现用 Payment::queryOrder（微信 V2 orderquery），
     * 且 CLI 下 Payment 默认走「公众号」通道（wechat_appid 未配置）→ 必然报 appid 必填，
     * 导致 msd:order-auto-cancel 每轮 SKIP_QUERY_ERROR 永不关单（2026-12-13 实测 gid=554 卡 13h+）。
     * 修复：V3 支付模式走微信 V3 查单接口
     *   GET /v3/pay/transactions/out-trade-no/{out_trade_no}?mchid={mchid}
     * 返回 {"trade_state": ...} 或 {"code":"ORDER_NOT_EXIST",...}，由 classifyV3ApiResult 分类。
     * 非 V3 支付模式保留原 V2 逻辑（兼容旧环境，CLI 下显式切到小程序 accessEnd 取正确 appid）。
     */
    private function v3QueryOrder(string $outTradeNo): array
    {
        $payment = Payment::instance();
        if ($payment->isV3Pay()) {
            $payment->setAccessEnd('mini');
            /** @var \crmeb\services\wechat\config\PaymentConfig $config */
            $config = app()->make(\crmeb\services\wechat\config\PaymentConfig::class);
            $mchId = trim((string)($config->mchId ?? ''));
            if ($mchId === '') {
                throw new \RuntimeException('微信支付商户号未配置，无法查单');
            }
            $result = $payment->payClient()->request(
                '/v3/pay/transactions/out-trade-no/' . rawurlencode($outTradeNo) . '?mchid=' . rawurlencode($mchId),
                'GET'
            );
            return is_array($result) ? $result : [];
        }

        // 旧 V2 支付模式：保持原逻辑（CLI 默认通道是公众号，appid 可能为空，显式切小程序配置）
        $payment->setAccessEnd('mini');
        $inCoroutine = class_exists('\Swoole\Coroutine') && \Swoole\Coroutine::getCid() >= 0;
        if ($inCoroutine || !function_exists('Swoole\Coroutine\run')) {
            return Payment::queryOrder($outTradeNo);
        }
        $result = null;
        $error = null;
        \Swoole\Coroutine\run(function () use ($outTradeNo, &$result, &$error) {
            try {
                $result = Payment::queryOrder($outTradeNo);
            } catch (\Throwable $e) {
                $error = $e;
            }
        });
        if ($error !== null) {
            throw $error;
        }
        return is_array($result) ? $result : [];
    }

    // =====================================================================
    // 补单回放（复用既有 pay_success_* 事件，幂等）
    // =====================================================================

    /**
     * 按业务单号补单回放：派发既有支付成功事件，并复核本地落账。
     * @param array $payInfo 微信侧支付信息（transaction_id/total_fee，可空）
     * @return array{ok:bool,reason:string,biz:string,verify:array,msg:string}
     */
    public function replay(string $outTradeNo, array $payInfo = []): array
    {
        $outTradeNo = trim($outTradeNo);
        if ($outTradeNo === '') {
            return ['ok' => false, 'reason' => 'empty', 'biz' => 'unknown', 'verify' => [], 'msg' => '单号为空'];
        }
        $verify = $this->verifyLocalPaid($outTradeNo);
        $biz = $verify['found'] ? (string)$verify['biz'] : '';
        if ($biz === '') {
            // 本地查不到订单：仍按单号前缀兜底派发（事件监听内部幂等且会自查）
            $biz = str_starts_with($outTradeNo, 'GB') ? 'groupbuy' : (str_starts_with($outTradeNo, 'wxo') ? 'order' : '');
        }
        if ($biz === '') {
            return ['ok' => false, 'reason' => 'unknown_biz', 'biz' => 'unknown', 'verify' => $verify, 'msg' => '无法识别业务类型'];
        }
        $attach = $biz === 'groupbuy' ? 'groupbuy' : 'order';
        $data = [
            'transaction_id' => (string)($payInfo['transaction_id'] ?? ''),
            'pay_channel' => 'b2b',
            'source' => 'pay_replay',
        ];
        if (isset($payInfo['total_fee']) && (int)$payInfo['total_fee'] > 0) {
            $data['total_fee'] = (int)$payInfo['total_fee'];
        }
        try {
            event('pay_success_' . $attach, [
                'order_sn' => $outTradeNo,
                'data' => $data,
                'is_combine' => 0,
            ]);
        } catch (\Throwable $e) {
            Log::error('[msd:pay-recovery] replay dispatch fail sn=' . $outTradeNo . ' ' . $e->getMessage());
            return ['ok' => false, 'reason' => 'dispatch_fail', 'biz' => $biz, 'verify' => $verify, 'msg' => $e->getMessage()];
        }
        $after = $this->verifyLocalPaid($outTradeNo);
        if ($after['paid'] && !$after['cancelled']) {
            app()->make(MeishidaPayAlertRepository::class)->markRecovered($outTradeNo);
            Log::info('[msd:pay-recovery] replay ok sn=' . $outTradeNo . ' biz=' . $biz);
            return ['ok' => true, 'reason' => 'replayed', 'biz' => $biz, 'verify' => $after, 'msg' => '补单成功'];
        }
        $reason = $after['paid'] ? 'cancelled' : 'not_paid';
        Log::error('[msd:pay-recovery] replay not effective sn=' . $outTradeNo . ' reason=' . $reason
            . ' verify=' . json_encode($after, JSON_UNESCAPED_UNICODE));
        return ['ok' => false, 'reason' => $reason, 'biz' => $biz, 'verify' => $after, 'msg' => '补单回放后仍未置已支付'];
    }

    /**
     * 后台「重查补单」：查微信状态 → 已支付则补单 → 返回结果
     */
    public function requeryAndReplay(string $outTradeNo, int $payType = 0): array
    {
        $state = $this->paidState($outTradeNo, $payType);
        if ($state['state'] !== 'paid') {
            $text = [
                'unpaid' => '微信侧未支付',
                'close' => '微信侧订单已关闭',
                'not_found' => '微信侧查无此单',
                'error' => '微信侧查询失败：' . ($state['errmsg'] ?? ''),
            ][$state['state']] ?? '未知状态';
            return ['ok' => false, 'paid' => false, 'state' => $state, 'msg' => $text];
        }
        $payInfo = [
            'transaction_id' => (string)($state['data']['wxpay_transaction_id'] ?? $state['data']['transaction_id'] ?? ''),
            'total_fee' => (int)($state['data']['amount']['order_amount'] ?? 0),
        ];
        $replay = $this->replay($outTradeNo, $payInfo);
        return ['ok' => $replay['ok'], 'paid' => true, 'state' => $state, 'replay' => $replay, 'msg' => $replay['msg']];
    }
}
