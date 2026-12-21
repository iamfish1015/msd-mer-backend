<?php
// +----------------------------------------------------------------------
// | 每食达二开：采购需求偏好控制器（D-474 / 阶段 5 · A4）
// | 鉴权：路由挂 UserTokenMiddleware（D-393 强制登录）。
// | 红线：偏好只影响推荐，不参与定价；响应不含任何价格/成本字段。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\BuyerPrefRepository;
use crmeb\basic\BaseController;
use think\App;

class BuyerPrefController extends BaseController
{
    protected $repository;

    public function __construct(App $app, BuyerPrefRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 我的采购偏好（未填写返回 has_pref=false） */
    public function detail()
    {
        return app('json')->success($this->repository->detail($this->loginUid()));
    }

    /** 保存采购偏好（整行覆盖；三项必填） */
    public function save()
    {
        $data = $this->request->params(['cate_ids', 'monthly_range', 'pack_form']);
        return app('json')->success($this->repository->save($this->loginUid(), $data));
    }

    /** 统一登录校验（userInfo 兼容数组/对象/缺失三种形态） */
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
}
