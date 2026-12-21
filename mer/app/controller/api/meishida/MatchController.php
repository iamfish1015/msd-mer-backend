<?php
// +----------------------------------------------------------------------
// | 每食达 P5-3：采购撮合中心（小程序）
// +----------------------------------------------------------------------

namespace app\controller\api\meishida;

use think\App;
use crmeb\basic\BaseController;
use app\common\repositories\meishida\MatchRepository as repository;

class MatchController extends BaseController
{
    protected $repository;

    public function __construct(App $app, repository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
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

    /** 撮合中心计数 */
    public function center()
    {
        return app('json')->success($this->repository->center($this->loginUid()));
    }

    /** 匹配列表（买家 + 供应商） */
    public function mine()
    {
        return app('json')->success($this->repository->mine($this->loginUid()));
    }

    /** 某需求的匹配（需求本人） */
    public function rfqMatches($rfqId)
    {
        return app('json')->success($this->repository->rfqMatches((int)$rfqId, $this->loginUid()));
    }

    /** 重新生成匹配 */
    public function generate()
    {
        $rfqId = (int)$this->request->param('rfq_id', 0);
        if ($rfqId <= 0) throw new \think\exception\ValidateException('缺少需求单ID');
        return app('json')->success($this->repository->generate($rfqId, $this->loginUid()));
    }

    /** 我的报价 */
    public function myQuotes()
    {
        [$page, $limit] = $this->getPage();
        return app('json')->success($this->repository->myQuotes($this->loginUid(), (int)$page, (int)$limit));
    }

    /** 更新匹配状态：2 已联系 / 3 已成交 / 4 已忽略 */
    public function updateStatus()
    {
        $matchId = (int)$this->request->param('match_id', 0);
        $status = (int)$this->request->param('status', 0);
        if ($matchId <= 0) throw new \think\exception\ValidateException('缺少匹配ID');
        return app('json')->success($this->repository->updateStatus($matchId, $this->loginUid(), $status));
    }
}
