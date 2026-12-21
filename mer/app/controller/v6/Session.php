<?php
// +----------------------------------------------------------------------
// | 每食达 V6 · 会话聚合 GET /v6/api/session（平台端，需 platform token）
// +----------------------------------------------------------------------
// | 鉴权：V6PlatformAuthMiddleware（X-Token → CoreAuthTokenService::verifyAdminToken）
// | 本接口只要求「已登录」，不额外要求权限码（前端启动先取身份/权限）。
// +----------------------------------------------------------------------

namespace app\controller\v6;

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
        $admin = $this->request->adminInfo();
        $payload = $this->request->hasMacro('v6Payload') ? (array)$this->request->v6Payload() : [];
        /** @var V6SessionService $svc */
        $svc = app()->make(V6SessionService::class);
        $data = $svc->platform(is_array($admin) ? $admin : (array)$admin, $payload);
        return V6Support::ok($data, (array)($data['degraded'] ?? []));
    }
}
