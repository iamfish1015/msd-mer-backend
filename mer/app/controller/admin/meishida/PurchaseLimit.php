<?php
// +----------------------------------------------------------------------
// | 每食达二开：G9 限购平台配置（D-532）
// | 路由：/sys/meishida/limit/*
// +----------------------------------------------------------------------

namespace app\controller\admin\meishida;

use app\common\repositories\meishida\MeishidaPurchaseLimitRepository;
use app\common\repositories\meishida\OperationLogRepository;
use crmeb\basic\BaseController;
use think\App;

class PurchaseLimit extends BaseController
{
    protected $repository;

    public function __construct(App $app, MeishidaPurchaseLimitRepository $repository)
    {
        parent::__construct($app);
        $this->repository = $repository;
    }

    public function lst()
    {
        [$page, $limit] = $this->getPage();
        $where = $this->request->params(['keyword', 'product_id', 'source', 'status', 'period_type']);
        return app('json')->success($this->repository->ruleList($where, (int)$page, (int)$limit, -1));
    }

    public function save()
    {
        $data = $this->request->params([
            'limit_id', 'product_id', 'sku', 'period_type', 'max_count', 'once_max_count',
            'start_time', 'end_time', 'status', 'remark',
        ]);
        $id = $this->repository->saveRule($data, 'platform', 0);
        $this->oplog('save', (int)$id, '商品 ' . (int)($data['product_id'] ?? 0), $data);
        return app('json')->success(['limit_id' => $id], '保存成功');
    }

    public function toggle()
    {
        $limitId = (int)$this->request->param('limit_id');
        $status = (int)$this->request->param('status');
        $this->repository->toggleRule($limitId, $status, 'platform', 0);
        $this->oplog('toggle', $limitId, $status === 1 ? '启用' : '停用', ['status' => $status]);
        return app('json')->success('操作成功');
    }

    private function oplog(string $action, int $targetId, string $remark = '', $after = null): void
    {
        $admin = $this->request->adminInfo();
        app()->make(OperationLogRepository::class)->record(
            (int)$this->request->adminId(),
            (string)($admin['account'] ?? ''),
            'limit',
            $action,
            $targetId,
            $remark,
            $after
        );
    }
}
