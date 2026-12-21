<?php
// +----------------------------------------------------------------------
// | 每食达：社区团购团订单支付成功回调（attach=groupbuy）
// | 微信支付回调经 Payment::handleNotify 验签后派发 pay_success_groupbuy；
// | 本监听只做幂等置已支付 + 回写团活动件数/金额，不做其它资金动作。
// +----------------------------------------------------------------------

namespace app\listener\meishida;

use app\common\repositories\meishida\GroupBuyRepository;
use crmeb\interfaces\ListenerInterface;
use think\facade\Log;

class GroupBuyPaySuccessListener implements ListenerInterface
{
    public function handle($data): void
    {
        $orderSn = (string)($data['order_sn'] ?? '');
        if ($orderSn === '') return;
        try {
            $result = app()->make(GroupBuyRepository::class)->markPaid($orderSn, is_array($data['data'] ?? null) ? $data['data'] : []);
            Log::info('[msd:group-buy pay callback] ' . json_encode($result, JSON_UNESCAPED_UNICODE));
        } catch (\Throwable $e) {
            Log::error('[msd:group-buy pay callback] sn=' . $orderSn . ' ' . $e->getMessage());
        }
    }
}
