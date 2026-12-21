<?php
// +----------------------------------------------------------------------
// | 每食达：后台操作日志查询（D-581 P2-A）
// | 路由：/sys/meishida/oplog/lst
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\OperationLogRepository;
use crmeb\basic\BaseController;
use think\App;

class OperationLog extends BaseController
{
    protected $repository;

    public function __construct(App $app, OperationLogRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $params = $this->request->params(['module', 'action', 'keyword', 'start_time', 'end_time']);
        $params['page'] = $page;
        $params['limit'] = $limit;
        return app('json')->success($this->repository->lst($params));
    }
}
