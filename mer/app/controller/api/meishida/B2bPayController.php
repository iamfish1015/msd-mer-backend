<?php
// +----------------------------------------------------------------------
// | 每食达 · B2b 支付渠道探针
// +----------------------------------------------------------------------
// | GET /api/meishida/pay/channel[?mer_ids=40,41]
// | 小程序端在支付前调用，用于决定走 wx.requestCommonPayment（b2b）、线下支付（offline）
// | 还是旧 wx.requestPayment（jsapi）。
// | 决策（老板 2026-12-13 拍板方案 A）：
// |   ① 自营直供订单（商户 ∈ pay_self_merchants）→ b2b（4493 收款）
// |   ② 撮合交易订单（含第三方商户）→ offline（线下对公转账/月结，不线上代收）
// |   ③ 未切换/插件未就绪 → jsapi（零行为变化）
// | 契约（与小程序端 agent-127 对齐）：
// |   {"status":200,"data":{"channel":"b2b|offline|jsapi","mode":"retail_pay_goods",
// |    "need_store_auth":true|false,"plugin_ready":true|false,"reason":"...","msg":"","mer_ids":[]}}
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\pay\B2bPayService;
use crmeb\basic\BaseController;

class B2bPayController extends BaseController
{
    /**
     * 支付渠道探针（游客也可调用；不返回任何密钥材料）
     * 传 mer_ids 时按「该订单涉及商户」判定 b2b/offline；不传时返回全局渠道。
     */
    public function channel(B2bPayService $service)
    {
        $merIdsRaw = (string)$this->request->param('mer_ids', '');
        if (trim($merIdsRaw) !== '') {
            $ids = [];
            foreach (preg_split('/[,\s]+/', $merIdsRaw) as $v) {
                if ($v !== '' && ctype_digit($v)) {
                    $ids[] = (int)$v;
                }
            }
            return app('json')->success($service->resolveOrderChannel($ids));
        }
        return app('json')->success($service->channelInfo());
    }
}
