<?php
// +----------------------------------------------------------------------
// | 每食达二开：行情周报配置台（D-792）
// | 路由：/sys/meishida/weekly/*
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use think\App;
use crmeb\basic\BaseController;
use app\common\repositories\meishida\MarketWeeklyRepository;

class Weekly extends BaseController
{
    protected $repository;

    public function __construct(App $app, MarketWeeklyRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        $where = [
            'keyword' => (string)$this->request->param('keyword', ''),
            'status' => $this->request->param('status', ''),
        ];
        $page = max(1, (int)$this->request->param('page', 1));
        $limit = max(1, min(100, (int)$this->request->param('limit', 20)));
        return app('json')->success($this->repository->adminList($where, $page, $limit));
    }

    public function detail()
    {
        $id = (int)$this->request->param('issue_id', 0);
        return app('json')->success($this->repository->detail($id));
    }

    public function save()
    {
        $data = $this->request->post();
        return app('json')->success($this->repository->save($data), '保存成功');
    }

    public function publish()
    {
        $id = (int)$this->request->param('issue_id', 0);
        $status = (int)$this->request->param('status', 1);
        return app('json')->success($this->repository->publish($id, $status), '操作成功');
    }

    public function remove()
    {
        $id = (int)$this->request->param('issue_id', 0);
        return app('json')->success($this->repository->remove($id), '已删除');
    }
}
