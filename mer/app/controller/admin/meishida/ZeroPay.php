<?php
// +----------------------------------------------------------------------
// | 每食达：0 元单支付二次确认（P0-② 0 元单保护）
// +----------------------------------------------------------------------
// | 路由：/sys/meishida/zero-pay/{lst,summary,detail/:id,confirm,refuse}
// | 背景：券后 0 元/拿样/金币兑换等场景的订单原直接 paySuccess，无人工确认，
// |       存在刷单/白拿风险。现在 0 元单支付请求先落「待确认」单，平台确认后
// |       才走原支付成功链路；拒绝则取消未支付订单。
// | 权限：AdminTokenMiddleware + AdminAuthMiddleware（_auth=true）
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MeishidaZeroPayRepository;
use crmeb\basic\BaseController;
use think\App;
use think\exception\ValidateException;

class ZeroPay extends BaseController
{
    /** @var MeishidaZeroPayRepository */
    protected $repository;

    public function __construct(App $app, MeishidaZeroPayRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 列表（状态/单号/日期筛选） */
    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['status', 'keyword', 'start_date', 'end_date']);
        return app('json')->success($this->repository->adminList($where, $page, $limit));
    }

    /** 状态计数 */
    public function summary()
    {
        return app('json')->success($this->repository->summary());
    }

    /** 单条详情（含组单状态 + 商品行） */
    public function detail($id)
    {
        try {
            return app('json')->success($this->repository->detail((int)$id));
        } catch (ValidateException $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 确认：0 元订单正式置支付成功 */
    public function confirm()
    {
        $id = (int)$this->request->param('id', 0);
        $remark = (string)$this->request->param('remark', '');
        try {
            $detail = $this->repository->confirm($id, (int)$this->request->adminId(), $remark);
            return app('json')->success('已确认，0 元订单已置支付成功', $detail);
        } catch (ValidateException $e) {
            return app('json')->fail($e->getMessage());
        }
    }

    /** 拒绝：原因必填，并取消未支付订单 */
    public function refuse()
    {
        $id = (int)$this->request->param('id', 0);
        $remark = (string)$this->request->param('remark', '');
        try {
            $detail = $this->repository->refuse($id, (int)$this->request->adminId(), $remark);
            return app('json')->success('已拒绝并取消未支付订单', $detail);
        } catch (ValidateException $e) {
            return app('json')->fail($e->getMessage());
        }
    }
}
