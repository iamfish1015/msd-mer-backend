<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润两线「分润设置 · 扫码绑定」（买家端 / 小程序 API）
// ----------------------------------------------------------------------
// 路由：route/api/meishidaProfitAssign.php（route/api.php 自动 include）
//   GET  api/meishida/profit-assign/landing?code=XXXX   设置预览（商户名/角色/比例/是否可绑；需登录）
//   POST api/meishida/profit-assign/confirm             {code} 确认绑定（需登录）
// 规则：
//   · 商户来源的扫码设置：确认后 status=1（待平台审核）；
//   · 平台来源的扫码设置：确认后直接 status=2（生效，写 effective_at）；
//   · 确认人必须拥有该设置所选角色的有效绑定（eb_meishida_role_binding）。
// 信封与 ShopBindController 一致：app('json')->success / fail。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\services\meishida\ProfitAssignService;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class ProfitAssignController extends BaseController
{
    public function __construct(App $app)
    {
        parent::__construct($app);
    }

    /** GET /api/meishida/profit-assign/landing?code=XXXX */
    public function landing()
    {
        $code = (string)$this->request->param('code', '');
        try {
            $uid = $this->loginUid();
            $data = $this->svc()->scanPreview($code, $uid);
        } catch (ValidateException $e) {
            return app('json')->fail($e->getMessage());
        } catch (\Throwable $e) {
            return app('json')->fail('处理失败，请稍后重试');
        }
        return app('json')->success($data);
    }

    /** POST /api/meishida/profit-assign/confirm {code} */
    public function confirm()
    {
        $code = (string)$this->request->param('code', '');
        try {
            $uid = $this->loginUid();
            $data = $this->svc()->confirmScan($code, $uid);
        } catch (ValidateException $e) {
            return app('json')->fail($e->getMessage());
        } catch (\Throwable $e) {
            return app('json')->fail('处理失败，请稍后重试');
        }
        return app('json')->success($data);
    }

    private function svc(): ProfitAssignService
    {
        return app()->make(ProfitAssignService::class);
    }

    private function loginUid(): int
    {
        $user = null;
        try {
            $user = $this->request->userInfo();
        } catch (\Throwable $e) {
            $user = null;
        }
        $uid = (int)(is_array($user) ? ($user['uid'] ?? 0) : (is_object($user) ? ($user->uid ?? 0) : 0));
        if ($uid <= 0) {
            throw new ValidateException('请先登录');
        }
        return $uid;
    }
}
