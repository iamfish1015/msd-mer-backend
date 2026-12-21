<?php
// +----------------------------------------------------------------------
// | 每食达 M6 · 会话聚合 GET /m6/api/session（商户端，需 merchant token）
// +----------------------------------------------------------------------
// | 鉴权：V6MerchantAuthMiddleware（X-Token → verifyMerchantToken；mer_id 强绑定）
// | 返回：{id,name,scope:'merchant',merchant_admin_id,mer_id,is_owner,role_key,perms,menus}
// +----------------------------------------------------------------------

namespace app\controller\m6;

use app\common\services\v6\V6SessionService;
use app\common\services\v6\V6Support;
use crmeb\basic\BaseController;
use think\App;

class Session extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    public function index()
    {
        $ctx = $this->request->hasMacro('v6Merchant') ? (array)$this->request->v6Merchant() : [];
        $payload = $this->request->hasMacro('v6Payload') ? (array)$this->request->v6Payload() : [];
        /** @var V6SessionService $svc */
        $svc = app()->make(V6SessionService::class);
        $data = $svc->merchant($ctx, $payload);
        return V6Support::ok($data, (array)($data['degraded'] ?? []));
    }
}
