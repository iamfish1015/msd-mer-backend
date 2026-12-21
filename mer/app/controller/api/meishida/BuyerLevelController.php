<?php
// +----------------------------------------------------------------------
// | 每食达二开：采购商等级控制器（D-475 / 阶段 5 · A3）
// | 鉴权：路由挂 UserTokenMiddleware（D-393 强制登录）。
// | 红线：等级只给服务权益，响应不含任何价格/成本字段。
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use app\common\repositories\meishida\MeishidaSampleRepository;
use app\common\repositories\meishida\BuyerLevelRepository;
use crmeb\basic\BaseController;
use think\App;

class BuyerLevelController extends BaseController
{
    protected $repository;

    public function __construct(App $app, BuyerLevelRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /**
     * 我的采购商等级（实时计算：分数明细 / 等级 / 权益 / 距下一级）
     * 阶段二（1.0.269）：附 sample 块（拿样开关/资格/等级额度/本月已用/剩余/加成），
     * 口径与 /meishida/sample/quota 同源（MeishidaSampleRepository::quotaInfo）。
     * 开关 0 时 sample.enabled=false + 全 0（不承诺权益）；异常同样 fail-safe 为未开放。
     */
    public function detail()
    {
        $uid = $this->loginUid();
        $data = $this->repository->detail($uid);
        try {
            $data['sample'] = app()->make(MeishidaSampleRepository::class)->quotaInfo($uid, $data);
        } catch (\Throwable $e) {
            $data['sample'] = [
                'enabled' => false, 'eligible' => false,
                'level' => (int)($data['level'] ?? 0), 'level_name' => (string)($data['level_name'] ?? ''),
                'level_quota' => 0, 'quota' => 0, 'bonus' => 0, 'member_bonus' => 0,
                'used' => 0, 'remaining' => 0, 'month' => date('Y-m'),
            ];
        }
        return app('json')->success($data);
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
