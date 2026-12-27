<?php
// +----------------------------------------------------------------------
// | 每食达 · 分润两线：角色参与人收款信息（买家端 / 小程序 API）
// ----------------------------------------------------------------------
// | 路由：route/api/meishidaRolePayout.php（route/api.php 自动 include route/api/ 下全部文件）
// |   GET  api/meishida/role-payout/account   我的角色收款账户（只回掩码 + 后四位）
// |   POST api/meishida/role-payout/account   保存/修改收款账户（密文落库）
// | 鉴权：UserTokenMiddleware（用户 token）+ 角色门禁：
// |   只有持有至少一个生效分润角色绑定（role_binding ∩ profit_role_type，排除 platform/merchant）的
// |   账号可读可写；无角色 / 查询异常一律 403（fail-closed）。
// | 信封：app('json')->success / fail；错误码用 HTTP status 透传（401 / 403 / 400 / 503）。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\RolePayoutRepository;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;
use think\facade\Log;

class RolePayoutController extends BaseController
{
    /** @var RolePayoutRepository */
    protected $repository;

    public function __construct(App $app, RolePayoutRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** GET /api/meishida/role-payout/account */
    public function account()
    {
        return $this->handle(function (int $uid) {
            return $this->repository->get($uid);
        });
    }

    /** POST /api/meishida/role-payout/account */
    public function save()
    {
        return $this->handle(function (int $uid) {
            return $this->repository->save($uid, $this->request->params([
                'account_type', 'holder_name', 'bank_name', 'account_no', 'alipay', 'wechat', 'is_default',
            ]));
        });
    }

    private function handle(callable $fn)
    {
        $uid = (int)$this->request->uid();
        if ($uid <= 0) {
            return app('json')->code(401)->fail('请先登录');
        }
        // 角色门禁（fail-closed）：activeRoleKeys 内部吞异常返回 []，无生效分润角色一律 403
        $roles = $this->repository->activeRoleKeys($uid);
        if (!$roles) {
            return app('json')->code(403)->fail('仅已开通分润角色的账号可使用收款信息', ['code' => 'NO_PROFIT_ROLE']);
        }
        try {
            $data = $fn($uid);
            $data['eligible'] = true;
            $data['roles'] = $roles;
            return app('json')->success($data);
        } catch (ValidateException $e) {
            return app('json')->code(400)->fail($e->getMessage());
        } catch (\Throwable $e) {
            Log::warning('[role-payout] uid=' . $uid . ' err=' . $e->getMessage());
            return app('json')->code(503)->fail('收款信息保存失败，请稍后重试');
        }
    }
}
