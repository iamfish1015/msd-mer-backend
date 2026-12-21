<?php
// +----------------------------------------------------------------------
// | 每食达二开：会员订单 / 权益发放记录（方案 B · 后台可查）
// | 路由前缀：/sys/meishida/member-order
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MemberOrderRepository;
use crmeb\basic\BaseController;
use think\App;

class MemberOrder extends BaseController
{
    protected $repository;

    public function __construct(App $app, MemberOrderRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    /** 会员订单列表 */
    public function orders()
    {
        $where = $this->request->params(['member_type', 'pay_status', 'keyword', 'uid', 'date']);
        $page = (int)$this->request->param('page', 1);
        $limit = (int)$this->request->param('limit', 20);
        return app('json')->success($this->repository->adminOrders($where, $page, $limit));
    }

    /** 权益发放记录列表 */
    public function benefits()
    {
        $where = $this->request->params(['member_type', 'source', 'benefit_type', 'keyword', 'uid', 'period']);
        $page = (int)$this->request->param('page', 1);
        $limit = (int)$this->request->param('limit', 20);
        return app('json')->success($this->repository->adminBenefitLogs($where, $page, $limit));
    }
}
