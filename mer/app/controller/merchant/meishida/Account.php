<?php
// +----------------------------------------------------------------------
// | 每食达 V5.14 · G-07：商户账户概览（只读聚合，0 DDL）
// | OWNER: b5-bff-gap
// | 路由：GET /mer/meishida/account/summary（route/merchant/meishidaAccount.php 自动挂 /mer/ 组）
// | 鉴权：MerchantTokenMiddleware（merId 仅从 token 取，禁止入参传 merId）+ MerchantAuthMiddleware
// | 返回：{status,message,data:{mer_id,balance,pending_settle,month_in,month_out,caliber,sample_rows,degraded,...}}
// | 契约：见 _inbox/B1/V5.14-BFF缺口-20261218/02-余额聚合契约与实现.md
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\services\meishida\account\MerchantAccountService;
use crmeb\basic\BaseController;
use think\App;
use think\facade\Log;

class Account extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** 本商户余额 / 待结算 / 本月收支（只读；merId 来自 token） */
    public function summary()
    {
        try {
            $merId = (int)$this->request->merId();
            if ($merId <= 0) {
                return app('json')->fail('商户身份无效，请重新登录');
            }
            $data = app()->make(MerchantAccountService::class)->summary($merId);
            return app('json')->success($data);
        } catch (\Throwable $e) {
            try {
                Log::error('V5.14 account summary error: ' . $e->getMessage()
                    . ' @ ' . $e->getFile() . ':' . $e->getLine());
            } catch (\Throwable $ignore) {
            }
            return app('json')->fail('账户概览暂不可用，请稍后重试');
        }
    }
}
