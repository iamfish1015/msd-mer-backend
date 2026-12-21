<?php
// +----------------------------------------------------------------------
// | 每食达 分润 v2 · S3 店铺码（买家端 API / 小程序）
// | 路由：
// |   GET  api/meishida/shop/landing?code=XXXX   扫码落地页（游客可看，登录后带状态）
// |   POST api/meishida/shop/bind               扫码绑定（写待认证生效意图）
// |   GET  api/meishida/shop/mine               我的绑定状态
// | 规则：绑定在「采购资质认证通过那一刻」生效，不追溯扫码时刻；一买家仅 1 个商户。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\ProfitShopBindRepository;
use crmeb\basic\BaseController;
use think\App;

class ShopBindController extends BaseController
{
    protected $repository;

    public function __construct(App $app, ProfitShopBindRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 扫码落地页：游客可看商户名与绑定说明；登录后带买家认证/绑定状态 */
    public function landing()
    {
        $code = (string)$this->request->param('code', '');
        return app('json')->success($this->repository->landing($code, $this->optionalUid()));
    }

    /** 扫码绑定（待认证生效） */
    public function bind()
    {
        $code = (string)$this->request->param('code', '');
        $uid = $this->loginUid();
        return app('json')->success($this->repository->bind($uid, $code));
    }

    /** 我的店铺码绑定状态 */
    public function mine()
    {
        return app('json')->success($this->repository->myBind($this->loginUid()));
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
        if ($uid <= 0) throw new \think\exception\ValidateException('请先登录');
        return $uid;
    }

    /** 可选登录（落地页游客态）：未登录返回 0，不抛异常 */
    private function optionalUid(): int
    {
        try {
            $uid = (int)$this->request->uid();
            return $uid > 0 ? $uid : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
