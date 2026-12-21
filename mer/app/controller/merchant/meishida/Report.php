<?php
// +----------------------------------------------------------------------
// | 每食达二开：A6 商户分佣报表（D-628）
// | 路由：/mer/meishida/report/*
// +----------------------------------------------------------------------

namespace app\controller\merchant\meishida;

use app\common\repositories\meishida\MeishidaReportRepository;
use crmeb\basic\BaseController;
use think\App;

class Report extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaReportRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function summary()
    {
        return app('json')->success($this->repository->summary($this->where()));
    }

    public function breakdown()
    {
        $type = (string)$this->request->param('type', 'role');
        $map = ['role' => 'byRole', 'user' => 'byUser', 'scene' => 'byScene'];
        if (!isset($map[$type])) return app('json')->fail('报表类型无效');
        return app('json')->success($this->repository->{$map[$type]}($this->where()));
    }

    private function where(): array
    {
        $where = $this->request->params(['start_time', 'end_time']);
        $where['mer_id'] = (int)$this->request->merId();
        return $where;
    }
}
